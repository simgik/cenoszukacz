# Generuje og-image.png (1200x630) w stylu marki CenoSzukacz.
# Czysto-ASCII zrodlo; polskie znaki budowane przez [char] aby uniknac problemow z kodowaniem.
Add-Type -AssemblyName System.Drawing

$W = 1200; $H = 630
$bmp = New-Object System.Drawing.Bitmap($W, $H)
$g = [System.Drawing.Graphics]::FromImage($bmp)
$g.SmoothingMode     = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
$g.TextRenderingHint = [System.Drawing.Text.TextRenderingHint]::AntiAlias
$g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic

# Kolory marki
$cBg     = [System.Drawing.Color]::FromArgb(13,13,13)    # #0d0d0d
$cText   = [System.Drawing.Color]::FromArgb(240,240,240) # #f0f0f0
$cAccent = [System.Drawing.Color]::FromArgb(249,129,0)   # #f98100
$cMuted  = [System.Drawing.Color]::FromArgb(119,119,119) # #777
$cBody   = [System.Drawing.Color]::FromArgb(170,170,170) # #aaa
$cBorder = [System.Drawing.Color]::FromArgb(42,42,42)    # #2a2a2a

$g.Clear($cBg)

# Polskie znaki
$oA = [char]0x00F3  # o-kreska (male)
$oU = [char]0x00D3  # O-kreska (wielkie)
$nA = [char]0x0144  # n-kreska
$eO = [char]0x0119  # e-ogonek
$sA = [char]0x015B  # s-kreska
$bul= [char]0x00B7  # bullet

# Czcionki — prawdziwy Barlow Condensed (zainstalowany). Rodziny niosa wage,
# wiec FontStyle::Regular (inaczej GDI+ dorabia faux-bold).
$fLogo = New-Object System.Drawing.Font("Barlow Condensed ExtraBold", 138, [System.Drawing.FontStyle]::Regular, [System.Drawing.GraphicsUnit]::Pixel)
$fTag  = New-Object System.Drawing.Font("Barlow Condensed SemiBold", 31, [System.Drawing.FontStyle]::Regular, [System.Drawing.GraphicsUnit]::Pixel)
$fBody = New-Object System.Drawing.Font("Barlow Condensed", 33, [System.Drawing.FontStyle]::Regular, [System.Drawing.GraphicsUnit]::Pixel)
$fDom  = New-Object System.Drawing.Font("Barlow Condensed ExtraBold", 36, [System.Drawing.FontStyle]::Regular, [System.Drawing.GraphicsUnit]::Pixel)

# Sprawdzenie podstawienia czcionki
Write-Output ("LOGO FONT = " + $fLogo.Name)
Write-Output ("TAG  FONT = " + $fTag.Name)
Write-Output ("BODY FONT = " + $fBody.Name)

$sf = [System.Drawing.StringFormat]::GenericTypographic

$bText   = New-Object System.Drawing.SolidBrush($cText)
$bAccent = New-Object System.Drawing.SolidBrush($cAccent)
$bMuted  = New-Object System.Drawing.SolidBrush($cMuted)
$bBody   = New-Object System.Drawing.SolidBrush($cBody)

$padL = 80

# Akcentowy pasek (lewy, pionowy) - element marki
$g.FillRectangle($bAccent, $padL, 150, 10, 330)

$xText = $padL + 40

# Tagline (nad wordmarkiem)
$tag = "POR" + $oU + "WNYWARKA CEN     " + $bul + "     POLSKA"
$g.DrawString($tag, $fTag, $bMuted, [single]$xText, [single]155, $sf)

# Wordmark: "Ceno" (bialy) + "Szukacz" (akcent)
$yLogo = 195
$part1 = "Ceno"
$g.DrawString($part1, $fLogo, $bText, [single]$xText, [single]$yLogo, $sf)
$sz1 = $g.MeasureString($part1, $fLogo, [int]0, $sf)
$xPart2 = $xText + $sz1.Width
$g.DrawString("Szukacz", $fLogo, $bAccent, [single]$xPart2, [single]$yLogo, $sf)

# Podtytul (dwie linie)
$l1 = "Najta" + $nA + "sze oferty z polskich sklep" + $oA + "w."
$l2 = "Wpisz nazw" + $eO + " produktu lub kod EAN " + $bul + " bez logowania, bez " + $sA + "ledzenia."
$g.DrawString($l1, $fBody, $bBody, [single]$xText, [single]400, $sf)
$g.DrawString($l2, $fBody, $bBody, [single]$xText, [single]442, $sf)

# Dolny separator + domena
$pen = New-Object System.Drawing.Pen($cBorder, 1)
$g.DrawLine($pen, $padL, 540, ($W - $padL), 540)
$dom = "cenoszukacz.maszmnie.pl"
$g.DrawString($dom, $fDom, $bAccent, [single]$padL, [single]558, $sf)

# Zapis PNG
# Skrypt zyje w assets/tools/ -> obrazek zapisujemy do assets/img/
$out = Join-Path $PSScriptRoot "..\img\og-image.png"
$out = [System.IO.Path]::GetFullPath($out)
$bmp.Save($out, [System.Drawing.Imaging.ImageFormat]::Png)

$g.Dispose(); $bmp.Dispose()
Write-Output ("SAVED " + $out + " (" + $W + "x" + $H + ")")
