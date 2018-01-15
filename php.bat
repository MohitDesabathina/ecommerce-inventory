@echo off
setlocal
cd /d "%~dp0"
if not exist ".tools\php\php.exe" (
  echo Run setup.bat first.
  exit /b 1
)
".tools\php\php.exe" -n -d extension_dir="%CD%\.tools\php\ext" -d extension=pdo_sqlite -d display_errors=stderr %*
exit /b %ERRORLEVEL%
