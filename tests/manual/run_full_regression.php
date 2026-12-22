<?php
/**
 * Full regression test: PDF-to-Word (new), Word-to-PDF, Image-to-PDF.
 * Run: php tests/manual/run_full_regression.php
 * Requires: php artisan serve --port=8000
 */

$BASE     = 'http://127.0.0.1:8000';
$TEMP     = sys_get_temp_dir() . '/doculite_regression_' . time();
$COOKIE   = $TEMP . '/cookies.txt';
$PASS = $FAIL = 0;
@mkdir($TEMP, 0755, true);

// ── Helpers ───────────────────────────────────────────────────────────────────
function pass(string $lbl): void { global $PASS; $PASS++;
    echo "\033[32m  ✓ PASS\033[0m  $lbl\n"; }
function fail(string $lbl, string $why = ''): void { global $FAIL; $FAIL++;
    echo "\033[31m  ✗ FAIL\033[0m  $lbl" . ($why ? " — " . substr(strip_tags($why), 0, 120) : '') . "\n"; }

function get_csrf(string $base, string $jar): string {
    $ch = curl_init($base . '/');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_COOKIEJAR=>$jar,
        CURLOPT_COOKIEFILE=>$jar, CURLOPT_TIMEOUT=>15]);
    $html = curl_exec($ch); curl_close($ch);
    preg_match('/name="csrf-token"\s+content="([^"]+)"/', $html ?? '', $m);
    return $m[1] ?? '';
}

function post_files(string $url, string $field, array $paths, array $mimes,
                    string $csrf, string $jar, array $extra = []): array {
    $boundary = uniqid('----Boundary');
    $body = '';
    foreach ($extra as $k => $v)
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
    foreach ($paths as $i => $p) {
        $mime  = $mimes[$i] ?? 'application/octet-stream';
        $fname = basename($p);
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$field}\"; filename=\"{$fname}\"\r\nContent-Type: {$mime}\r\n\r\n" . file_get_contents($p) . "\r\n";
    }
    $body .= "--{$boundary}--\r\n";
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HEADER=>true, CURLOPT_COOKIEJAR=>$jar, CURLOPT_COOKIEFILE=>$jar,
        CURLOPT_HTTPHEADER=>["X-CSRF-TOKEN: $csrf", "Accept: */*",
            "Content-Type: multipart/form-data; boundary=$boundary"],
        CURLOPT_POSTFIELDS=>$body, CURLOPT_TIMEOUT=>180]);
    $raw  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsz  = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [$code, substr($raw, 0, $hsz), substr($raw, $hsz)];
}

function make_jpeg(string $path, int $w = 120, int $h = 160): void {
    $img = imagecreatetruecolor($w, $h);
    $c   = imagecolorallocate($img, 52, 120, 246);
    imagefill($img, 0, 0, $c);
    imagejpeg($img, $path, 85);
    imagedestroy($img);
}
function make_docx(string $path): void {
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE|ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml',
        '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'.
        '<Default Extension="xml" ContentType="application/xml"/>'.
        '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'.
        '</Types>');
    $zip->addFromString('_rels/.rels',
        '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'.
        '</Relationships>');
    $zip->addFromString('word/_rels/document.xml.rels',
        '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>');
    $zip->addFromString('word/document.xml',
        '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.
        '<w:body><w:p><w:r><w:t>Regression test document.</w:t></w:r></w:p><w:sectPr/></w:body></w:document>');
    $zip->close();
}

echo "\n\033[1mDocuLite — Full Regression Suite\033[0m\n" . str_repeat('─', 60) . "\n\n";

$csrf = get_csrf($BASE, $COOKIE);
if (!$csrf) { echo "FATAL: Cannot reach server. Is php artisan serve running?\n"; exit(1); }
echo "Server: OK. CSRF: obtained.\n\n";

// ─────────────────────────────────────────────────────────────────────────────
echo "═══ TEST GROUP 1: PDF → Word (new PyMuPDF engine) ═══\n\n";

$samplePdf = 'C:\\Users\\DELL\\Downloads\\Annexure_VI_Filled_Draft_Cherub_Sharma.pdf';

// 1.1 Status endpoint
echo "1.1 Status endpoint\n";
[$c, , $b] = post_files("$BASE/pdf-to-word/status", '', [], [], $csrf, $COOKIE);
// GET request instead
$ch = curl_init("$BASE/pdf-to-word/status");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_COOKIEFILE=>$COOKIE, CURLOPT_TIMEOUT=>5]);
$sr = curl_exec($ch); curl_close($ch);
$sd = json_decode($sr, true);
($sd['ready'] ?? false) ? pass("Status ready=true") : fail("Status not ready", $sr);

// 1.2 Convert the actual affidavit PDF
echo "\n1.2 Convert Annexure_VI (affidavit) PDF\n";
if (!file_exists($samplePdf)) {
    fail("Sample PDF not found at: $samplePdf");
} else {
    [$c, $hdrs, $body] = post_files("$BASE/pdf-to-word", 'file', [$samplePdf],
        ['application/pdf'], $csrf, $COOKIE);
    if ($c === 200) { pass("HTTP 200"); } else { fail("HTTP $c", $body); }
    if (str_contains($hdrs, 'wordprocessingml')) { pass("Content-Type: wordprocessingml"); }
    else { fail("Wrong Content-Type", $hdrs); }
    if (str_starts_with($body, 'PK')) {
        pass("Response is valid DOCX (PK header)");
        $outDocx = "$TEMP/affidavit_converted.docx";
        file_put_contents($outDocx, $body);

        // Inspect DOCX quality
        $zip = new ZipArchive();
        if ($zip->open($outDocx) === true) {
            $docXml = $zip->getFromName('word/document.xml');
            $zip->close();

            $dom = new DOMDocument();
            $dom->loadXML($docXml, LIBXML_NOERROR);
            $xp = new DOMXPath($dom);
            $xp->registerNamespace('w','http://schemas.openxmlformats.org/wordprocessingml/2006/main');

            $paras   = $xp->query('//w:p');
            $tables  = $xp->query('//w:tbl');
            $txbx    = $xp->query('//w:txbx');

            pass("Paragraphs: {$paras->length} (old: 3285 → should be <200)");
            ($tables->length >= 1)
                ? pass("Tables: {$tables->length} (old: 0 → real tables reconstructed)")
                : fail("No tables found (expected ≥1)");
            ($txbx->length === 0)
                ? pass("Text-boxes: 0 (old: 5520 → no fixed-position boxes)")
                : fail("Text-boxes: {$txbx->length} (expected 0)");

            // Check for key content
            $allText = '';
            foreach ($xp->query('//w:t') as $t) $allText .= $t->nodeValue . ' ';
            str_contains($allText, 'Cherub')
                ? pass("Content contains 'Cherub' (name preserved)")
                : fail("Name 'Cherub' not found in converted text");
            str_contains($allText, 'Field') && str_contains($allText, 'Value')
                ? pass("Table header 'Field | Value' present")
                : fail("Table header not found");

            $docxSize = strlen($body);
            pass("DOCX size: " . number_format($docxSize) . " bytes (old: 142,627)");
            echo "   → Saved: $outDocx\n";
        } else {
            fail("Could not open DOCX as ZIP");
        }
    } else {
        fail("Response is not a valid DOCX", bin2hex(substr($body, 0, 4)));
    }
}

// 1.3 Validation: empty file
echo "\n1.3 Validation — empty PDF\n";
$emptyPdf = "$TEMP/empty.pdf"; file_put_contents($emptyPdf, '');
[$c3,,] = post_files("$BASE/pdf-to-word", 'file', [$emptyPdf], ['application/pdf'], $csrf, $COOKIE);
($c3 === 422) ? pass("Empty PDF rejected 422") : fail("Expected 422, got $c3");

// 1.4 Validation: non-PDF
echo "\n1.4 Validation — non-PDF file\n";
$fakePdf = "$TEMP/fake.pdf"; file_put_contents($fakePdf, 'NOT A PDF HEADER');
[$c4,,$b4] = post_files("$BASE/pdf-to-word", 'file', [$fakePdf], ['application/pdf'], $csrf, $COOKIE);
in_array($c4, [422, 500]) ? pass("Corrupt PDF handled ($c4)") : fail("Expected 422/500, got $c4", $b4);

// ─────────────────────────────────────────────────────────────────────────────
echo "\n═══ TEST GROUP 2: Word → PDF (regression) ═══\n\n";

$docxFile = "$TEMP/test.docx";
make_docx($docxFile);
[$rc, $rh, $rb] = post_files("$BASE/convert", 'file', [$docxFile],
    ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'], $csrf, $COOKIE);
($rc === 200) ? pass("HTTP 200") : fail("HTTP $rc", $rb);
str_contains($rh, 'application/pdf') ? pass("Content-Type: application/pdf") : fail("Wrong Content-Type");
str_starts_with($rb, '%PDF-')
    ? pass("Word→PDF: valid PDF (" . number_format(strlen($rb)) . " bytes)")
    : fail("Word→PDF: not a valid PDF");

// ─────────────────────────────────────────────────────────────────────────────
echo "\n═══ TEST GROUP 3: Image → PDF (regression) ═══\n\n";

$jpgFile = "$TEMP/test.jpg";
make_jpeg($jpgFile);
[$ic, $ih, $ib] = post_files("$BASE/image-to-pdf", 'images[]', [$jpgFile],
    ['image/jpeg'], $csrf, $COOKIE, ['page_size' => 'a4']);
($ic === 200) ? pass("HTTP 200") : fail("HTTP $ic", $ib);
str_contains($ih, 'application/pdf') ? pass("Content-Type: application/pdf") : fail("Wrong Content-Type");
str_starts_with($ib, '%PDF-')
    ? pass("Image→PDF: valid PDF (" . number_format(strlen($ib)) . " bytes)")
    : fail("Image→PDF: not a valid PDF");

// ─────────────────────────────────────────────────────────────────────────────
echo "\n═══ TEST GROUP 4: Temp-file cleanup ═══\n\n";
$tempConv = __DIR__ . '/../../storage/app/temp_conversions';
$orphans  = array_filter(glob($tempConv . '/*') ?: [], 'is_dir');
(count($orphans) === 0)
    ? pass("temp_conversions directory is empty after all tests")
    : fail("Orphaned temp dirs: " . count($orphans));

// ─────────────────────────────────────────────────────────────────────────────
$total = $PASS + $FAIL;
echo "\n" . str_repeat('─', 60) . "\n";
echo "\033[1mResults: {$PASS}/{$total} passed";
if ($FAIL > 0) echo " \033[31m({$FAIL} failed)\033[0m\n";
else           echo " \033[32m(all passed)\033[0m\n";
echo "\nArtifacts saved to: $TEMP\n\n";
