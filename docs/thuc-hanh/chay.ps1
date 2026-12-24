# Ban thuc hanh An Nam Cafe: http://localhost:8125/thuc-hanh - chi mo duoc tren may nay, du lieu rieng, khong dung toi quan that.
$ErrorActionPreference = 'Stop'
$cho = $PSScriptRoot
$diaChi = 'http://localhost:8125/thuc-hanh'
if (Get-NetTCPConnection -State Listen -LocalPort 8125 -ErrorAction SilentlyContinue) {
    Write-Host "Ban thuc hanh da chay san tai $diaChi"
    Start-Process $diaChi
    exit 0
}
$php = Get-ChildItem -LiteralPath (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages') -Filter php.exe -Recurse -ErrorAction SilentlyContinue |
    Where-Object FullName -Match 'PHP\.PHP\.8\.4_' | Select-Object -First 1 -ExpandProperty FullName
if (-not $php) { throw 'Khong tim thay PHP 8.4 tren may nay.' }
$env:PHP_INI_SCAN_DIR = (Resolve-Path (Join-Path $cho '..\..\.php-ini')).Path
try { $Host.UI.RawUI.WindowTitle = 'Thuc hanh An Nam Cafe - dong cua so nay la tat' } catch { }
Write-Host 'Dang chuan bi du lieu thuc hanh...'
& $php (Join-Path $cho 'dung.php') mau
if ($LASTEXITCODE -ne 0) { throw 'Chua dung duoc du lieu thuc hanh.' }
& $php (Join-Path $cho 'dung.php') 1
if ($LASTEXITCODE -ne 0) { throw 'Chua dung duoc du lieu thuc hanh.' }
Move-Item -Force (Join-Path $cho 'du-lieu\bai-moi.sqlite') (Join-Path $cho 'du-lieu\bai.sqlite')
Write-Host "Mo trinh duyet tai $diaChi - khong dung cho ban hang that. Dong cua so nay de tat."
if (-not $env:THUC_HANH_KHONG_MO) { Start-Process $diaChi }
$congKhai = (Resolve-Path (Join-Path $cho '..\..\app\public')).Path
Set-Location -LiteralPath $congKhai
& $php -S localhost:8125 -t . (Join-Path $cho 'cong.php')
