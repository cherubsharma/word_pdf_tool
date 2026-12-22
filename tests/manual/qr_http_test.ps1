$ErrorActionPreference = "Stop"
$out = "storage\app\temp_conversions\qrtest.txt"
$lines = @()

$qr   = Invoke-WebRequest -Uri "http://127.0.0.1:8010/qr-generator" -UseBasicParsing
$homePage = Invoke-WebRequest -Uri "http://127.0.0.1:8010/" -UseBasicParsing
$js   = Invoke-WebRequest -Uri "http://127.0.0.1:8010/js/qr-generator.js" -UseBasicParsing

$lines += "QR_STATUS=$($qr.StatusCode)"
$lines += "HOME_STATUS=$($homePage.StatusCode)"
$lines += "JS_STATUS=$($js.StatusCode) JS_LEN=$($js.Content.Length)"

$ids = @('qrText','generateBtn','downloadBtn','qrcode','qrColor','bgColor')
$allIds = $true
foreach ($id in $ids) {
    $present = $qr.Content -match ("id=`"" + $id + "`"")
    if (-not $present) { $allIds = $false }
    $lines += "ID_${id}=$present"
}
$lines += "ALL_IDS_PRESENT=$allIds"

$qrIdx  = $qr.Content.IndexOf('qrcode.min.js')
$swIdx  = $qr.Content.IndexOf('sweetalert2@11')
$appIdx = $qr.Content.IndexOf('qr-generator.js')
$lines += "ORDER qrcode=$qrIdx sweetalert=$swIdx app=$appIdx"
$lines += "ORDER_OK=$((($qrIdx -lt $appIdx) -and ($swIdx -lt $appIdx)))"

# Confirm the homepage still contains converter UI (regression smoke)
$lines += "HOME_HAS_CONVERTER=$($homePage.Content -match 'convert')"

$lines | Out-File $out -Encoding utf8
Write-Output "WROTE_$($lines.Count)_LINES"
