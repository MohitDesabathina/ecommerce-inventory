@echo off
cd /d "%~dp0"
call "%~dp0php.bat" -d extension=pdo_mysql -d display_errors=0 -S 127.0.0.1:8731 -t public public/router.php
exit /b %ERRORLEVEL%
