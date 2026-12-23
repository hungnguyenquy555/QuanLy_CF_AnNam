# Chay An Nam Cafe tren may nay de kiem tra bang trinh duyet: http://127.0.0.1:8001
# Dung SQLite (app\database\database.sqlite) co du lieu mau. Khong dung MySQL that.
$ErrorActionPreference = 'Continue'
$app = Join-Path $PSScriptRoot 'app'
$php = Get-ChildItem -LiteralPath (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages') -Filter php.exe -Recurse -ErrorAction SilentlyContinue |
    Where-Object FullName -Match 'PHP\.PHP\.8\.4_' | Select-Object -First 1 -ExpandProperty FullName
if (-not $php) { $php = (Get-Command php -ErrorAction SilentlyContinue).Source }
if (-not $php) { Write-Host 'Khong tim thay PHP 8.4.'; Read-Host 'Nhan Enter de dong'; exit 1 }
Write-Host "PHP: $php"

# Bat cac extension con thieu (pdo_sqlite, sqlite3, mbstring, openssl, fileinfo, bcmath) chi cho phien nay.
$loaded = (& $php -m) | ForEach-Object { $_.Trim().ToLower() }
$need = 'pdo_sqlite','sqlite3','mbstring','openssl','fileinfo','bcmath','curl' | Where-Object { $loaded -notcontains $_ }
$iniDir = Join-Path $PSScriptRoot '.php-ini'
New-Item -ItemType Directory -Force -Path $iniDir | Out-Null
$ext = Join-Path (Split-Path -Parent $php) 'ext'
# Khong lo phien ban PHP, nhan anh chup tu dien thoai (toi da 10 MB), giu san ma da bien dich de mo trang nhanh hon,
# du bo nho de xem bao cao ca nam.
$lines = @('expose_php=Off', 'upload_max_filesize=12M', 'post_max_size=16M', 'memory_limit=1024M')
$opcache = Join-Path $ext 'php_opcache.dll'
if (($loaded -notcontains 'zend opcache') -and (Test-Path -LiteralPath $opcache)) { $lines += "zend_extension=`"$opcache`"" }
$lines += 'opcache.enable=1', 'opcache.revalidate_freq=0'
if ($need.Count -gt 0) { $lines += "extension_dir=`"$ext`""; $need | ForEach-Object { $lines += "extension=$_" } }
Set-Content -LiteralPath (Join-Path $iniDir 'an-nam.ini') -Value $lines -Encoding Ascii
$env:PHP_INI_SCAN_DIR = $iniDir
if ($need.Count -gt 0) { Write-Host ('Bat them extension: ' + ($need -join ', ')) }

Set-Location -LiteralPath $app
& $php artisan optimize:clear | Out-Null
if (-not (Test-Path -LiteralPath (Join-Path $app 'public\storage'))) { & $php artisan storage:link --no-interaction | Out-Null }
Write-Host ''
Write-Host 'An Nam Cafe dang chay tai http://127.0.0.1:8001/login'
Write-Host 'Dong cua so nay de tat may chu.'
# Bo hen gio: tu sao luu, tu ngat ca, ap dung cong thuc den gio. Chay trong cua so nay va tat cung web.
$log = Join-Path $app 'storage\logs\hen-gio.log'
$scheduler = Start-Process -FilePath $php -ArgumentList 'artisan', 'schedule:work' -WorkingDirectory $app -NoNewWindow -PassThru -RedirectStandardOutput $log -RedirectStandardError "$log.loi"
try {
    & $php artisan serve --host=0.0.0.0 --port=8001
} finally {
    if (-not $scheduler.HasExited) { Stop-Process -Id $scheduler.Id -Force -ErrorAction SilentlyContinue }
}
