# Don cac tep trung "(1)" do giai nen hai lan. KHONG xoa: chuyen vao thu muc _tep_trung de ban kiem tra roi tu xoa.
# Chi chuyen tep "X(1).ext" khi tep goc "X.ext" ton tai canh no VA noi dung giong het (so SHA-256).
$root = $PSScriptRoot
$dest = Join-Path $root '_tep_trung'
$moved = 0; $kept = @()
Get-ChildItem -LiteralPath $root -Recurse -File -Force | Where-Object { $_.Name -like '*(1)*' -and $_.FullName -notlike "$dest*" } | ForEach-Object {
    $orig = Join-Path $_.DirectoryName ($_.Name -replace '\(1\)', '')
    if ((Test-Path -LiteralPath $orig) -and ((Get-FileHash -LiteralPath $orig).Hash -eq (Get-FileHash -LiteralPath $_.FullName).Hash)) {
        $rel = $_.FullName.Substring($root.Length).TrimStart('\')
        $target = Join-Path $dest $rel
        New-Item -ItemType Directory -Force -Path (Split-Path -Parent $target) | Out-Null
        Move-Item -LiteralPath $_.FullName -Destination $target
        $moved++
    } else { $kept += $_.FullName }
}
Write-Host "Da chuyen $moved tep trung vao $dest"
if ($kept.Count -gt 0) { Write-Host "Giu nguyen (khong co tep goc giong het):"; $kept | ForEach-Object { Write-Host "  $_" } }
Read-Host 'Nhan Enter de dong'
