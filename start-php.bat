@echo off
setlocal
cd /d "%~dp0" || exit /b 1

where php.exe >nul 2>&1
if errorlevel 1 (
    echo Nie znaleziono php.exe w PATH.
    pause
    exit /b 1
)

if /i not "%~1"=="--no-browser" (
    start "" /b "%SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe" -NoProfile -Command "$url = 'http://127.0.0.1:8000/'; for ($i = 0; $i -lt 50; $i++) { try { $null = Invoke-WebRequest -UseBasicParsing -Uri $url -TimeoutSec 1; Start-Process $url; break } catch { Start-Sleep -Milliseconds 200 } }"
)

echo CenoSzukacz: http://127.0.0.1:8000/
php.exe -d extension=pdo_sqlite -S 127.0.0.1:8000 -t . assets/tools/dev-router.php
if errorlevel 1 pause
