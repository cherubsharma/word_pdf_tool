<?php
/**
 * Image-to-PDF integration tests + regression tests for Word-to-PDF and PDF-to-Word.
 * Run from CLI:  php tests/manual/run_image_tests.php
 * Requires:     php artisan serve --port=8000  running in another terminal.
 */

$BASE      = 'http://127.0.0.1:8000';
$PASS      = 0;
$FAIL      = 0;
$TEMP      = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'doculite_img_tests';
$COOKIE    = $TEMP . DIRECTORY_SEPARATOR . 'cookies.txt';
@mkdir($TEMP, 0755, true);

// ── Helpers ──────────────────────────────────────────────────────────────────

function pass(string $label): void {
    global $PASS;
    $PASS++;
    echo "\033[32m  ✓ PASS\033[0m  {$label}\n";
}

function fail(string $label, string $reason = ''): void {
    global $FAIL;
    $FAIL++;
    $r = $reason !== '' ? " — " . substr(strip_tags($reason), 0, 120) : '';
    echo "\033[31m  ✗ FAIL\033[0m  {$label}{$r}\n";
}

function get_csrf(string $base, string $cookieJar): string {
    $ch = curl_init($base . '/');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR      => $cookieJar,
        CURLOPT_COOKIEFILE     => $cookieJar,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $html = curl_exec($ch);
    curl_close($ch);
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $html ?? '', $m)) {
        return $m[1];
    }
    return '';
}

/** POST a multipart/form-data request with one or more files. */
function post_files(
    string $url,
    string $field,         // e.g. 'images[]' or 'file'
    array  $filePaths,     // absolute paths
    array  $mimes,
    string $csrf,
    string $cookieJar,
    array  $extra = []     // additional non-file fields
): array {
    $ch = curl_init($url);
    $postFields = [];
    foreach ($filePaths as $i => $path) {
        // For multi-file: images[]  For single-file: file
        $key = (count($filePaths) > 1 || str_ends_with($field, '[]')) ? $field : $field;
        $postFields["file_{$i}"] = new CURLFile($path, $mimes[$i] ?? 'application/octet-stream', basename($path));
    }
    // CURLFile array can't use duplicate keys; use CURLOPT_POSTFIELDS with array and 
    // build the multipart body manually for multiple images[]
    $boundary = uniqid('----FormBoundary');
    $body = '';
    foreach ($extra as $k => $v) {
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$k}\"\r\n\r\n{$v}\r\n";
    }
    foreach ($filePaths as $i => $path) {
        $mime    = $mimes[$i] ?? 'application/octet-stream';
        $fname   = basename($path);
        $content = file_get_contents($path);
        $body   .= "--{$boundary}\r\n";
        $body   .= "Content-Disposition: form-data; name=\"{$field}\"; filename=\"{$fname}\"\r\n";
        $body   .= "Content-Type: {$mime}\r\n\r\n";
        $body   .= $content . "\r\n";
    }
    $body .= "--{$boundary}--\r\n";

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_COOKIEJAR      => $cookieJar,
        CURLOPT_COOKIEFILE     => $cookieJar,
        CURLOPT_HTTPHEADER     => [
            'X-CSRF-TOKEN: ' . $csrf,
            'Accept: */*',
            'Content-Type: multipart/form-data; boundary=' . $boundary,
        ],
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_TIMEOUT    => 120,
    ]);
    $raw      = curl_exec($ch);
    $code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hdrSize  = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [$code, substr($raw, 0, $hdrSize), substr($raw, $hdrSize)];
}

/** Create a minimal valid JPEG (1×1 white pixel) at $path. */
function make_jpeg(string $path, int $w = 120, int $h = 160): void {
    $img = imagecreatetruecolor($w, $h);
    $white = imagecolorallocate($img, 255, 255, 255);
    $blue  = imagecolorallocate($img, 52, 120, 246);
    imagefill($img, 0, 0, $white);
    // Draw a coloured rectangle so the PDF visually contains something
    imagefilledrectangle($img, 10, 10, $w - 10, $h - 10, $blue);
    imagejpeg($img, $path, 85);
    imagedestroy($img);
}

/** Create a minimal valid PNG at $path (landscape by default). */
function make_png(string $path, int $w = 200, int $h = 100): void {
    $img   = imagecreatetruecolor($w, $h);
    $green = imagecolorallocate($img, 58, 170, 112);
    $white = imagecolorallocate($img, 255, 255, 255);
    imagefill($img, 0, 0, $green);
    imagefilledrectangle($img, 15, 15, $w - 15, $h - 15, $white);
    imagepng($img, $path);
    imagedestroy($img);
}

/** Create a minimal DOCX (ZIP with word/document.xml). */
function make_docx(string $path): void {
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml',
        '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        . '</Types>');
    $zip->addFromString('_rels/.rels',
        '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
        . '</Relationships>');
    $zip->addFromString('word/_rels/document.xml.rels',
        '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>');
    $zip->addFromString('word/document.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        . '<w:body><w:p><w:r><w:t>DocuLite regression test.</w:t></w:r></w:p><w:sectPr/></w:body>'
        . '</w:document>');
    $zip->close();
}

/** Verify a PDF binary string: starts with %PDF-, is larger than threshold. */
function assert_pdf(string $body, string $label, int $minBytes = 1000): bool {
    if (!str_starts_with($body, '%PDF-')) {
        fail($label, 'Does not start with %PDF- magic bytes — got: ' . bin2hex(substr($body, 0, 5)));
        return false;
    }
    $size = strlen($body);
    if ($size < $minBytes) {
        fail($label, "PDF too small: {$size} bytes");
        return false;
    }
    pass($label . " ({$size} bytes, starts with %PDF-)");
    return true;
}

// ── Setup ─────────────────────────────────────────────────────────────────────

echo "\n\033[1mDocuLite — Image-to-PDF & Regression Tests\033[0m\n";
echo str_repeat('─', 60) . "\n\n";

// Seed cookie jar by fetching homepage
$csrf = get_csrf($BASE, $COOKIE);
if (!$csrf) { echo "FATAL: Could not get CSRF token. Is the server running on port 8000?\n"; exit(1); }
echo "Server reachable. CSRF obtained.\n\n";

// ── TEST GROUP 1: Image-to-PDF feature ───────────────────────────────────────

echo "═══ IMAGE-TO-PDF TESTS ═══\n\n";

// Create test images
$jpgPortrait  = $TEMP . '/portrait.jpg';    make_jpeg($jpgPortrait,  120, 160);
$jpgLandscape = $TEMP . '/landscape.jpg';   make_jpeg($jpgLandscape, 240, 120);
$pngFile      = $TEMP . '/image.png';       make_png($pngFile,       200, 150);
$jpgSpaces    = $TEMP . '/my image (1).jpg'; make_jpeg($jpgSpaces,   100, 100);
// Multi-image set
$imgA = $TEMP . '/page_a.jpg'; make_jpeg($imgA, 150, 200);
$imgB = $TEMP . '/page_b.png'; make_png($imgB,  200, 150);
$imgC = $TEMP . '/page_c.jpg'; make_jpeg($imgC, 100, 100);

// ── Test 1.1: Single JPEG → PDF ───────────────────────────────────────────────
echo "Test 1.1: Single JPEG → PDF\n";
[$c, $hdrs, $body] = post_files(
    "$BASE/image-to-pdf", 'images[]',
    [$jpgPortrait], ['image/jpeg'],
    $csrf, $COOKIE, ['page_size' => 'a4']
);
if ($c === 200) { pass('HTTP 200'); } else { fail("HTTP $c", $body); }
if (str_contains($hdrs, 'application/pdf')) { pass('Content-Type: application/pdf'); } else { fail('Content-Type wrong', $hdrs); }
assert_pdf($body, 'PDF is valid');
file_put_contents($TEMP . '/out_single_jpg.pdf', $body);

// ── Test 1.2: Single PNG → PDF ────────────────────────────────────────────────
echo "\nTest 1.2: Single PNG → PDF\n";
[$c2, $hdrs2, $body2] = post_files(
    "$BASE/image-to-pdf", 'images[]',
    [$pngFile], ['image/png'],
    $csrf, $COOKIE, ['page_size' => 'a4']
);
if ($c2 === 200) { pass('HTTP 200'); } else { fail("HTTP $c2", $body2); }
assert_pdf($body2, 'PDF is valid');
file_put_contents($TEMP . '/out_single_png.pdf', $body2);

// ── Test 1.3: Multiple images (3) → single PDF ───────────────────────────────
echo "\nTest 1.3: Three images → one PDF\n";
[$c3, $hdrs3, $body3] = post_files(
    "$BASE/image-to-pdf", 'images[]',
    [$imgA, $imgB, $imgC], ['image/jpeg', 'image/png', 'image/jpeg'],
    $csrf, $COOKIE, ['page_size' => 'a4']
);
if ($c3 === 200) { pass('HTTP 200'); } else { fail("HTTP $c3", $body3); }
assert_pdf($body3, 'Multi-image PDF is valid');
// A 3-page PDF should be larger than a 1-page PDF
$singleSize = strlen($body);
$multiSize  = strlen($body3);
if ($multiSize > $singleSize) {
    pass("Multi-page PDF ($multiSize bytes) is larger than single-page ($singleSize bytes)");
} else {
    fail("Expected multi-page PDF to be larger", "single={$singleSize} multi={$multiSize}");
}
file_put_contents($TEMP . '/out_multi.pdf', $body3);

// ── Test 1.4: Portrait and landscape images ───────────────────────────────────
echo "\nTest 1.4: Portrait + landscape images → PDF\n";
[$c4, , $body4] = post_files(
    "$BASE/image-to-pdf", 'images[]',
    [$jpgPortrait, $jpgLandscape], ['image/jpeg', 'image/jpeg'],
    $csrf, $COOKIE, ['page_size' => 'a4']
);
if ($c4 === 200) { pass('HTTP 200'); } else { fail("HTTP $c4", $body4); }
assert_pdf($body4, 'Mixed orientation PDF is valid');
file_put_contents($TEMP . '/out_orientations.pdf', $body4);

// ── Test 1.5: Filename with spaces and special characters ─────────────────────
echo "\nTest 1.5: Filename with spaces and parentheses\n";
[$c5, , $body5] = post_files(
    "$BASE/image-to-pdf", 'images[]',
    [$jpgSpaces], ['image/jpeg'],
    $csrf, $COOKIE, ['page_size' => 'a4']
);
if ($c5 === 200) { pass("HTTP 200 (spaces/parens in filename handled)"); } else { fail("HTTP $c5", $body5); }
assert_pdf($body5, 'PDF from file with special-char name is valid');

// ── Test 1.6: page_size = fit ─────────────────────────────────────────────────
echo "\nTest 1.6: page_size=fit mode\n";
[$c6, , $body6] = post_files(
    "$BASE/image-to-pdf", 'images[]',
    [$pngFile], ['image/png'],
    $csrf, $COOKIE, ['page_size' => 'fit']
);
if ($c6 === 200) { pass('HTTP 200'); } else { fail("HTTP $c6", $body6); }
assert_pdf($body6, 'PDF in fit mode is valid');

// ── Test 1.7: Invalid file type (TXT file with .jpg extension) ────────────────
echo "\nTest 1.7: Invalid file — text disguised as .jpg\n";
$fakePath = $TEMP . '/fake.jpg';
file_put_contents($fakePath, 'this is not an image');
[$c7, , $body7] = post_files(
    "$BASE/image-to-pdf", 'images[]',
    [$fakePath], ['image/jpeg'],
    $csrf, $COOKIE, ['page_size' => 'a4']
);
// Controller's getimagesize() check should reject this (422 or 500)
if (in_array($c7, [422, 500])) {
    pass("Fake image rejected with $c7");
} else {
    fail("Expected 422 or 500, got $c7", $body7);
}

// ── Test 1.8: Empty file ──────────────────────────────────────────────────────
echo "\nTest 1.8: Empty file upload\n";
$emptyPath = $TEMP . '/empty.jpg';
file_put_contents($emptyPath, '');
[$c8, , $body8] = post_files(
    "$BASE/image-to-pdf", 'images[]',
    [$emptyPath], ['image/jpeg'],
    $csrf, $COOKIE, ['page_size' => 'a4']
);
if ($c8 === 422) {
    pass("Empty file rejected with 422");
} else {
    fail("Expected 422, got $c8", substr($body8, 0, 200));
}

// ── Test 1.9: Wrong MIME type (PDF sent as image) ─────────────────────────────
echo "\nTest 1.9: PDF file sent to image-to-pdf endpoint\n";
$pdfPath = $TEMP . '/document.pdf';
file_put_contents($pdfPath, '%PDF-1.4 fake pdf content');
$pdfAsJpg = $TEMP . '/document.jpg';    // wrong extension too
copy($pdfPath, $pdfAsJpg);
[$c9, , $body9] = post_files(
    "$BASE/image-to-pdf", 'images[]',
    [$pdfPath], ['application/pdf'],   // correct mime but wrong type for this endpoint
    $csrf, $COOKIE, ['page_size' => 'a4']
);
if (in_array($c9, [422, 500])) {
    pass("PDF rejected by image-to-pdf endpoint ($c9)");
} else {
    fail("Expected 422 or 500 for PDF upload, got $c9");
}

// ── Test 1.10: Verify temp files are cleaned up ───────────────────────────────
echo "\nTest 1.10: Temporary file cleanup\n";
// The work dir is storage/app/temp_conversions/<uuid>/
// After conversion it should be empty (or only contain dirs from other requests)
$tempConversions = __DIR__ . '/../../storage/app/temp_conversions';
$orphans = glob($tempConversions . '/*') ?: [];
if (count($orphans) === 0) {
    pass('temp_conversions directory is empty after conversion');
} else {
    // Might contain dirs from concurrent requests; check none are older than 5 min
    $stale = array_filter($orphans, fn($d) => (time() - filemtime($d)) > 300);
    if (count($stale) === 0) {
        pass('No stale temp directories (all recent or in-progress)');
    } else {
        fail('Stale temp directories found', implode(', ', array_map('basename', $stale)));
    }
}

// ── TEST GROUP 2: Regression — existing tools ─────────────────────────────────

echo "\n\n═══ REGRESSION TESTS ═══\n\n";

// ── Test 2.1: Word → PDF ─────────────────────────────────────────────────────
echo "Test 2.1: Word → PDF (regression)\n";
$docxPath = $TEMP . '/regression.docx';
make_docx($docxPath);
[$rc1, $rh1, $rb1] = post_files(
    "$BASE/convert", 'file',
    [$docxPath], ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    $csrf, $COOKIE
);
if ($rc1 === 200) { pass('HTTP 200'); } else { fail("HTTP $rc1", $rb1); }
if (str_contains($rh1, 'application/pdf')) { pass('Content-Type: application/pdf'); } else { fail('Wrong Content-Type', $rh1); }
assert_pdf($rb1, 'DOCX→PDF output is a valid PDF');
file_put_contents($TEMP . '/regression_word_to_pdf.pdf', $rb1);

// ── Test 2.2: PDF → Word ─────────────────────────────────────────────────────
echo "\nTest 2.2: PDF → Word (regression)\n";
$realPdf = sys_get_temp_dir() . '/lo_pdf_test/test.pdf';
if (!file_exists($realPdf)) {
    // Fall back: use the PDF we just made from the DOCX
    $realPdf = $TEMP . '/regression_word_to_pdf.pdf';
}
[$rc2, $rh2, $rb2] = post_files(
    "$BASE/pdf-to-word", 'file',
    [$realPdf], ['application/pdf'],
    $csrf, $COOKIE
);
if ($rc2 === 200) { pass('HTTP 200'); } else { fail("HTTP $rc2", $rb2); }
if (str_contains($rh2, 'wordprocessingml')) { pass('Content-Type: wordprocessingml'); } else { fail('Wrong Content-Type', $rh2); }
if (str_starts_with($rb2, 'PK')) {
    pass('PDF→Word output is a valid DOCX (PK magic bytes)');
    $tmpDocx = $TEMP . '/regression_pdf_to_word.docx';
    file_put_contents($tmpDocx, $rb2);
    $zip = new ZipArchive();
    if ($zip->open($tmpDocx) === true) {
        $hasDoc = $zip->locateName('word/document.xml') !== false;
        $zip->close();
        $hasDoc ? pass('DOCX contains word/document.xml') : fail('word/document.xml missing in DOCX');
    } else {
        fail('Could not open DOCX as ZIP');
    }
} else {
    fail('PDF→Word output is not a valid DOCX', bin2hex(substr($rb2, 0, 4)));
}

// ── Test 2.3: Homepage has all three tabs ─────────────────────────────────────
echo "\nTest 2.3: Homepage structure\n";
$ch = curl_init("$BASE/");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $COOKIE, CURLOPT_TIMEOUT => 10]);
$page = curl_exec($ch);
curl_close($ch);
str_contains($page, 'id="tab-word-to-pdf"') ? pass('Word-to-PDF tab present') : fail('Word-to-PDF tab missing');
str_contains($page, 'id="tab-pdf-to-word"') ? pass('PDF-to-Word tab present') : fail('PDF-to-Word tab missing');
str_contains($page, 'id="tab-image-to-pdf"') ? pass('Image-to-PDF tab present') : fail('Image-to-PDF tab missing');
str_contains($page, 'id="panel-image-to-pdf"') ? pass('Image-to-PDF panel present') : fail('Image-to-PDF panel missing');
str_contains($page, 'id="itp-thumbnail-grid"') ? pass('Thumbnail grid present') : fail('Thumbnail grid missing');

// ── Summary ───────────────────────────────────────────────────────────────────
$total = $PASS + $FAIL;
echo "\n" . str_repeat('─', 60) . "\n";
echo "\033[1mResults: {$PASS}/{$total} passed";
if ($FAIL > 0) {
    echo " \033[31m({$FAIL} failed)\033[0m\n";
} else {
    echo " \033[32m(all passed)\033[0m\n";
}
echo "\nArtifacts saved to: {$TEMP}\n\n";
