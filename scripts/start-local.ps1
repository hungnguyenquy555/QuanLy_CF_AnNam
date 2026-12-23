param([int]$Port = 8000)

$ErrorActionPreference = 'Stop'
$project = Split-Path -Parent $PSScriptRoot
$app = Join-Path $project 'app'
$php = Get-ChildItem -LiteralPath (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages') -Filter php.exe -Recurse -ErrorAction SilentlyContinue |
    Where-Object FullName -Match 'PHP\.PHP\.8\.4_' | Select-Object -First 1 -ExpandProperty FullName
if (-not $php) { throw 'PHP 8.4 was not found. Install PHP 8.4 first.' }
$mysql = 'C:\Program Files\MySQL\MySQL Server 8.4\bin\mysqld.exe'
$config = Join-Path $env:USERPROFILE '.cache\an-nam-mysql\my.ini'
if (-not (Test-Path -LiteralPath $mysql) -or -not (Test-Path -LiteralPath $config)) {
    throw 'Local MySQL setup is missing. See README_AN_NAM.md.'
}
if (-not (Get-NetTCPConnection -LocalPort 3307 -State Listen -ErrorAction SilentlyContinue)) {
    Start-Process -FilePath $mysql -ArgumentList "--defaults-file=$config" -WindowStyle Hidden
    Start-Sleep -Seconds 2
}
if (-not (Get-NetTCPConnection -LocalPort 3307 -State Listen -ErrorAction SilentlyContinue)) {
    throw 'MySQL did not start on port 3307.'
}
Set-Location -LiteralPath $app
if (-not (Test-Path -LiteralPath (Join-Path $app 'public\storage'))) { & $php artisan storage:link --no-interaction | Out-Null }
Write-Host "An Nam Cafe is starting at http://127.0.0.1:$Port/login"
# Bo hen gio: tu sao luu, tu ngat ca, ap dung cong thuc den gio. Chay trong cua so nay va tat cung web.
$log = Join-Path $app 'storage\logs\hen-gio.log'
$scheduler = Start-Process -FilePath $php -ArgumentList 'artisan', 'schedule:work' -WorkingDirectory $app -NoNewWindow -PassThru -RedirectStandardOutput $log -RedirectStandardError "$log.loi"
try {
    & $php artisan serve --host=0.0.0.0 --port=$Port
} finally {
    if (-not $scheduler.HasExited) { Stop-Process -Id $scheduler.Id -Force -ErrorAction SilentlyContinue }
}
