param([int]$Port = 8000)

$ErrorActionPreference = 'Stop'
# Hai web cung chay la hai bo hen gio cung ghi mot nhat ky: da co web o cong nay hoac cong 8001 (chay-web.ps1) thi khong mo them.
$running = Get-NetTCPConnection -LocalPort $Port, 8001 -State Listen -ErrorAction SilentlyContinue | Select-Object -First 1 -ExpandProperty LocalPort
if ($running) {
    Write-Host "Web da chay san tai http://127.0.0.1:$running/login, khong can mo them."
    exit 0
}
$project = Split-Path -Parent $PSScriptRoot
$app = Join-Path $project 'app'
$php = Get-ChildItem -LiteralPath (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages') -Filter php.exe -Recurse -ErrorAction SilentlyContinue |
    Where-Object FullName -Match 'PHP\.PHP\.8\.4_' | Select-Object -First 1 -ExpandProperty FullName
if (-not $php) { throw 'PHP 8.4 was not found. Install PHP 8.4 first.' }
# File nay chi de chay voi MySQL cong 3307. app\.env dang dung SQLite thi chi duong sang chay-web.ps1, khong bao thieu MySQL.
$connection = 'sqlite'
$envFile = Join-Path $app '.env'
if (Test-Path -LiteralPath $envFile) {
    $line = Select-String -LiteralPath $envFile -Pattern '^\s*DB_CONNECTION\s*=\s*["'']?([A-Za-z]+)' | Select-Object -Last 1
    if ($line) { $connection = $line.Matches[0].Groups[1].Value.ToLower() }
}
if ($connection -eq 'sqlite') {
    Write-Host 'app\.env dang dung SQLite (DB_CONNECTION=sqlite), khong can MySQL cong 3307.'
    Write-Host 'Hay mo web bang chay-web.bat (hoac chay-web.ps1) o thu muc goc cua du an: http://127.0.0.1:8001/login'
    Write-Host 'Muon dung MySQL: dat DB_CONNECTION=mysql va dien cac dong DB_HOST, DB_PORT=3307, DB_DATABASE, DB_USERNAME, DB_PASSWORD trong app\.env, roi chay lai file nay.'
    exit 0
}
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
# Giong chay-web.ps1: bat cac extension con thieu va OPcache chi cho phien nay, du bo nho xem bao cao ca nam, nhan anh chup tu
# dien thoai (toi da 10 MB). Hoi PHP dang co gi sau khi bo thu muc ini rieng cua may, vi PHP_INI_SCAN_DIR moi thay the thu muc do.
$iniDir = Join-Path $project '.php-ini\start-local'
New-Item -ItemType Directory -Force -Path $iniDir | Out-Null
$ini = Join-Path $iniDir 'an-nam.ini'
Set-Content -LiteralPath $ini -Value 'expose_php=Off' -Encoding Ascii
$before = (& $php -m) | ForEach-Object { $_.Trim().ToLower() }
$env:PHP_INI_SCAN_DIR = $iniDir
$loaded = (& $php -m) | ForEach-Object { $_.Trim().ToLower() }
$ext = Join-Path (Split-Path -Parent $php) 'ext'
$need = @('pdo_mysql', 'mbstring', 'openssl', 'fileinfo', 'bcmath', 'curl', 'zip', 'gd') + @($before | Where-Object { $_ -and $_ -notmatch '^\[|\s' }) |
    Select-Object -Unique | Where-Object { $loaded -notcontains $_ -and (Test-Path -LiteralPath (Join-Path $ext "php_$_.dll")) }
$lines = @('expose_php=Off', 'upload_max_filesize=12M', 'post_max_size=16M', 'memory_limit=1024M')
$opcache = Join-Path $ext 'php_opcache.dll'
if (($loaded -notcontains 'zend opcache') -and (Test-Path -LiteralPath $opcache)) { $lines += "zend_extension=`"$opcache`"" }
$lines += 'opcache.enable=1', 'opcache.revalidate_freq=0'
if ($need) { $lines += "extension_dir=`"$ext`""; $need | ForEach-Object { $lines += "extension=$_" }; Write-Host ('Bat them extension: ' + ($need -join ', ')) }
Set-Content -LiteralPath $ini -Value $lines -Encoding Ascii
Set-Location -LiteralPath $app
& $php artisan optimize:clear | Out-Null
# Dung san danh sach goi: neu web va bo hen gio cung tu tao luc mo thi Windows chan mot ben va bo hen gio tat ngay.
& $php artisan package:discover | Out-Null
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
