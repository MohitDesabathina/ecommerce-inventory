#requires -Version 7
param([string]$MySQLHome,[switch]$Online)
$ErrorActionPreference='Stop'
$src=(Resolve-Path "$PSScriptRoot/..").Path
$root=Join-Path $src ('.runtime/r-'+[guid]::NewGuid().ToString('N').Substring(0,10))
New-Item -ItemType Directory $root | Out-Null
Write-Output $root
if ($MySQLHome){$MySQLHome=(Resolve-Path $MySQLHome).Path}
function Get-SourceFiles([string]$base,[string]$prefix='') {
    foreach($file in Get-ChildItem -Force -LiteralPath $base) {
        if ($file.PSIsContainer -and $file.Name -in '.tools','.runtime','vendor','dist','.git'){continue}
        if ($file.Attributes -band [IO.FileAttributes]::ReparsePoint){throw "Linked path $file"}
        if ($file.PSIsContainer) { Get-SourceFiles $file.FullName ($prefix+$file.Name+'/');continue }
        if ($file.Name -like '*.log' -or $file.Name -like '*.sqlite*' -or $file.Name -like '.env*'){continue}
        if ($file.Extension -notin '.php','.sql','.js','.mjs','.css','.html','.md','.ps1','.bat','.sh','.png','.lock','.json','.gitignore','.txt','.yml','.yaml','.xml' -and $file.Name -notin 'LICENSE','.gitignore'){throw "Review unexpected artifact $file"}
        $prefix+$file.Name
    }
}
function Get-Manifest([string]$base){
    [string[]]$names=Get-SourceFiles $base
    [array]::Sort($names,[StringComparer]::Ordinal)
    foreach($name in $names){
        $hash=(Get-FileHash -LiteralPath (Join-Path $base $name) -Algorithm SHA256).Hash
        "$hash  $name"
    }
}
$before=Get-Manifest $src
$before | Set-Content "$root/before.sha256" -Encoding utf8NoBOM
function Write-SourceZip([string]$output) {
    $zip=[IO.Compression.ZipFile]::Open($output,[IO.Compression.ZipArchiveMode]::Create)
    try {
        foreach ($line in $before) {
            $name=$line.Substring(66)
            $entry=$zip.CreateEntry($name,[IO.Compression.CompressionLevel]::NoCompression)
            $entry.LastWriteTime=[DateTimeOffset]::new(2000,1,1,0,0,0,[TimeSpan]::Zero)
            $entry.ExternalAttributes=0
            $stream=$entry.Open()
            try {$stream.Write([IO.File]::ReadAllBytes((Join-Path $src $name)))} finally {$stream.Dispose()}
        }
    } finally {$zip.Dispose()}
}
function Invoke-Stage([string]$name,[string]$program,[string[]]$arguments,[string]$failure='') {
    $timer=[Diagnostics.Stopwatch]::StartNew()
    $lines=& $program @arguments 2>&1
    $code=$LASTEXITCODE
    $lines | Set-Content "$root/$name.log"
    $record=[ordered]@{stage=$name;command="$program $arguments";exit=$code;ms=$timer.ElapsedMilliseconds;expectedFailure=$failure}
    $record|ConvertTo-Json -Compress|Add-Content "$root/commands.jsonl"
    Write-Output "$name exit=$code ms=$($record.ms)"
    if (($failure -and (!$code -or ($lines -join ' ') -notmatch $failure)) -or (!$failure -and $code)){
        $lines|Select-Object -Last 8|ForEach-Object {Write-Output "$_"}
        throw "Unexpected outcome $name"
    }
}
Write-SourceZip "$root/stockroom.zip"
Write-SourceZip "$root/repeat.zip"
$hash=(Get-FileHash "$root/stockroom.zip").Hash
if ($hash -ne (Get-FileHash "$root/repeat.zip").Hash){throw 'Zip mismatch'}
"$hash  stockroom.zip"|Set-Content "$root/zip.sha256"
$artifact=((Get-Content "$src/runtime.windows-x64.lock") -split ' ')[0]
$cache="$src/.tools/cache/$artifact"
foreach ($mode in 'missing','altered','bad-runner','online','offline') {
    if ($mode -eq 'online' -and !$Online){continue}
    $folder=Join-Path $root "$mode café"
    [IO.Compression.ZipFile]::ExtractToDirectory("$root/stockroom.zip",$folder)
    if (Compare-Object $before (Get-Manifest $folder)){throw 'Extraction mismatch'}
    Push-Location $folder
    try {
        if ($mode -eq 'missing'){Invoke-Stage $mode ./setup.bat @('offline') 'Missing cache artifact';continue}
        if ($mode -eq 'altered'){
            New-Item -ItemType Directory .tools/cache|Out-Null
            Set-Content ".tools/cache/$artifact" 'invalid test bytes'
            Invoke-Stage $mode ./setup.bat @('offline') 'SHA-256 mismatch'
            if(Test-Path .tools/php){throw 'Executed altered cache'}
            continue
        }
        if ($mode -eq 'bad-runner'){
            New-Item -ItemType Directory .tools/cache|Out-Null
            Copy-Item -LiteralPath $cache -Destination .tools/cache
            Set-Content ".tools/cache/phpunit-13.5.7.phar" 'invalid runner'
            Invoke-Stage $mode ./setup.bat @('offline') 'SHA-256 mismatch for phpunit'
            if(Test-Path .tools/php){throw 'Accepted altered PHPUnit'}
            continue
        }
        if ($mode -eq 'offline'){
            New-Item -ItemType Directory .tools/cache|Out-Null
            Copy-Item -LiteralPath $cache -Destination .tools/cache
            Copy-Item -LiteralPath (Join-Path (Split-Path $cache) 'phpunit-13.5.7.phar') -Destination .tools/cache
        }
        Invoke-Stage "$mode-setup" ./setup.bat @($mode)
        Invoke-Stage "$mode-fast" ./verify.bat @('fast')
        Invoke-Stage "$mode-full" ./verify.bat @('full')
        if ($mode -eq 'offline'){
            Invoke-Stage keyboard pwsh @('-NoProfile','-File','tests/keyboard.ps1')
            Invoke-Stage browser pwsh @('-NoProfile','-File','tests/browser.ps1')
            if ($MySQLHome){Invoke-Stage mysql pwsh @('-NoProfile','-File','tests/mysql.ps1',$MySQLHome)}
        }
        $after=Get-Manifest $folder
        $after|Set-Content "$root/$mode-after.sha256"
        if (Compare-Object $before $after){throw "Source changed during $mode"}
        if ($mode -eq 'online'){$cache="$folder/.tools/cache/$artifact"}
    } finally {Pop-Location}
}
$original=Get-Manifest $src
$original|Set-Content "$root/after.sha256"
if (Compare-Object $before $original){throw 'Original source changed'}
Write-Output "PASS $($before.Count) files, deterministic ZIP $hash"
