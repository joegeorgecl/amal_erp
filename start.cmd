@echo off
rem Starts the database, the API and the web app for local development.
rem Safe to run again at any time: it only starts what is not already running.
cd /d "%~dp0"
set "PHP_INI_SCAN_DIR=%~dp0tools\php"
set "PG=%~dp0tools\postgres\node_modules\@embedded-postgres\windows-x64\native\bin"
"%PG%\pg_ctl.exe" -D pgdata status >nul 2>&1 || "%PG%\pg_ctl.exe" -D pgdata -l pgdata\server.log -w start
netstat -ano | findstr /C:"127.0.0.1:8010 " | findstr LISTENING >nul || start "POS API - keep this window open" /D "%~dp0backend" cmd /k php artisan serve --host=127.0.0.1 --port=8010
netstat -ano | findstr /C:"127.0.0.1:5173 " | findstr LISTENING >nul || start "POS Web - keep this window open" /D "%~dp0frontend" cmd /k npm run dev
echo.
echo Super Admin:  http://admin.localhost:5173
echo Customers:    http://NAME.localhost:5173
echo.
echo Keep the "POS API" and "POS Web" windows open while you use the app. You can minimise them.
echo To stop: close those two windows, then run stop.cmd
echo If the app says "Cannot connect", run start.cmd again.
pause
