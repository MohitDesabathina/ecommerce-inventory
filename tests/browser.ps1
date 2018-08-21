$ErrorActionPreference='Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)
$root=(Get-Location).Path
$folder=Join-Path $root ('.runtime/browser-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $folder | Out-Null
Copy-Item src,public $folder -Recurse
Copy-Item tests/browser.js "$folder/public"
$page=Get-Content "$folder/public/index.html" -Raw -Encoding utf8
$router=Get-Content "$folder/public/router.php" -Raw
$utf8=[Text.UTF8Encoding]::new($false)
[IO.File]::WriteAllText("$folder/public/index.html",$page.Replace('<script src="/app.js"></script>','<script src="/app.js"></script><script src="/browser.js"></script>'),$utf8)
[IO.File]::WriteAllText("$folder/public/router.php",$router.Replace("'/' => ['index.html'","'/browser.js'=>['browser.js','text/javascript'], '/' => ['index.html'"),$utf8)
$chrome='C:/Program Files/Google/Chrome/Application/chrome.exe'
if(!(Test-Path $chrome)){throw 'Test requires local Chrome'}
$env:STOCKROOM_ENGINE='sqlite'
foreach($theme in 'light','dark'){
    $port=Get-Random -Minimum 20000 -Maximum 49000
    $env:INVENTORY_DB="$folder/$theme.sqlite"
    $argsList="-n -d extension_dir=""$root/.tools/php/ext"" -d extension=pdo_sqlite -d display_errors=0 -S 127.0.0.1:$port -t public public/router.php"
    $server=Start-Process -FilePath "$root/.tools/php/php.exe" -ArgumentList $argsList -WorkingDirectory $folder -PassThru -WindowStyle Hidden -RedirectStandardError "$folder/$theme-server.log"
    try {
        Start-Sleep -Milliseconds 500
        if($server.HasExited){throw 'Test server not running'}
        $flags=@('--headless','--disable-gpu','--no-first-run','--disable-background-networking','--disable-sync',
            "--user-data-dir=$folder/profile-$theme","--screenshot=$folder/$theme.png",'--window-size=1440,1120',
            '--virtual-time-budget=20000','--dump-dom')
        if($theme -eq 'dark'){$flags+='--force-dark-mode'}
        & $chrome @flags "http://127.0.0.1:$port/" 2> "$folder/$theme-browser.log" | Set-Content "$folder/$theme.html"
        if($LASTEXITCODE -or !(Select-String -Quiet -SimpleMatch '<title>PASS inventory browser</title>' "$folder/$theme.html")){
            throw "Browser checks failed. Inspect $folder/$theme.html"
        }
        Write-Output "PASS $theme $folder/$theme.png"
    } finally {
        if(!$server.HasExited){Stop-Process -Id $server.Id}
    }
}
