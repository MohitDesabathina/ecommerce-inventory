param([string]$HomeDir=$env:STOCKROOM_MYSQL_HOME)
$ErrorActionPreference='Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)
if (!$HomeDir) {throw 'Specify portable MySQL 8.4.13 directory'}
$base=(Resolve-Path $HomeDir).Path
$exe=Join-Path $base 'bin/mysqld.exe'
$pin=(Get-Content runtime.mysql-windows-x64.lock).Split(' ')[1]
if ((Get-FileHash -LiteralPath $exe).Hash -ne $pin){throw 'MySQL binary hash mismatch'}
if ((& $exe --no-defaults --version) -notmatch 'Ver 8\.4\.13 '){throw 'Expected MySQL 8.4.13'}
$dir=Join-Path $pwd ('.runtime/mysql-'+[guid]::NewGuid().ToString('N').Substring(0,12))
New-Item -ItemType Directory -Path $dir | Out-Null
Write-Output $dir
$port=Get-Random -Minimum 22000 -Maximum 48000
$env:STOCKROOM_PORT="$port"
$env:STOCKROOM_PASSWORD=[guid]::NewGuid().ToString('N')+[guid]::NewGuid().ToString('N')
$env:STOCKROOM_RACE='mysql'
$settings="--no-defaults --basedir=""$base"" --datadir=""$dir/data"" --log-error=""$dir/mysql.log"" --secure-file-priv=NULL --innodb-buffer-pool-size=32M --innodb-redo-log-capacity=16M"
$init=Start-Process -FilePath $exe -WindowStyle Hidden -ArgumentList "$settings --initialize" -PassThru -Wait
if($init.ExitCode){throw 'Initialization failed'}
@(
  'CREATE DATABASE stockroom CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin;'
  "CREATE USER 'stockroom'@'127.0.0.1' IDENTIFIED BY '$env:STOCKROOM_PASSWORD';"
  "GRANT ALL ON stockroom.* TO 'stockroom'@'127.0.0.1';"
) | Set-Content -Encoding ascii "$dir/init.sql"
$flags="$settings --no-monitor --mysqlx=OFF --bind-address=127.0.0.1 --skip-name-resolve --port=$port --init-file=""$dir/init.sql"" --pid-file=""$dir/owned.pid"" --skip-log-bin"
foreach ($phase in 'initial','restart') {
if ($phase -eq 'restart') {
    $flags=$flags.Replace(" --init-file=""$dir/init.sql""",'')
}
$server=Start-Process -FilePath $exe -WindowStyle Hidden -ArgumentList $flags -PassThru
try {
    $deadline=[datetime]::UtcNow.AddSeconds(45)
    while (@(Select-String -Path "$dir/mysql.log" -SimpleMatch 'ready for connections').Count -lt $(if($phase -eq 'initial'){1}else{2})) {
        if ($server.HasExited -or [datetime]::UtcNow -gt $deadline){throw 'Isolated server failed to start'}
        Start-Sleep -Milliseconds 200
    }
    if ($server.HasExited -or [int](Get-Content "$dir/owned.pid") -ne $server.Id){throw 'Unexpected server'}
    ./php.bat -d extension=pdo_mysql tests/mysql_boot.php (Resolve-Path -Relative "$dir/data") $phase
    if($LASTEXITCODE){throw 'Schema initialization failed'}
    if ($phase -eq 'restart'){continue}
    ./php.bat -d extension=pdo_mysql tests/full.php
    if($LASTEXITCODE){throw 'InnoDB tests failed'}
} finally {
    if(!$server.HasExited){Stop-Process -Id $server.Id; $server.WaitForExit()}
    if ($phase -eq 'restart') {
    $env:STOCKROOM_PASSWORD=$null
    $env:STOCKROOM_RACE=$null
    $env:STOCKROOM_PORT=$null
    }
}
}
