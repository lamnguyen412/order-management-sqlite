@echo off
setlocal
cd /d "%~dp0"

if not exist "php\php.exe" (
    echo Missing php\php.exe. Copy the entire order-management-sqlite folder.
    pause
    exit /b 1
)
if not exist "du-lieu\don-hang.sqlite" (
    echo Missing du-lieu\don-hang.sqlite. Copy the entire order-management-sqlite folder.
    pause
    exit /b 1
)

set "PATH=%CD%\php;%PATH%"
set "WEB_PORT="
for /f %%P in ('powershell -NoProfile -Command "$listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, 0); $listener.Start(); $port = $listener.LocalEndpoint.Port; $listener.Stop(); Write-Output $port"') do set "WEB_PORT=%%P"
if not defined WEB_PORT (
    echo Could not find a free local port.
    pause
    exit /b 1
)

echo Website: http://127.0.0.1:%WEB_PORT%/
echo Keep this window open while using the website. Press Ctrl+C to stop.
if not defined ORDER_MANAGEMENT_NO_BROWSER start "" "http://127.0.0.1:%WEB_PORT%/"
"php\php.exe" -c "php\php.ini" -S 127.0.0.1:%WEB_PORT% -t "web"

if errorlevel 1 (
    echo The local PHP server could not start. Check that Visual C++ Redistributable is installed.
    pause
    exit /b 1
)
