<?php
declare(strict_types=1);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function sendJson(int $code, array $payload): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

function findBinary(string $name, array $extraPaths): ?string
{
    $isWin = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    foreach ($extraPaths as $candidate) {
        if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
        if ($isWin && is_file($candidate . '.exe')) {
            return $candidate . '.exe';
        }
    }

    $whereCmd = $isWin
        ? 'where ' . escapeshellarg($name) . ' 2>NUL'
        : 'command -v ' . escapeshellarg($name) . ' 2>/dev/null';
    $found = trim((string) @shell_exec($whereCmd));

    if ($found !== '') {
        $lines = preg_split('/\r\n|\r|\n/', $found);
        $first = trim((string) ($lines[0] ?? ''));
        if ($first !== '' && file_exists($first)) {
            return $first;
        }
    }
    return null;
}

function cleanupDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = @scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            cleanupDir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function getWorkRoot(): string
{
    $root = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'yt_dl_jobs';
    if (!is_dir($root)) {
        @mkdir($root, 0777, true);
    }
    return $root;
}

function sanitizeJobId(string $raw): string
{
    $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $raw) ?? '';
    return substr($clean, 0, 48);
}

function validateYoutubeUrl(string $url): ?string
{
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return 'Vui lòng nhập hoặc sao chép đường dẫn YouTube hợp lệ.';
    }
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = preg_replace('/^www\./', '', strtolower((string) ($parts['host'] ?? ''))) ?? '';
    $allowedHosts = ['youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be'];
    if (!in_array($scheme, ['http', 'https'], true) || !in_array($host, $allowedHosts, true)) {
        return 'Chỉ hỗ trợ link YouTube hợp lệ.';
    }
    return null;
}

function launchDetachedWorker(string $phpBin, string $scriptPath, string $jobDir): bool
{
    $isWin = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN';
    $argJobDir = escapeshellarg($jobDir);
    $argPhp = escapeshellarg($phpBin);
    $argScript = escapeshellarg($scriptPath);

    if ($isWin) {
        $cmd = "cmd /c start /B \"yt_worker\" {$argPhp} -d max_execution_time=0 {$argScript} --worker {$argJobDir} >NUL 2>&1";
        $p = @proc_open($cmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($p)) {
            return false;
        }
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($p);
        return true;
    }

    $cmd = "{$argPhp} -d max_execution_time=0 {$argScript} --worker {$argJobDir} >/dev/null 2>&1 &";
    @exec($cmd);
    return true;
}

function embedCustomCoverWithFfmpeg(string $ffmpeg, string $mediaFile, string $coverFile, string $jobDir, string $ext): bool
{
    $tmpOut = $jobDir . DIRECTORY_SEPARATOR . 'covered_out.' . $ext;
    $eFfmpeg = escapeshellarg($ffmpeg);
    $eMedia = escapeshellarg($mediaFile);
    $eCover = escapeshellarg($coverFile);
    $eOut = escapeshellarg($tmpOut);

    if ($ext === 'flac') {
        $cmd = "{$eFfmpeg} -y -i {$eMedia} -i {$eCover} -map 0:a -map 1:v -c:a copy -c:v mjpeg -disposition:v:0 attached_pic -metadata:s:v title=\"Album cover\" -metadata:s:v comment=\"Cover (front)\" {$eOut} 2>&1";
    } elseif (in_array($ext, ['mp3', 'm4a', 'mp4', 'mov'], true)) {
        $cmd = "{$eFfmpeg} -y -i {$eMedia} -i {$eCover} -map 0 -map 1:v -c copy -c:v mjpeg -disposition:v:1 attached_pic {$eOut} 2>&1";
    } elseif ($ext === 'mkv') {
        $cmd = "{$eFfmpeg} -y -i {$eMedia} -i {$eCover} -map 0 -map 1:v -c copy -attach {$eCover} -metadata:s:t mimetype=image/jpeg {$eOut} 2>&1";
    } else {
        return false;
    }

    @shell_exec($cmd);
    if (is_file($tmpOut) && filesize($tmpOut) > 0) {
        @unlink($mediaFile);
        @rename($tmpOut, $mediaFile);
        return true;
    }
    if (is_file($tmpOut)) {
        @unlink($tmpOut);
    }
    return false;
}

// --- Worker ngầm ---
if (isset($argv[1]) && $argv[1] === '--worker' && !empty($argv[2])) {
    @set_time_limit(0);
    @ini_set('max_execution_time', '0');

    $jobDir = (string) $argv[2];
    $cfgFile = $jobDir . DIRECTORY_SEPARATOR . 'config.json';
    $logFile = $jobDir . DIRECTORY_SEPARATOR . 'progress.log';
    $statusFile = $jobDir . DIRECTORY_SEPARATOR . 'status.json';

    $cfg = json_decode((string) @file_get_contents($cfgFile), true);
    if (!is_array($cfg)) {
        exit(1);
    }

    $task = (string) ($cfg['task'] ?? 'download');
    $url = (string) ($cfg['url'] ?? '');
    $ytDlp = (string) ($cfg['ytDlp'] ?? 'yt-dlp');
    $ffmpeg = isset($cfg['ffmpeg']) && $cfg['ffmpeg'] !== '' ? (string) $cfg['ffmpeg'] : null;

    $escapedYtDlp = escapeshellarg($ytDlp);
    $escapedUrl = escapeshellarg($url);

    $writeStatus = static function (string $state, float $pct, string $msg = '', array $extra = []) use ($statusFile): void {
        $payload = array_merge([
            'state' => $state,
            'percent' => round(max(0.0, min(100.0, $pct)), 1),
            'message' => $msg,
            'updated_at' => microtime(true),
        ], $extra);
        @file_put_contents($statusFile, json_encode($payload, JSON_UNESCAPED_UNICODE));
    };

    $appendLog = static function (string $text) use ($logFile): void {
        @file_put_contents($logFile, $text, FILE_APPEND);
    };

    if ($task === 'getlink') {
        $appendLog("[GetLink] Worker đã khởi động, đang kết nối YouTube...\n");
        $writeStatus('running', 18, 'Đang lấy metadata cơ bản...');

        $infoJsonFile = $jobDir . DIRECTORY_SEPARATOR . 'info.json';

        $metaTemplate = '%(title)j|||%(artist)j|||%(creator)j|||%(uploader)j|||%(channel)j|||%(upload_date)j|||%(release_date)j|||%(duration)j|||%(thumbnail)j';
        $metaCmd = "{$escapedYtDlp} --no-warnings --no-playlist --socket-timeout 15 --retries 2 --print "
            . escapeshellarg($metaTemplate)
            . " --skip-download {$escapedUrl} 2>&1";

        $metaRaw = trim((string) @shell_exec($metaCmd));
        $appendLog("[GetLink] Đã xử lý pha metadata, đang quét luồng audio & video...\n");
        $writeStatus('running', 48, 'Đang quét danh sách luồng...');

        $fmtCmd = "{$escapedYtDlp} --no-warnings --no-playlist --socket-timeout 15 --retries 2 --skip-download -J {$escapedUrl}";
        $p = @proc_open($fmtCmd, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        if (!is_resource($p)) {
            $appendLog("[Lỗi] Không khởi chạy được yt-dlp.\n");
            $writeStatus('error', 0, 'Không khởi chạy được yt-dlp.');
            exit(1);
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $jsonBuf = '';
        $pct = 52.0;
        $ticks = 0;
        while (true) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);

            if ($out !== false && $out !== '') {
                $jsonBuf .= $out;
                $pct = min(86.0, $pct + 8.0);
                $writeStatus('running', $pct, 'Đang nhận dữ liệu luồng từ YouTube...');
            }
            if ($err !== false && $err !== '') {
                $appendLog($err);
                $pct = min(86.0, $pct + 4.0);
                $writeStatus('running', $pct, trim($err));
            }

            $ticks++;
            if ($ticks % 4 === 0 && $pct < 82.0) {
                $pct += 2.0;
                $writeStatus('running', $pct, 'Đang phân tích các luồng khả dụng...');
            }

            $st = proc_get_status($p);
            if (!$st['running']) {
                $remOut = stream_get_contents($pipes[1]);
                $remErr = stream_get_contents($pipes[2]);
                if ($remOut) $jsonBuf .= $remOut;
                if ($remErr) $appendLog($remErr);
                break;
            }
            usleep(120000);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($p);

        $data = json_decode($jsonBuf, true);
        if (!is_array($data) || empty($data['formats'])) {
            $appendLog("[Lỗi] Không lấy được dữ liệu luồng từ YouTube (exit={$code}).\n");
            $writeStatus('error', 0, 'Không lấy được danh sách luồng của video này.');
            exit(1);
        }

        $writeStatus('running', 92, 'Đang nhận dạng tiêu đề, tác giả & ngày đăng...');

        $duration = isset($data['duration']) && is_numeric($data['duration']) ? (float) $data['duration'] : 0.0;
        $audioStreams = [];
        $videoStreams = [];

        foreach ($data['formats'] as $f) {
            $vcodec = strtolower((string) ($f['vcodec'] ?? 'none'));
            $acodec = strtolower((string) ($f['acodec'] ?? 'none'));
            $ext = strtolower((string) ($f['ext'] ?? ''));
            $fmtId = (string) ($f['format_id'] ?? '');
            $exactBytes = (isset($f['filesize']) && is_numeric($f['filesize']) && (int) $f['filesize'] > 0)
                ? (int) $f['filesize']
                : null;
            $approxBytes = (isset($f['filesize_approx']) && is_numeric($f['filesize_approx']) && (int) $f['filesize_approx'] > 0)
                ? (int) $f['filesize_approx']
                : null;
            $filesize = $exactBytes ?? $approxBytes;

            if ($vcodec === 'none' && $acodec !== 'none') {
                $abr = isset($f['abr']) && is_numeric($f['abr']) ? round((float) $f['abr']) : null;
                $tbr = isset($f['tbr']) && is_numeric($f['tbr']) ? round((float) $f['tbr']) : null;
                $note = (string) ($f['format_note'] ?? '');
                $noteKbps = null;
                if ($abr === null && $tbr === null && preg_match('/(\d+(?:\.\d+)?)\s*k/i', $note, $nm)) {
                    $noteKbps = (int) round((float) $nm[1]);
                }
                $bitrate = $abr ?? $tbr ?? $noteKbps;

                $audioStreams[] = [
                    'format_id' => $fmtId,
                    'ext' => $ext ?: 'm4a',
                    'acodec' => $acodec,
                    'bitrate_kbps' => $bitrate,
                    'filesize' => $filesize,
                    'exact_filesize' => $exactBytes,
                ];
            } elseif ($vcodec !== 'none') {
                $height = isset($f['height']) && is_numeric($f['height']) ? (int) $f['height'] : null;
                $fps = isset($f['fps']) && is_numeric($f['fps']) ? (int) round((float) $f['fps']) : null;
                $tbr = isset($f['vbr']) && is_numeric($f['vbr'])
                    ? round((float) $f['vbr'])
                    : (isset($f['tbr']) && is_numeric($f['tbr']) ? round((float) $f['tbr']) : null);
                $resLabel = $height ? ($height . 'p' . ($fps && $fps > 30 ? $fps : '')) : ((string) ($f['format_note'] ?? 'Video'));

                $videoStreams[] = [
                    'format_id' => $fmtId,
                    'ext' => $ext ?: 'mp4',
                    'vcodec' => $vcodec,
                    'acodec' => $acodec,
                    'height' => $height,
                    'resolution' => $resLabel,
                    'bitrate_kbps' => $tbr,
                    'filesize' => $filesize,
                    'exact_filesize' => $exactBytes,
                ];
            }
        }

        usort($audioStreams, static function ($a, $b) {
            return ($b['bitrate_kbps'] ?? 0) <=> ($a['bitrate_kbps'] ?? 0);
        });

        usort($videoStreams, static function ($a, $b) {
            $hCmp = ($b['height'] ?? 0) <=> ($a['height'] ?? 0);
            if ($hCmp !== 0) return $hCmp;
            return ($b['bitrate_kbps'] ?? 0) <=> ($a['bitrate_kbps'] ?? 0);
        });

        $decodeJsonField = static function (?string $v): string {
            if ($v === null || $v === '' || $v === 'null' || $v === 'NA') return '';
            $dec = json_decode($v, true);
            return is_string($dec) ? trim($dec) : trim($v, "\" \t\n\r");
        };

        $printLine = '';
        foreach (preg_split('/\r\n|\r|\n/', $metaRaw) ?: [] as $ln) {
            if (str_contains($ln, '|||')) {
                $printLine = $ln;
            }
        }
        $printParts = $printLine !== '' ? explode('|||', $printLine) : [];

        $pTitle = $decodeJsonField($printParts[0] ?? '');
        $pArtist = $decodeJsonField($printParts[1] ?? '');
        $pCreator = $decodeJsonField($printParts[2] ?? '');
        $pUploader = $decodeJsonField($printParts[3] ?? '');
        $pChannel = $decodeJsonField($printParts[4] ?? '');
        $pUploadDate = $decodeJsonField($printParts[5] ?? '');
        $pReleaseDate = $decodeJsonField($printParts[6] ?? '');
        $pThumb = $decodeJsonField($printParts[8] ?? '');

        $pickNonEmpty = static function (array $candidates): string {
            foreach ($candidates as $c) {
                if (!is_string($c)) continue;
                $t = trim($c);
                if ($t !== '' && strcasecmp($t, 'null') !== 0 && strcasecmp($t, 'na') !== 0) {
                    return $t;
                }
            }
            return '';
        };

        $rawTitle = $pickNonEmpty([
            $data['title'] ?? '',
            $data['track'] ?? '',
            $pTitle,
        ]);

        $rawArtist = $pickNonEmpty([
            $data['artist'] ?? '',
            $data['uploader'] ?? '',
            $data['channel'] ?? '',
            $data['creator'] ?? '',
            $pArtist,
            $pUploader,
            $pChannel,
            $pCreator,
        ]);

        if ($rawArtist === '' && $rawTitle !== '' && preg_match('/^([^|\-–—]{2,60})\s*[-–—]\s*(.+)$/u', $rawTitle, $m)) {
            $rawArtist = trim($m[1]);
            $rawTitle = trim($m[2]);
        }

        if ($rawTitle === '') {
            $rawTitle = 'youtube_media';
        }
        if ($rawArtist === '') {
            $rawArtist = 'Không rõ tác giả';
        }

        $uploadDate = $pickNonEmpty([
            $data['upload_date'] ?? '',
            $data['release_date'] ?? '',
            $pUploadDate,
            $pReleaseDate,
        ]);

        $thumbnail = $pickNonEmpty([
            $data['thumbnail'] ?? '',
            $pThumb,
        ]);

        $channelName = $pickNonEmpty([
            $data['channel'] ?? '',
            $data['uploader'] ?? '',
            $pChannel,
            $pUploader,
        ]);

        $resultPayload = [
            'title' => $rawTitle,
            'uploader' => $rawArtist,
            'channel' => $channelName,
            'thumbnail' => $thumbnail,
            'upload_date' => $uploadDate,
            'duration' => $duration,
            'streams' => $audioStreams,
            'video_streams' => $videoStreams,
        ];

        @file_put_contents($infoJsonFile, json_encode($resultPayload, JSON_UNESCAPED_UNICODE));
        $appendLog("[GetLink] Xong! Tiêu đề=\"{$resultPayload['title']}\" | Tác giả=\"{$resultPayload['uploader']}\" | Ngày đăng=\"{$uploadDate}\"\n");
        $writeStatus('done', 100, 'Đã nhận dạng thông tin & danh sách luồng.');
        exit(0);
    }

    // --- Task: download (audio hoặc video) ---
    $mediaType = (string) ($cfg['media_type'] ?? 'audio');
    $embedMeta = !empty($cfg['embed_meta']);
    $embedThumb = !empty($cfg['embed_thumb']);
    $formatId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($cfg['format_id'] ?? '')) ?: '';
    $customTitle = trim((string) ($cfg['custom_title'] ?? ''));
    $customArtist = trim((string) ($cfg['custom_artist'] ?? ''));
    $fallbackTitle = trim((string) ($cfg['meta_title'] ?? ''));
    $fallbackArtist = trim((string) ($cfg['meta_artist'] ?? ''));
    $customCoverPath = isset($cfg['custom_cover_path']) ? (string) $cfg['custom_cover_path'] : '';
    $hasCustomCover = $customCoverPath !== '' && is_file($customCoverPath) && filesize($customCoverPath) > 0;

    $finalTitle = $customTitle !== '' ? $customTitle : ($fallbackTitle !== '' ? $fallbackTitle : 'youtube_media');
    $finalArtist = $customArtist !== '' ? $customArtist : ($fallbackArtist !== '' ? $fallbackArtist : 'Không rõ tác giả');

    $safeFileBase = preg_replace('/[^\p{L}\p{N}\s_-]+/u', '', $finalTitle) ?? '';
    $safeFileBase = trim(preg_replace('/\s+/', ' ', $safeFileBase) ?? '');
    if ($safeFileBase === '') {
        $safeFileBase = 'youtube_media';
    }

    $outTemplate = escapeshellarg($jobDir . DIRECTORY_SEPARATOR . 'output.%(ext)s');

    if ($mediaType === 'video') {
        $videoFormatMap = [
            'mp4'  => ['ext' => 'mp4',  'mime' => 'video/mp4'],
            'mkv'  => ['ext' => 'mkv',  'mime' => 'video/x-matroska'],
            'webm' => ['ext' => 'webm', 'mime' => 'video/webm'],
            'mov'  => ['ext' => 'mov',  'mime' => 'video/quicktime'],
            'avi'  => ['ext' => 'avi',  'mime' => 'video/x-msvideo'],
        ];
        $vFmt = strtolower((string) ($cfg['video_format'] ?? 'mp4'));
        $vSpec = $videoFormatMap[$vFmt] ?? $videoFormatMap['mp4'];
        $vQuality = preg_replace('/[^a-zA-Z0-9]/', '', (string) ($cfg['video_quality'] ?? '1080p')) ?: '1080p';

        if ($formatId !== '' && $formatId !== 'auto') {
            $sel = escapeshellarg("{$formatId}+bestaudio/{$formatId}/best");
        } elseif (preg_match('/^(\d+)p$/', $vQuality, $m)) {
            $h = (int) $m[1];
            $sel = escapeshellarg("bestvideo[height<={$h}]+bestaudio/best[height<={$h}]/best");
        } else {
            $sel = escapeshellarg('bestvideo+bestaudio/best');
        }

        $cmd = "{$escapedYtDlp} --no-warnings --no-playlist --newline --concurrent-fragments 4 -f {$sel} --merge-output-format "
            . escapeshellarg($vSpec['ext']);
        if ($embedMeta) {
            $cmd .= ' --embed-metadata';
        }
        if (!$hasCustomCover && $embedThumb && in_array($vSpec['ext'], ['mp4', 'mkv', 'mov'], true)) {
            $cmd .= ' --embed-thumbnail --convert-thumbnails jpg';
        }
        if ($ffmpeg !== null) {
            $cmd .= ' --ffmpeg-location ' . escapeshellarg(dirname($ffmpeg));
        }
        $cmd .= " -o {$outTemplate} {$escapedUrl}";
        $mimeType = $vSpec['mime'];
        $defaultExt = $vSpec['ext'];
    } else {
        $formatMap = [
            'flac' => ['ext' => 'flac', 'mime' => 'audio/flac', 'codec' => 'flac'],
            'alac' => ['ext' => 'm4a',  'mime' => 'audio/mp4',  'codec' => 'alac'],
            'wav'  => ['ext' => 'wav',  'mime' => 'audio/wav',  'codec' => 'pcm_s16le'],
            'm4a'  => ['ext' => 'm4a',  'mime' => 'audio/mp4',  'codec' => 'aac'],
            'opus' => ['ext' => 'opus', 'mime' => 'audio/opus', 'codec' => 'opus'],
            'mp3'  => ['ext' => 'mp3',  'mime' => 'audio/mpeg', 'codec' => 'mp3'],
            'ogg'  => ['ext' => 'ogg',  'mime' => 'audio/ogg',  'codec' => 'vorbis'],
        ];
        $outFormat = strtolower((string) ($cfg['out_format'] ?? 'flac'));
        $fmtSpec = $formatMap[$outFormat] ?? $formatMap['flac'];

        $rawQuality = strtolower((string) ($cfg['quality'] ?? '320'));
        $isLosslessProfile = in_array($outFormat, ['flac', 'alac', 'wav'], true) && in_array($rawQuality, ['lossless', 'hifi'], true);

        if ($formatId !== '' && $formatId !== 'auto') {
            $sel = escapeshellarg("{$formatId}/bestaudio/best");
        } else {
            $sel = escapeshellarg('bestaudio/best');
        }

        if ($outFormat === 'alac' || $outFormat === 'wav') {
            $cmd = "{$escapedYtDlp} --no-warnings --no-playlist --newline --concurrent-fragments 4 -f {$sel} -x --audio-format "
                . escapeshellarg($fmtSpec['ext'])
                . ' --postprocessor-args '
                . escapeshellarg('ExtractAudio:-c:a ' . $fmtSpec['codec']);
        } elseif ($isLosslessProfile) {
            $cmd = "{$escapedYtDlp} --no-warnings --no-playlist --newline --concurrent-fragments 4 -f {$sel} -x --audio-format "
                . escapeshellarg($fmtSpec['ext'])
                . ' --audio-quality 0';
        } else {
            $bitrateMap = [
                'standard' => '192K',
                '128' => '128K',
                '192' => '192K',
                '256' => '256K',
                '320' => '320K',
                'lossless' => '320K',
                'hifi' => '320K',
            ];
            $abrArg = $bitrateMap[$rawQuality] ?? (preg_match('/^\d+$/', $rawQuality) ? ($rawQuality . 'K') : '320K');
            $cmd = "{$escapedYtDlp} --no-warnings --no-playlist --newline --concurrent-fragments 4 -f {$sel} -x --audio-format "
                . escapeshellarg($fmtSpec['ext'])
                . ' --audio-quality '
                . escapeshellarg($abrArg);
        }

        if ($embedMeta) {
            $cmd .= ' --embed-metadata';
        }
        if (!$hasCustomCover && $embedThumb) {
            $cmd .= ' --embed-thumbnail --convert-thumbnails jpg';
        }
        if ($ffmpeg !== null) {
            $cmd .= ' --ffmpeg-location ' . escapeshellarg(dirname($ffmpeg));
        }
        $cmd .= " -o {$outTemplate} {$escapedUrl}";
        $mimeType = $fmtSpec['mime'];
        $defaultExt = $fmtSpec['ext'];
    }

    $postArgs = [];
    if ($embedMeta) {
        $postArgs[] = '-metadata';
        $postArgs[] = 'title=' . $finalTitle;
        if ($finalArtist !== '') {
            $postArgs[] = '-metadata';
            $postArgs[] = 'artist=' . $finalArtist;
        }
    }
    if (!empty($postArgs)) {
        $cmd .= ' --ppa ' . escapeshellarg('FFmpegMetadata:' . implode(' ', array_map(static function ($a) {
            return str_contains($a, ' ') ? '"' . str_replace('"', '\"', $a) . '"' : $a;
        }, $postArgs)));
    }

    $appendLog("[Start] Đang tải & chuyển đổi...\n");
    $writeStatus('running', 8, 'Đang tải dữ liệu từ YouTube...');

    $p = @proc_open($cmd, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    if (!is_resource($p)) {
        $appendLog("[Lỗi] Không khởi chạy được tiến trình xử lý.\n");
        $writeStatus('error', 0, 'Không khởi chạy được tiến trình.');
        exit(1);
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $fullLog = '';
    $curPct = 8.0;

    $consumeChunk = static function (string $chunk) use (&$fullLog, &$curPct, $appendLog, $writeStatus): void {
        if ($chunk === '') return;
        $fullLog .= $chunk;
        $appendLog($chunk);

        if (preg_match_all('/\[download\]\s+(\d+(?:\.\d+)?)%/', $chunk, $m)) {
            $dlPct = (float) end($m[1]);
            $curPct = max($curPct, min(84.0, $dlPct * 0.84));
            $writeStatus('running', $curPct, "Đang tải xuống ({$dlPct}%)...");
        }
        if (str_contains($chunk, '[ExtractAudio]') || str_contains($chunk, 'ffmpeg') || str_contains($chunk, '[Merger]')) {
            $curPct = max($curPct, 88.0);
            $writeStatus('running', $curPct, 'Đang chuyển đổi định dạng...');
        }
        if (str_contains($chunk, '[Metadata]') || str_contains($chunk, '[ThumbnailsEmbedder]')) {
            $curPct = max($curPct, 95.0);
            $writeStatus('running', $curPct, 'Đang ghép metadata & ảnh bìa...');
        }
    };

    while (true) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        if ($out !== false && $out !== '') $consumeChunk($out);
        if ($err !== false && $err !== '') $consumeChunk($err);

        $st = proc_get_status($p);
        if (!$st['running']) {
            $remOut = stream_get_contents($pipes[1]);
            $remErr = stream_get_contents($pipes[2]);
            if ($remOut) $consumeChunk($remOut);
            if ($remErr) $consumeChunk($remErr);
            break;
        }
        usleep(120000);
    }

    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($p);

    $producedFiles = glob($jobDir . DIRECTORY_SEPARATOR . 'output.*') ?: [];
    $finalFile = null;
    foreach ($producedFiles as $f) {
        $low = strtolower($f);
        if (
            is_file($f)
            && !str_ends_with($low, '.jpg')
            && !str_ends_with($low, '.webp')
            && !str_ends_with($low, '.png')
            && !str_ends_with($low, '.part')
            && !str_ends_with($low, '.ytdl')
        ) {
            $finalFile = $f;
            break;
        }
    }

    if ($finalFile === null || !is_file($finalFile) || filesize($finalFile) === 0) {
        $tail = implode("\n", array_slice(preg_split('/\r\n|\r|\n/', trim($fullLog)) ?: [], -8));
        $writeStatus('error', 0, $tail ?: 'Không tạo được file đầu ra.');
        exit(1);
    }

    $actualExt = strtolower(pathinfo($finalFile, PATHINFO_EXTENSION)) ?: $defaultExt;

    if ($hasCustomCover && $ffmpeg !== null) {
        $writeStatus('running', 97, 'Đang ghép ảnh bìa từ tệp đã chọn...');
        $appendLog("[Cover] Đang ghép ảnh bìa tùy chọn vào file đầu ra...\n");
        $okCover = embedCustomCoverWithFfmpeg($ffmpeg, $finalFile, $customCoverPath, $jobDir, $actualExt);
        $appendLog($okCover ? "[Cover] Đã ghép ảnh bìa tùy chọn thành công.\n" : "[Cover] Định dạng này không hỗ trợ nhúng ảnh bìa trực tiếp.\n");
    }

    $downloadName = "{$safeFileBase}.{$actualExt}";

    @file_put_contents($jobDir . DIRECTORY_SEPARATOR . 'ready.json', json_encode([
        'file_path' => $finalFile,
        'download_name' => $downloadName,
        'mime_type' => $mimeType,
        'file_size' => (int) filesize($finalFile),
    ], JSON_UNESCAPED_UNICODE));

    $appendLog("[Done] File đã sẵn sàng để tải về: {$downloadName}\n");
    $writeStatus('done', 100, 'Hoàn tất chuyển đổi & ghép tag!');
    exit(0);
}

// --- HTTP API ---
if (!function_exists('proc_open') || !function_exists('shell_exec')) {
    sendJson(500, ['error' => 'Server PHP đang tắt proc_open hoặc shell_exec.']);
}

$action = isset($_GET['action']) ? trim((string) $_GET['action']) : (isset($_POST['action']) ? trim((string) $_POST['action']) : 'start_job');

if ($action === 'progress') {
    $jobId = sanitizeJobId((string) ($_GET['job_id'] ?? ''));
    if ($jobId === '') {
        sendJson(400, ['error' => 'Thiếu job_id.']);
    }
    $jobDir = getWorkRoot() . DIRECTORY_SEPARATOR . $jobId;
    $logFile = $jobDir . DIRECTORY_SEPARATOR . 'progress.log';
    $statusFile = $jobDir . DIRECTORY_SEPARATOR . 'status.json';

    $logText = is_file($logFile) ? (string) @file_get_contents($logFile) : '';
    $statusData = is_file($statusFile)
        ? (json_decode((string) @file_get_contents($statusFile), true) ?: [])
        : ['state' => 'running', 'percent' => 5, 'message' => 'Đang khởi chạy...'];

    sendJson(200, [
        'job_id' => $jobId,
        'state' => (string) ($statusData['state'] ?? 'running'),
        'percent' => (float) ($statusData['percent'] ?? 0),
        'message' => (string) ($statusData['message'] ?? ''),
        'log' => $logText,
    ]);
}

if ($action === 'get_result') {
    $jobId = sanitizeJobId((string) ($_GET['job_id'] ?? ''));
    if ($jobId === '') {
        sendJson(400, ['error' => 'Thiếu job_id.']);
    }
    $infoFile = getWorkRoot() . DIRECTORY_SEPARATOR . $jobId . DIRECTORY_SEPARATOR . 'info.json';
    if (!is_file($infoFile)) {
        sendJson(404, ['error' => 'Chưa có dữ liệu luồng cho job này.']);
    }
    $payload = json_decode((string) @file_get_contents($infoFile), true);
    if (!is_array($payload)) {
        sendJson(500, ['error' => 'Dữ liệu luồng bị lỗi.']);
    }
    sendJson(200, $payload);
}

if ($action === 'fetch_file') {
    $jobId = sanitizeJobId((string) ($_GET['job_id'] ?? ''));
    if ($jobId === '') {
        sendJson(400, ['error' => 'Thiếu job_id.']);
    }
    $jobDir = getWorkRoot() . DIRECTORY_SEPARATOR . $jobId;
    $readyFile = $jobDir . DIRECTORY_SEPARATOR . 'ready.json';
    if (!is_file($readyFile)) {
        sendJson(404, ['error' => 'File chưa sẵn sàng hoặc đã bị xóa.']);
    }
    $ready = json_decode((string) @file_get_contents($readyFile), true);
    $filePath = (string) ($ready['file_path'] ?? '');
    if ($filePath === '' || !is_file($filePath)) {
        sendJson(404, ['error' => 'Không tìm thấy file đã xử lý.']);
    }

    $downloadName = (string) ($ready['download_name'] ?? 'youtube_media');
    $mimeType = (string) ($ready['mime_type'] ?? 'application/octet-stream');
    $fileSize = (int) filesize($filePath);

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    @set_time_limit(0);
    @ini_set('max_execution_time', '0');

    header('Content-Description: File Transfer');
    header('Content-Type: ' . $mimeType);
    header("Content-Disposition: attachment; filename*=UTF-8''" . rawurlencode($downloadName));
    header('Content-Length: ' . $fileSize);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-cache, no-store, must-revalidate');

    $fp = @fopen($filePath, 'rb');
    if ($fp !== false) {
        while (!feof($fp)) {
            $buf = fread($fp, 131072);
            if ($buf === false || $buf === '') break;
            echo $buf;
            if (ob_get_level() > 0) @ob_flush();
            @flush();
            if (connection_aborted()) break;
        }
        @fclose($fp);
    }

    cleanupDir($jobDir);
    exit;
}

if ($action === 'cleanup_job') {
    $jobId = sanitizeJobId((string) ($_GET['job_id'] ?? ''));
    if ($jobId !== '') {
        cleanupDir(getWorkRoot() . DIRECTORY_SEPARATOR . $jobId);
    }
    sendJson(200, ['ok' => true]);
}

$req = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;

$url = isset($req['url']) ? trim((string) $req['url']) : '';
$urlErr = validateYoutubeUrl($url);
if ($urlErr !== null) {
    sendJson(400, ['error' => $urlErr]);
}

$ytDlp = findBinary('yt-dlp', [
    '/usr/local/bin/yt-dlp',
    '/usr/bin/yt-dlp',
    '/opt/homebrew/bin/yt-dlp',
    'C:\\yt-dlp\\yt-dlp.exe',
]);
$ffmpeg = findBinary('ffmpeg', [
    '/usr/local/bin/ffmpeg',
    '/usr/bin/ffmpeg',
    '/opt/homebrew/bin/ffmpeg',
    'C:\\ffmpeg\\bin\\ffmpeg.exe',
]);

if ($ytDlp === null) {
    sendJson(500, ['error' => 'Không tìm thấy yt-dlp trên máy.']);
}

$task = isset($req['task']) && $req['task'] === 'getlink' ? 'getlink' : 'download';
$mediaType = isset($req['media_type']) && strtolower(trim((string) $req['media_type'])) === 'video' ? 'video' : 'audio';

if ($task === 'download' && $mediaType === 'audio' && $ffmpeg === null) {
    sendJson(500, ['error' => 'Cần cài đặt ffmpeg trên máy để chuyển đổi định dạng audio và ghép metadata/thumbnail.']);
}

$jobId = 'job_' . bin2hex(random_bytes(6));
$jobDir = getWorkRoot() . DIRECTORY_SEPARATOR . $jobId;
if (!@mkdir($jobDir, 0777, true) && !is_dir($jobDir)) {
    sendJson(500, ['error' => 'Không tạo được thư mục tạm cho tiến trình.']);
}

$savedCoverPath = '';
if (isset($_FILES['cover_file']) && is_array($_FILES['cover_file']) && (int) ($_FILES['cover_file']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
    $tmpUpload = (string) ($_FILES['cover_file']['tmp_name'] ?? '');
    $origName = strtolower((string) ($_FILES['cover_file']['name'] ?? 'cover.jpg'));
    $ext = pathinfo($origName, PATHINFO_EXTENSION);
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        $ext = 'jpg';
    }
    if ($tmpUpload !== '' && is_file($tmpUpload)) {
        $targetCover = $jobDir . DIRECTORY_SEPARATOR . 'custom_cover.' . $ext;
        if (@move_uploaded_file($tmpUpload, $targetCover) || @copy($tmpUpload, $targetCover)) {
            $savedCoverPath = $targetCover;
        }
    }
}

$configData = [
    'task' => $task,
    'url' => $url,
    'ytDlp' => $ytDlp,
    'ffmpeg' => $ffmpeg,
    'media_type' => $mediaType,
    'out_format' => (string) ($req['out_format'] ?? 'flac'),
    'quality' => (string) ($req['quality'] ?? '320'),
    'format_id' => (string) ($req['format_id'] ?? 'auto'),
    'video_format' => (string) ($req['video_format'] ?? 'mp4'),
    'video_quality' => (string) ($req['video_quality'] ?? '1080p'),
    'duration' => isset($req['duration']) && is_numeric($req['duration']) ? (float) $req['duration'] : 0.0,
    'custom_title' => (string) ($req['custom_title'] ?? ''),
    'custom_artist' => (string) ($req['custom_artist'] ?? ''),
    'meta_title' => (string) ($req['meta_title'] ?? ''),
    'meta_artist' => (string) ($req['meta_artist'] ?? ''),
    'embed_meta' => !isset($req['embed_meta']) || (string) $req['embed_meta'] === '1',
    'embed_thumb' => !isset($req['embed_thumb']) || (string) $req['embed_thumb'] === '1',
    'custom_cover_path' => $savedCoverPath,
];

@file_put_contents($jobDir . DIRECTORY_SEPARATOR . 'config.json', json_encode($configData, JSON_UNESCAPED_UNICODE));
@file_put_contents($jobDir . DIRECTORY_SEPARATOR . 'progress.log', "Đang khởi tạo worker xử lý...\n");
@file_put_contents($jobDir . DIRECTORY_SEPARATOR . 'status.json', json_encode([
    'state' => 'running',
    'percent' => 8,
    'message' => 'Đang khởi chạy tiến trình...',
], JSON_UNESCAPED_UNICODE));

$phpBin = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
$started = launchDetachedWorker($phpBin, __FILE__, $jobDir);

if (!$started) {
    cleanupDir($jobDir);
    sendJson(500, ['error' => 'Không thể khởi chạy tiến trình ngầm.']);
}

sendJson(200, [
    'job_id' => $jobId,
    'task' => $task,
]);