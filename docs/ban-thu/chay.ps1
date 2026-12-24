# Ban thu An Nam Cafe: http://localhost:8123/login - chi mo duoc tren may nay, du lieu rieng, khong dung toi quan that.
$ErrorActionPreference = 'Stop'
$cho = $PSScriptRoot
$diaChi = 'http://localhost:8123/login'
if (Get-NetTCPConnection -State Listen -LocalPort 8123 -ErrorAction SilentlyContinue) {
    Write-Host "Ban thu da chay san tai $diaChi"
    Start-Process $diaChi
    exit 0
}
$php = Get-ChildItem -LiteralPath (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages') -Filter php.exe -Recurse -ErrorAction SilentlyContinue |
    Where-Object FullName -Match 'PHP\.PHP\.8\.4_' | Select-Object -First 1 -ExpandProperty FullName
if (-not $php) { throw 'Khong tim thay PHP 8.4 tren may nay.' }
$env:PHP_INI_SCAN_DIR = (Resolve-Path (Join-Path $cho '..\..\.php-ini')).Path
try { $Host.UI.RawUI.WindowTitle = 'Ban thu An Nam Cafe - dong cua so nay la tat' } catch { }
Write-Host 'Dang chuan bi du lieu mau den hom nay...'
& $php (Join-Path $cho 'dung.php')
if ($LASTEXITCODE -ne 0) { throw 'Chua dung duoc ban thu.' }
& $php (Join-Path $cho 'sinh.php')
if ($LASTEXITCODE -ne 0) { Write-Host 'Chua them duoc du lieu mau moi, van mo ban thu voi du lieu cu.' }
Write-Host "Ban thu dang chay tai $diaChi - khong dung cho ban hang that. Dong cua so nay de tat."
if (-not $env:BAN_THU_KHONG_MO) { Start-Process $diaChi }
Set-Location -LiteralPath (Resolve-Path (Join-Path $cho '..\..\app\public')).Path
& $php -S localhost:8123 -t . (Join-Path $cho 'dieu-huong.php')
