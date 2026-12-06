@echo off
cd /d "%~dp0"
start "" "http://127.0.0.1:8000/index.html"
php -S 127.0.0.1:8000