# 使い方: .\deploy.ps1 [-DryRun] [-All]
#   既定: 前回アップロード後に変更されたファイルだけ送る
param([switch]$DryRun, [switch]$All)
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot

$conf = Join-Path $PSScriptRoot 'deploy.local.ps1'
if (-not (Test-Path $conf)) { throw 'deploy.local.ps1 がありません（deploy.local.ps1.example をコピーして作成）' }
. $conf
if (-not $FtpPass) { throw 'deploy.local.ps1 に FtpPass が未設定です' }

$exclude = @(
    '^\.git/', '^\.gitignore$', '^\.claude/', '^\.env', '^README\.md$', '^deploy', '^\.deploy_state\.json$',
    '^tools/', '^tests/', '^exports/', '^docs/', '\.sql$', '^config\.local\.php$', '\.example$',
    '^assessment/(debug|test|gemini_check)\.php$', '^library\.html$'
)
$stateFile = Join-Path $PSScriptRoot '.deploy_state.json'
$state = @{}
if (-not $All -and (Test-Path $stateFile)) {
    (Get-Content $stateFile -Raw | ConvertFrom-Json).PSObject.Properties | ForEach-Object { $state[$_.Name] = $_.Value }
}

$targets = @()
Get-ChildItem -Recurse -File | ForEach-Object {
    $rel = $_.FullName.Substring($PSScriptRoot.Length + 1).Replace('\', '/')
    foreach ($p in $exclude) { if ($rel -match $p) { return } }
    $hash = (Get-FileHash $_.FullName -Algorithm SHA1).Hash
    if ($state[$rel] -ne $hash) { $targets += [pscustomobject]@{ Rel = $rel; Hash = $hash; Path = $_.FullName } }
}

if (-not $targets) { Write-Host '変更なし。アップロード対象はありません。'; exit 0 }
Write-Host "アップロード対象 ($($targets.Count) 件):"
$targets | ForEach-Object { Write-Host "  $($_.Rel)" }
if ($DryRun) { Write-Host '(DryRun: 送信していません)'; exit 0 }

$scheme = 'ftp'
$tlsArgs = @()
if ($UseTls) { $tlsArgs = @('--ssl-reqd') }

$credFile = [System.IO.Path]::GetTempFileName()
[System.IO.File]::WriteAllText($credFile, "user = `"${FtpUser}:${FtpPass}`"`n", [System.Text.Encoding]::ASCII)

try {
    foreach ($t in $targets) {
        $url = "$scheme`://$FtpHost/$RemoteDir/$($t.Rel)"
        & curl.exe -sS --fail -K $credFile @tlsArgs --ftp-create-dirs -T $t.Path $url
        if ($LASTEXITCODE -ne 0) { throw "アップロード失敗: $($t.Rel)" }
        $state[$t.Rel] = $t.Hash
        $state | ConvertTo-Json | Set-Content $stateFile -Encoding utf8
        Write-Host "OK  $($t.Rel)"
    }
} finally {
    Remove-Item $credFile -Force -ErrorAction SilentlyContinue
}
Write-Host '完了'
