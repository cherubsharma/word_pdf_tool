$ErrorActionPreference = "Stop"
$out = "storage\app\temp_conversions\qrtab.txt"
$lines = @()

$resp = Invoke-WebRequest -Uri "http://127.0.0.1:8011/" -UseBasicParsing
$html = $resp.Content

$lines += "HOME_STATUS=$($resp.StatusCode)"

# Tab button + panel present
$lines += "TAB_BUTTON=$($html -match 'data-tab=.qr-generator.')"
$lines += "PANEL=$($html -match 'id=.panel-qr-generator.')"
$lines += "ARIA_CONTROLS=$($html -match 'aria-controls=.panel-qr-generator.')"

# QR element IDs the JS depends on
$ids = @('qr-text','qr-generate-button','qr-download-button','qr-code','qr-placeholder','qr-color','qr-bg-color')
$allIds = $true
foreach ($id in $ids) {
    $present = $html -match ("id=`"" + $id + "`"")
    if (-not $present) { $allIds = $false }
    $lines += "ID_${id}=$present"
}
$lines += "ALL_QR_IDS=$allIds"

# Library scripts present and loaded before app.js
$qrcodeIdx = $html.IndexOf('qrcode.min.js')
$swalIdx   = $html.IndexOf('sweetalert2@11')
$appIdx    = $html.IndexOf('js/app.js')
$lines += "LIB_ORDER qrcode=$qrcodeIdx swal=$swalIdx app=$appIdx"
$lines += "ORDER_OK=$((($qrcodeIdx -ge 0) -and ($swalIdx -ge 0) -and ($qrcodeIdx -lt $appIdx) -and ($swalIdx -lt $appIdx)))"

# Existing tabs/panels still present (regression)
$lines += "TAB_WORD=$($html -match 'data-tab=.word-to-pdf.')"
$lines += "TAB_PTW=$($html -match 'data-tab=.pdf-to-word.')"
$lines += "TAB_ITP=$($html -match 'data-tab=.image-to-pdf.')"
$lines += "PANEL_WORD=$($html -match 'id=.panel-word-to-pdf.')"
$lines += "PANEL_PTW=$($html -match 'id=.panel-pdf-to-word.')"
$lines += "PANEL_ITP=$($html -match 'id=.panel-image-to-pdf.')"

# Count tabs and panels (should be 4 each)
$tabCount = ([regex]::Matches($html, 'class="tool-tab')).Count
$panelCount = ([regex]::Matches($html, 'class="tool-panel')).Count
$lines += "TAB_COUNT=$tabCount PANEL_COUNT=$panelCount"

$lines | Out-File $out -Encoding utf8
Write-Output "WROTE_$($lines.Count)_LINES"
