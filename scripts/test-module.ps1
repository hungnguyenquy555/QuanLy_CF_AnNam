# Run one module's tests; at most 6 test runs at once on this machine (CLAUDE.md section 6).
# Usage: powershell -NoProfile -ExecutionPolicy Bypass -File D:\QuanLy_CF_AnNam\scripts\test-module.ps1 B03 [-Filter name]
param(
    [Parameter(Mandatory = $true)][string]$Module,
    [string]$Filter = ''
)

# Same PHP settings as the web: chay-web.ps1 writes them here with every missing extension (gd, zip, ...) switched on.
$env:PHP_INI_SCAN_DIR = 'D:\QuanLy_CF_AnNam\.php-ini'
$semaphore = New-Object System.Threading.Semaphore(6, 6, 'Global\AnNamCafeTestSlots')
$acquired = $semaphore.WaitOne([TimeSpan]::FromMinutes(15))
if (-not $acquired) {
    Write-Output 'Timed out waiting for a free test slot (6 runs busy).'
    exit 2
}
$code = 1
try {
    Set-Location 'D:\QuanLy_CF_AnNam\app'
    $arguments = @('artisan', 'test', "tests/Feature/$Module", '--compact')
    if ($Filter -ne '') {
        $arguments += "--filter=$Filter"
    }
    & php @arguments
    $code = $LASTEXITCODE
}
finally {
    [void]$semaphore.Release()
    $semaphore.Dispose()
}
exit $code
