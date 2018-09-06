#requires -Version 7
$ErrorActionPreference='Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)
$file,$hash=(Get-Content phpunit.lock).Split(' ')
if ($file -ne 'phpunit-13.5.7.phar' -or (Get-FileHash ".tools/cache/$file").Hash -ne $hash){throw 'Unexpected PHPUnit artifact'}
$dir=Join-Path $pwd ('.runtime/phpunit-audit-'+[guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory $dir|Out-Null
Write-Output $dir
Invoke-WebRequest "https://phar.phpunit.de/$file.cdx.xml" -OutFile "$dir/components.xml"
[xml]$xml=Get-Content "$dir/components.xml" -Raw
if ((Get-FileHash ".tools/cache/$file" -Algorithm SHA512).Hash -ne $xml.bom.metadata.component.hashes.hash.InnerText){throw 'SBOM hash mismatch'}
$parts=@($xml.bom.metadata.component)+@($xml.bom.components.component)
$queries=foreach($component in $parts){
    if (!$component.purl -and $component.name -in 'dom','filter','json','libxml','mbstring','phar','tokenizer','xmlwriter','php'){continue}
    if ($component.purl -notmatch '^pkg:composer/([^@]+)@v?(.+)$'){throw "Check component $($component.name)"}
    @{package=@{ecosystem='Packagist';name=$Matches[1]};version=$Matches[2]}
}
$payload=@{queries=@($queries)}|ConvertTo-Json -Depth 6
$payload|Set-Content "$dir/queries.json"
$response=Invoke-WebRequest -Uri 'https://api.osv.dev/v1/querybatch' -Method Post -ContentType 'application/json' -Body $payload -TimeoutSec 40
$response.Content|Set-Content "$dir/output.json"
$data=($response.Content|ConvertFrom-Json).results
if ($data.Count -ne $queries.Count){throw 'Incomplete response'}
$findings=0
for($i=0;$i -lt $data.Count;$i++){
    if ($data[$i].next_page_token){throw 'More pages required'}
    if ($data[$i].vulns){
        $findings++
        Write-Output "$($queries[$i].package.name) $($data[$i].vulns.id)"
    }
}
Write-Output "$($queries.Count) components queried, $findings components with findings"
if($findings){exit 1}
