@echo off
setlocal
cd /d "%~dp0"
if not "%~1"=="" if /i not "%~1"=="fast" if /i not "%~1"=="full" exit /b 2
call "%~dp0setup.bat" offline || exit /b 1
call "%~dp0php.bat" -d extension=mbstring .tools/cache/phpunit-13.5.7.phar --no-configuration --do-not-record-test-run-history --fail-on-phpunit-deprecation tests/InventoryTest.php || exit /b 1
for %%f in (src\*.php public\*.php tests\*.php) do call "%~dp0php.bat" -l "%%f" || exit /b 1
call "%~dp0php.bat" tests/reserve.php || exit /b 1
call "%~dp0php.bat" tests/lifecycle.php || exit /b 1
call "%~dp0php.bat" tests/supply.php || exit /b 1
if /i "%~1"=="full" call "%~dp0php.bat" tests/full.php || exit /b 1
if /i "%~1"=="full" call "%~dp0php.bat" tests/recovery.php || exit /b 1
exit /b 0
