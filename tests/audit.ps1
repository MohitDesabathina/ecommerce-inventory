#requires -Version 7
param([Parameter(Mandatory)][string]$MySQLHome)
$ErrorActionPreference='Stop'
$mysql=(Resolve-Path "$MySQLHome/bin/mysqld.exe").Path
Set-Location (Split-Path -Parent $PSScriptRoot)
$target=Join-Path $pwd ('.runtime/audit-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory $target|Out-Null
Write-Output $target
$php,$sha=(Get-Content runtime.windows-x64.lock).Split(' ')
$server,$mysqlsha=(Get-Content runtime.mysql-windows-x64.lock).Split(' ')
if ((Get-FileHash ".tools/cache/$php").Hash -ne $sha -or (Get-FileHash $mysql).Hash -ne $mysqlsha){throw 'Runtime hash mismatch'}
$sqlite=[regex]::Match((./php.bat --ri pdo_sqlite | Out-String),'\d+\.\d+\.\d+').Value
if ($LASTEXITCODE -or $sqlite -notmatch '^\d+\.\d+\.\d+$'){throw 'SQLite probe failed'}
$components=[ordered]@{'php:php'=$php.Split('-')[1];'sqlite:sqlite'=$sqlite;'oracle:mysql'=$server.Split('-')[1].Replace('.exe','')}
$issues=0
foreach($part in $components.Keys){
    $version=$components[$part]
    $cpe="cpe:2.3:a:${part}:${version}:*:*:*:*:*:*:*"
    $url='https://services.nvd.nist.gov/rest/json/cves/2.0?cpeName='+[uri]::EscapeDataString($cpe)+'&isVulnerable'
    $file=$part.Split(':')[1]
    $row=[ordered]@{utc=[datetime]::UtcNow.ToString('o');cpe=$cpe;url=$url}
    try {
        $response=Invoke-WebRequest $url -TimeoutSec 30
        $data=$response.Content|ConvertFrom-Json
        if($null -eq $data.totalResults){throw 'Invalid response'}
        $row.status=$response.StatusCode
        $row.total=$data.totalResults
        $row.matches=@($data.vulnerabilities|ForEach-Object {$_.cve.id})
        $response.Content|Set-Content "$target/$file.json" -Encoding utf8NoBOM
        if ($row.total){$issues++}
    } catch {
        $row.status='unknown'
        $row.reason=$_.Exception.Message.Split([Environment]::NewLine)[0]
        $issues++
    }
    $row|ConvertTo-Json -Compress|Tee-Object -FilePath "$target/summary.jsonl" -Append
    if($part -ne 'oracle:mysql'){Start-Sleep -Seconds 7}
}
if ($issues){exit 1}
