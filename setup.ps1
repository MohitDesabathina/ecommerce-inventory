param([ValidateSet("online","offline")][string]$Mode="online")
$ErrorActionPreference="Stop"
Set-Location $PSScriptRoot
$name,$sha=(Get-Content runtime.windows-x64.lock).Split(' ')
if ($name -ne "php-8.4.29-Win32-vs17-x64.zip") {throw 'Unexpected PHP build'}
New-Item -ItemType Directory -Force .tools/cache | Out-Null
$file=".tools/cache/$name"
if (!(Test-Path $file)) {
    if ($Mode -eq 'offline') {throw "Missing cache artifact $name"}
    Invoke-WebRequest -UseBasicParsing "https://windows.php.net/downloads/releases/$name" -OutFile $file
}
if ((Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash -ne $sha) {throw "SHA-256 mismatch for $name"}
$test,$digest=(Get-Content phpunit.lock).Split(' ')
if ($test -ne 'phpunit-13.5.7.phar'){throw 'Unexpected PHPUnit build'}
$runner=".tools/cache/$test"
if (!(Test-Path $runner)){
    if ($Mode -eq 'offline'){throw "Missing cache artifact $test"}
    Invoke-WebRequest -UseBasicParsing "https://phar.phpunit.de/$test" -OutFile $runner
}
if ((Get-FileHash -LiteralPath $runner).Hash -ne $digest){throw "SHA-256 mismatch for $test"}
if (!(Test-Path .tools/php/php.exe)) {
    $stage=".tools/php-"+[guid]::NewGuid().ToString("N")
    Expand-Archive -LiteralPath $file -DestinationPath $stage
    if (Test-Path .tools/php) {throw "Incomplete existing PHP folder, inspect before proceeding"}
    Move-Item -LiteralPath $stage -Destination .tools/php
}
& .tools/php/php.exe -n -d extension_dir=.tools/php/ext -d extension=pdo_sqlite -r 'exit(PHP_VERSION === ''8.4.29'' && extension_loaded(''pdo_sqlite'') ? 0 : 1);'
if ($LASTEXITCODE -ne 0) {throw "PHP or SQLite probe failed"}
& .tools/php/php.exe -n -d extension_dir=.tools/php/ext -d extension=mbstring $runner --version
if ($LASTEXITCODE){throw 'PHPUnit probe failed'}
Write-Output 'PHP 8.4.29 and PDO SQLite ready.'
