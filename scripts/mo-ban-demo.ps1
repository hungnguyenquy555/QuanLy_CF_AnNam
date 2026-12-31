# Ban demo de cho nguoi khac xem: quan gia "Ca phe Mau", du lieu rieng, khong dung toi du lieu cua quan that.
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$php = Get-ChildItem -LiteralPath (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages') -Filter php.exe -Recurse -ErrorAction SilentlyContinue |
    Where-Object FullName -Match 'PHP\.PHP\.8\.4_' | Select-Object -First 1 -ExpandProperty FullName
if (-not $php) { $php = (Get-Command php -ErrorAction SilentlyContinue).Source }
if (-not $php) { throw 'Khong tim thay PHP 8.4 tren may nay.' }
$iniDir = Join-Path $root '.php-ini'
if (Test-Path -LiteralPath $iniDir) { $env:PHP_INI_SCAN_DIR = $iniDir }
try { $Host.UI.RawUI.WindowTitle = 'Ban demo - dong cua so nay la tat' } catch { }
Set-Location -LiteralPath (Join-Path $root 'app')
& $php artisan cafe:open-demo --browser
exit $LASTEXITCODE
