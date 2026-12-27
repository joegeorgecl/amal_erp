@echo off
rem Stops the project database.
cd /d "%~dp0"
tools\postgres\node_modules\@embedded-postgres\windows-x64\native\bin\pg_ctl.exe -D pgdata -m fast stop
