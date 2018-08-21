#requires -Version 7
$ErrorActionPreference='Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)
$dir='.runtime/keys-'+[guid]::NewGuid().ToString('N').Substring(0,12)
New-Item -ItemType Directory $dir|Out-Null
$env:INVENTORY_DB="$dir/keyboard.sqlite"
$env:STOCKROOM_ENGINE='sqlite'
foreach ($phase in 'save','reopen'){
    $shell=Start-Process -FilePath $env:ComSpec -ArgumentList '/d /c run.bat' -WindowStyle Hidden -PassThru -RedirectStandardError "$dir/$phase.log"
    $child=$null
    try {
        $until=[datetime]::UtcNow.AddSeconds(10)
        do {
            Start-Sleep -Milliseconds 300
            if ($shell.HasExited -or [datetime]::UtcNow -gt $until){throw 'Launcher unavailable. Check port 8731.'}
            $child=Get-CimInstance Win32_Process -Filter "ParentProcessId=$($shell.Id) AND Name='php.exe'" |
                Where-Object {$_.ExecutablePath -eq (Resolve-Path '.tools/php/php.exe').Path -and $_.CommandLine.Contains('127.0.0.1:8731')}
        } until ($child)
        if (!(Select-String -Path "$dir/$phase.log" -SimpleMatch 'started' -Quiet)){throw 'Startup unconfirmed'}
        node tests/keyboard.mjs "$dir/profile-$phase" $phase
        if($LASTEXITCODE){throw 'Keyboard check failed'}
    } finally {
        if ($child -and !$shell.HasExited) {
            $running=Get-CimInstance Win32_Process -Filter "ProcessId=$($child.ProcessId)"
            if ($running.ParentProcessId -eq $shell.Id -and $running.CreationDate -eq $child.CreationDate){
                Stop-Process -Id $child.ProcessId
            }
        }
        if (!$shell.WaitForExit(5000)){Stop-Process -Id $shell.Id}
    }
}
