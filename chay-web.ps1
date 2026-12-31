# Chay web cua quan tren may nay: http://127.0.0.1:8001. Can cong khac thi them -Port, vi du: chay-web.ps1 -Port 8002
param([int]$Port = 8001)
# Dung SQLite (app\database\database.sqlite) co du lieu mau. Khong dung MySQL that.
$ErrorActionPreference = 'Continue'
# Loi tat trong shell:startup chay file nay moi khi dang nhap Windows. Web da chay thi khong mo them ban nua.
if (Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue) {
    Write-Host "Web da chay san tai http://127.0.0.1:$Port/login, khong can mo them."
    Start-Sleep -Seconds 8
    exit 0
}
$Host.UI.RawUI.WindowTitle = 'Web quan dang chay - dong cua so nay la tat web'
# Tat che do boi den chu cua cua so nay: neu khong, bam chuot vao day se lam web dung lai cho toi khi nhan phim.
try {
    $console = Add-Type -Namespace WebQuan -Name Console -PassThru -MemberDefinition @'
[DllImport("kernel32.dll")] public static extern System.IntPtr GetStdHandle(int handle);
[DllImport("kernel32.dll")] public static extern bool GetConsoleMode(System.IntPtr handle, out uint mode);
[DllImport("kernel32.dll")] public static extern bool SetConsoleMode(System.IntPtr handle, uint mode);
'@
    $keyboard = $console::GetStdHandle(-10)
    [uint32]$mode = 0
    if ($console::GetConsoleMode($keyboard, [ref]$mode)) { [void]$console::SetConsoleMode($keyboard, [uint32](($mode -band 0xFFBF) -bor 0x80)) }
} catch { }
$app = Join-Path $PSScriptRoot 'app'
$php = Get-ChildItem -LiteralPath (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages') -Filter php.exe -Recurse -ErrorAction SilentlyContinue |
    Where-Object FullName -Match 'PHP\.PHP\.8\.4_' | Select-Object -First 1 -ExpandProperty FullName
if (-not $php) { $php = (Get-Command php -ErrorAction SilentlyContinue).Source }
if (-not $php) { Write-Host 'Khong tim thay PHP 8.4.'; Read-Host 'Nhan Enter de dong'; exit 1 }
Write-Host "PHP: $php"

# Bat cac extension con thieu (pdo_sqlite, sqlite3, mbstring, openssl, fileinfo, bcmath, gd de ve phieu in,
# zip de sao luu va xuat Excel) chi cho phien nay.
$loaded = (& $php -m) | ForEach-Object { $_.Trim().ToLower() }
$need = 'pdo_sqlite','sqlite3','mbstring','openssl','fileinfo','bcmath','curl','gd','zip' | Where-Object { $loaded -notcontains $_ }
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
# Moi tep .ini o day deu duoc PHP doc: chi de mot tep, khong thi cung mot extension bi bat hai lan.
Get-ChildItem -LiteralPath $iniDir -Filter *.ini | Where-Object Name -ne 'quan.ini' | Remove-Item -Force -ErrorAction SilentlyContinue
Set-Content -LiteralPath (Join-Path $iniDir 'quan.ini') -Value $lines -Encoding Ascii
$env:PHP_INI_SCAN_DIR = $iniDir
if ($need.Count -gt 0) { Write-Host ('Bat them extension: ' + ($need -join ', ')) }

Set-Location -LiteralPath $app
# Lan dau tren may cua quan moi: hoi thong tin quan, tao khoa va du lieu trong. Quan da cai roi thi bo qua.
if (-not (Test-Path -LiteralPath (Join-Path $app '.env'))) {
    & $php artisan cafe:install "--port=$Port"
    if ($LASTEXITCODE -ne 0) { Write-Host 'Chua cai xong. Chay lai chay-web.bat de lam tiep.'; exit 1 }
}
& $php artisan optimize:clear | Out-Null
# Dung san danh sach goi: neu web va bo hen gio cung tu tao luc mo thi Windows chan mot ben va bo hen gio tat ngay.
& $php artisan package:discover | Out-Null
if (-not (Test-Path -LiteralPath (Join-Path $app 'public\storage'))) { & $php artisan storage:link --no-interaction | Out-Null }
Write-Host ''
Write-Host "Web quan dang chay tai http://127.0.0.1:$Port/login"
Write-Host 'Dong cua so nay de tat may chu.'
# Bo hen gio: tu sao luu, tu ngat ca, ap dung cong thuc den gio. Chay trong cua so nay va tat cung web.
$log = Join-Path $app 'storage\logs\hen-gio.log'
$scheduler = Start-Process -FilePath $php -ArgumentList 'artisan', 'schedule:work' -WorkingDirectory $app -NoNewWindow -PassThru -RedirectStandardOutput $log -RedirectStandardError "$log.loi"
try {
    & $php artisan serve --host=0.0.0.0 --port=$Port
} finally {
    if (-not $scheduler.HasExited) { Stop-Process -Id $scheduler.Id -Force -ErrorAction SilentlyContinue }
}
