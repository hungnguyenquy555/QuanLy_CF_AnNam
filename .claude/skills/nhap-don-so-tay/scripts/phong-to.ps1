# Turns a notebook photo upright (EXIF) and cuts it into overlapping strips that are easy to read.
#   powershell -NoProfile -File phong-to.ps1 -Anh "C:\path\photo.jpg" -Ra "C:\path\out" [-Dai 6] [-Xoay 90]
# Prints one line per picture written: first the whole page, then the strips from top to bottom.
# ASCII only: Windows PowerShell 5.1 misreads other letters in a file without a BOM.
param(
    [Parameter(Mandatory = $true)][string]$Anh,
    [Parameter(Mandatory = $true)][string]$Ra,
    [int]$Dai = 0,        # number of strips, 0 = choose from the shape of the page
    [int]$Rong = 1800,    # width of a strip in pixels
    [int]$Xoay = 0        # extra turn clockwise (90, 180, 270) when the photo has no EXIF direction
)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Drawing
$cao = 1100      # wanted height of a strip in pixels
$chong = 0.15    # part of a strip that is repeated in the next one, so no line is cut in half

function Save-Vung([System.Drawing.Image]$Goc, [System.Drawing.RectangleF]$Vung, [int]$RongMoi, [string]$Tep) {
    $caoMoi = [int][Math]::Round($Vung.Height * $RongMoi / $Vung.Width)
    $moi = New-Object System.Drawing.Bitmap $RongMoi, $caoMoi
    $ve = [System.Drawing.Graphics]::FromImage($moi)
    try {
        $ve.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
        $dich = New-Object System.Drawing.RectangleF 0, 0, $RongMoi, $caoMoi
        $ve.DrawImage($Goc, $dich, $Vung, [System.Drawing.GraphicsUnit]::Pixel)
        $jpg = [System.Drawing.Imaging.ImageCodecInfo]::GetImageEncoders() | Where-Object { $_.MimeType -eq 'image/jpeg' }
        $chat = New-Object System.Drawing.Imaging.EncoderParameters 1
        $chat.Param[0] = New-Object System.Drawing.Imaging.EncoderParameter ([System.Drawing.Imaging.Encoder]::Quality, [long]88)
        $moi.Save($Tep, $jpg, $chat)
    } finally {
        $ve.Dispose()
        $moi.Dispose()
    }
    Write-Output ('{0}  {1}x{2}' -f $Tep, $RongMoi, $caoMoi)
}

$tepAnh = (Resolve-Path -LiteralPath $Anh).ProviderPath
if (-not (Test-Path -LiteralPath $Ra)) { New-Item -ItemType Directory -Path $Ra | Out-Null }
$Ra = (Resolve-Path -LiteralPath $Ra).ProviderPath
$ten = [System.IO.Path]::GetFileNameWithoutExtension($tepAnh)
$anhGoc = [System.Drawing.Image]::FromFile($tepAnh)
try {
    # EXIF tag 274: 3 = upside down, 6 = needs a quarter turn right, 8 = needs a quarter turn left
    $huong = if ($anhGoc.PropertyIdList -contains 274) { [BitConverter]::ToUInt16($anhGoc.GetPropertyItem(274).Value, 0) } else { 1 }
    $goc = @{ 3 = 180; 6 = 90; 8 = 270 }[[int]$huong] + $Xoay
    switch ($goc % 360) {
        90 { $anhGoc.RotateFlip([System.Drawing.RotateFlipType]::Rotate90FlipNone) }
        180 { $anhGoc.RotateFlip([System.Drawing.RotateFlipType]::Rotate180FlipNone) }
        270 { $anhGoc.RotateFlip([System.Drawing.RotateFlipType]::Rotate270FlipNone) }
    }
    $w = $anhGoc.Width
    $h = $anhGoc.Height
    Save-Vung $anhGoc (New-Object System.Drawing.RectangleF 0, 0, $w, $h) ([Math]::Min(1200, $w)) (Join-Path $Ra "$ten-ca-trang.jpg")
    if ($Dai -lt 1) { $Dai = [Math]::Max(1, [int][Math]::Ceiling(($h * $Rong / $w) / ($cao * (1 - $chong)))) }
    # strips of equal height: the first starts at the top, the last ends at the bottom
    $caoDai = $h / ($Dai - ($Dai - 1) * $chong)
    for ($i = 0; $i -lt $Dai; $i++) {
        $tu = [Math]::Min($i * $caoDai * (1 - $chong), $h - $caoDai)
        Save-Vung $anhGoc (New-Object System.Drawing.RectangleF 0, $tu, $w, $caoDai) $Rong (Join-Path $Ra ('{0}-{1:00}.jpg' -f $ten, ($i + 1)))
    }
} finally {
    $anhGoc.Dispose()
}
