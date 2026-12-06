# Don cac tep trung kieu "X(1).ext", "X(2).ext"... do giai nen de len thu muc cu.
# KHONG xoa: chi chuyen vao thu muc _tep_trung (giu nguyen cau truc thu muc) de ban xem lai roi tu xoa.
# Lay Git lam chuan: tep trung ma Git KHONG quan ly va co tep goc nam canh no thi chuyen di, ke ca khi noi
# dung khac ban goc (do la ban cu; ban dung nam trong Git hoac la tep goc). Tep Git co quan ly thi giu nguyen.
# Neu khong tim thay Git, chi chuyen tep giong het ban goc (so SHA-256) nhu cach cu.
# Bo qua: .git, node_modules, _tep_trung. Chay: don-tep-trung.bat
param([switch]$KhongDung)

$root = $PSScriptRoot
$dest = Join-Path $root '_tep_trung'
$skipDirs = @('.git', 'node_modules', '_tep_trung')

# Tim git: tren PATH, roi Git for Windows, roi ban Git di kem Visual Studio.
$git = (Get-Command git -ErrorAction SilentlyContinue).Source
if (-not $git) {
    $candidates = @("$env:ProgramFiles\Git\cmd\git.exe", "${env:ProgramFiles(x86)}\Git\cmd\git.exe")
    $candidates += Get-ChildItem -Path "$env:ProgramFiles\Microsoft Visual Studio\*\*\Common7\IDE\CommonExtensions\Microsoft\TeamFoundation\Team Explorer\Git\cmd\git.exe" -ErrorAction SilentlyContinue | ForEach-Object FullName
    $git = $candidates | Where-Object { $_ -and (Test-Path -LiteralPath $_) } | Select-Object -First 1
}
$tracked = $null
if ($git -and (Test-Path -LiteralPath (Join-Path $root '.git'))) {
    $tracked = New-Object 'System.Collections.Generic.HashSet[string]' ([StringComparer]::OrdinalIgnoreCase)
    & $git -C $root --no-optional-locks -c core.quotepath=off ls-files | ForEach-Object { [void]$tracked.Add(($_ -replace '/', '\')) }
    Write-Host "Dung Git: $git ($($tracked.Count) tep dang duoc quan ly)"
} else {
    Write-Host 'Khong tim thay Git: chi chuyen tep giong het ban goc.'
}

# Duyet thu muc (ca vendor), bo qua .git, node_modules va _tep_trung.
$files = New-Object System.Collections.Generic.List[System.IO.FileInfo]
$stack = New-Object System.Collections.Stack
$stack.Push((Get-Item -LiteralPath $root))
while ($stack.Count -gt 0) {
    $dir = $stack.Pop()
    foreach ($item in (Get-ChildItem -LiteralPath $dir.FullName -Force -ErrorAction SilentlyContinue)) {
        if ($item.PSIsContainer) {
            # Khong di vao lien ket thu muc (junction/symlink) de tranh lap vo han.
            if ($skipDirs -notcontains $item.Name -and -not ($item.Attributes -band [IO.FileAttributes]::ReparsePoint)) { $stack.Push($item) }
        } elseif ($item.Name -match '\(\d+\)') {
            $files.Add($item)
        }
    }
}
Write-Host "Tim thay $($files.Count) tep co dang (so) trong ten."

$moved = @(); $kept = @(); $same = 0; $older = 0
foreach ($f in $files) {
    $rel = $f.FullName.Substring($root.Length).TrimStart('\')
    if ($tracked -and $tracked.Contains($rel)) { $kept += "$rel  (Git dang quan ly tep nay)"; continue }
    $orig = Join-Path $f.DirectoryName ($f.Name -replace ' ?\(\d+\)', '')
    if (-not (Test-Path -LiteralPath $orig)) { $kept += "$rel  (khong co tep goc nam canh no)"; continue }
    $isSame = (Get-FileHash -LiteralPath $orig).Hash -eq (Get-FileHash -LiteralPath $f.FullName).Hash
    if (-not $isSame -and -not $tracked) { $kept += "$rel  (khac tep goc)"; continue }
    $target = Join-Path $dest $rel
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $target) | Out-Null
    Move-Item -LiteralPath $f.FullName -Destination $target -Force
    if ($isSame) { $same++ } else { $older++; $moved += "$rel  (KHAC tep goc: ban cu)" }
}

$report = @(
    "Don tep trung luc $(Get-Date -Format 'yyyy-MM-dd HH:mm')",
    "Da chuyen $($same + $older) tep vao $dest",
    "  - $same tep giong het tep goc",
    "  - $older tep khac tep goc (ban cu, liet ke duoi day)"
) + @($moved | Sort-Object)
if ($kept.Count -gt 0) { $report += @('', "Giu nguyen $($kept.Count) tep:") + @($kept | Sort-Object) }
if ($same + $older -gt 0) {
    $report | Set-Content -LiteralPath (Join-Path $dest 'bao-cao.txt') -Encoding UTF8
    Write-Host "Bao cao: $(Join-Path $dest 'bao-cao.txt')"
}
$report | ForEach-Object { Write-Host $_ }
if (-not $KhongDung) { Read-Host 'Nhan Enter de dong' }
