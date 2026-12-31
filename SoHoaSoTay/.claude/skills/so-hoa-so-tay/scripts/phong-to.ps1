# Turns a phone photo the right way up and cuts it into enlarged, overlapping strips.
param([Parameter(Mandatory)][string]$Anh, [Parameter(Mandatory)][string]$Ra, [int]$Dai = 4, [int]$Rong = 1800)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing
$img = [System.Drawing.Image]::FromFile((Resolve-Path -LiteralPath $Anh).ProviderPath)
$huong = 1
try { $huong = [BitConverter]::ToInt16($img.GetPropertyItem(0x0112).Value, 0) } catch {}
switch ($huong) { 3 { $img.RotateFlip('Rotate180FlipNone') } 6 { $img.RotateFlip('Rotate90FlipNone') } 8 { $img.RotateFlip('Rotate270FlipNone') } }
$thuMuc = (New-Item -ItemType Directory -Force -Path $Ra).FullName
$buoc = [int]($img.Height / $Dai); $mep = [int]($buoc * 0.12)
for ($i = 0; $i -lt $Dai; $i++) {
    $y = [Math]::Max(0, $i * $buoc - $mep); $cao = [Math]::Min($img.Height - $y, $buoc + 2 * $mep)
    $bmp = New-Object System.Drawing.Bitmap -ArgumentList $Rong, ([int]($cao * $Rong / $img.Width))
    $g = [System.Drawing.Graphics]::FromImage($bmp); $g.InterpolationMode = 'HighQualityBicubic'
    $g.DrawImage($img, (New-Object System.Drawing.Rectangle 0, 0, $bmp.Width, $bmp.Height), (New-Object System.Drawing.Rectangle 0, $y, $img.Width, $cao), 'Pixel')
    $tep = Join-Path $thuMuc ("dai-{0}.png" -f ($i + 1)); $bmp.Save($tep, [System.Drawing.Imaging.ImageFormat]::Png); $g.Dispose(); $bmp.Dispose(); $tep
}
$img.Dispose()
