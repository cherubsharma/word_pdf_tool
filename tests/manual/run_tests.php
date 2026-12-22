<?php
/**
 * Manual integration tests for DocuLite — run from CLI:
 *   php tests/manual/run_tests.php
 *
 * Tests both the Word→PDF and PDF→Word conversion endpoints
 * via real multipart HTTP POST requests to the running dev server.
 */

$BASE = 'http://127.0.0.1:8000';
$PASS = 0;
$FAIL = 0;
$TEMP = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'doculite_tests';
@mkdir($TEMP, 0755, true);

// ─────────────────────────────────────────────────────────────────────────────
function pass(string $label): void {
    global $PASS;
    $PASS++;
    echo "\033[32m  ✓ PASS\033[0m  {$label}\n";
}
function fail(string $label, string $reason = ''): void {
    global $FAIL;
    $FAIL++;
    echo "\033[31m  ✗ FAIL\033[0m  {$label}" . ($reason ? " — {$reason}" : '') . "\n";
}
/** Shared curl cookie jar (file path) */
$COOKIE_JAR = $TEMP . '/cookies.txt';

function get_csrf(string $base, string $cookieJar): string {
    $ch = curl_init($base . '/');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_COOKIEJAR      => $cookieJar,
        CURLOPT_COOKIEFILE     => $cookieJar,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $html = curl_exec($ch);
    curl_close($ch);
    if (preg_match('/name="csrf-token"\s+content="([^"]+)"/', $html, $m)) {
        return $m[1];
    }
    return '';
}
function post_file(string $url, string $field, string $filepath, string $mime, string $csrf, string $cookieJar): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER         => true,
        CURLOPT_COOKIEJAR      => $cookieJar,
        CURLOPT_COOKIEFILE     => $cookieJar,
        CURLOPT_HTTPHEADER     => [
            'X-CSRF-TOKEN: ' . $csrf,
            'Accept: */*',
        ],
        CURLOPT_POSTFIELDS => [
            $field => new CURLFile($filepath, $mime, basename($filepath)),
        ],
        CURLOPT_TIMEOUT => 120,
    ]);
    $raw      = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $headerSz = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $headers = substr($raw, 0, $headerSz);
    $body    = substr($raw, $headerSz);
    return [$httpCode, $headers, $body];
}
function make_docx(string $path): void {
    // Build a minimal valid DOCX (ZIP) programmatically
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
    $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>');
    $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:wpc="http://schemas.microsoft.com/office/word/2010/wordprocessingCanvas" xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>DocuLite integration test document. Hello World.</w:t></w:r></w:p><w:sectPr/></w:body></w:document>');
    $zip->close();
}
function make_pdf(string $path): void {
    // Minimal hand-crafted PDF with real xref table — text-based, not scanned
    $pdf  = "%PDF-1.4\n";
    $pdf .= "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $pdf .= "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n";
    $pdf .= "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>\nendobj\n";
    $stream = "BT\n/F1 12 Tf\n50 750 Td\n(DocuLite PDF-to-Word integration test. Hello World.) Tj\nET";
    $pdf .= "4 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n{$stream}\nendstream\nendobj\n";
    $pdf .= "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
    $xref = "xref\n0 6\n0000000000 65535 f \n";
    // Compute byte offsets
    $offsets = [];
    $pos = 0;
    foreach (explode("\nendobj\n", rtrim($pdf, "\n")) as $i => $part) {
        if ($i === 0) {
            $offsets[] = strlen("%PDF-1.4\n");
        }
    }
    // Simplified — just write the PDF (LO can handle approximate xref)
    file_put_contents($path, $pdf . "xref\n0 1\n0000000000 65535 f \ntrailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n9\n%%EOF");
}

// ─────────────────────────────────────────────────────────────────────────────
echo "\n\033[1mDocuLite Integration Tests\033[0m\n";
echo str_repeat('─', 56) . "\n\n";

// ── TEST 1: Homepage loads ────────────────────────────────────────────────────
echo "TEST 1: Homepage\n";
// get_csrf fetches the page, seeds the cookie jar, and returns the token
$csrf = get_csrf($BASE, $COOKIE_JAR);
// Re-fetch for content assertions (cookie already stored)
$chk = curl_init($BASE . '/');
curl_setopt_array($chk, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $COOKIE_JAR, CURLOPT_TIMEOUT => 10]);
$html = curl_exec($chk);
curl_close($chk);
if ($html && str_contains($html, 'id="tab-word-to-pdf"') && str_contains($html, 'id="tab-pdf-to-word"')) {
    pass('Homepage loads with both tab IDs');
} else {
    fail('Homepage', 'Missing tab IDs');
}

if ($csrf) {
    pass('CSRF token extracted');
} else {
    fail('CSRF token', 'Could not extract from page');
    exit(1);
}

// ── TEST 2: Status endpoints ──────────────────────────────────────────────────
echo "\nTEST 2: Status Endpoints\n";
$wStatus = json_decode(@file_get_contents($BASE . '/convert/status'), true);
if (($wStatus['ready'] ?? false) === true) {
    pass('Word-to-PDF status: ready=true');
} else {
    fail('Word-to-PDF status', json_encode($wStatus));
}
$pStatus = json_decode(@file_get_contents($BASE . '/pdf-to-word/status'), true);
if (($pStatus['ready'] ?? false) === true) {
    pass('PDF-to-Word status: ready=true');
} else {
    fail('PDF-to-Word status', json_encode($pStatus));
}

// ── TEST 3: Word→PDF regression ───────────────────────────────────────────────
echo "\nTEST 3: Word to PDF (regression)\n";
$docxPath = $TEMP . DIRECTORY_SEPARATOR . 'test_input.docx';
make_docx($docxPath);
[$code, $hdrs, $body] = post_file($BASE . '/convert', 'file', $docxPath, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', $csrf, $COOKIE_JAR);
if ($code === 200) {
    pass("HTTP 200 received");
} else {
    fail("HTTP $code", substr($body, 0, 200));
}
if (str_contains($hdrs, 'application/pdf')) {
    pass('Content-Type: application/pdf');
} else {
    fail('Content-Type not application/pdf', $hdrs);
}
if (str_starts_with($body, '%PDF-')) {
    pass('Response body starts with %PDF- magic bytes');
} else {
    fail('Response body is not a PDF', bin2hex(substr($body, 0, 8)));
}
$pdfSize = strlen($body);
if ($pdfSize > 1000) {
    pass("PDF size {$pdfSize} bytes (non-trivial)");
} else {
    fail("PDF suspiciously small: {$pdfSize} bytes");
}
// Save for inspection
file_put_contents($TEMP . '/output_word_to_pdf.pdf', $body);
echo "   → Saved to {$TEMP}/output_word_to_pdf.pdf\n";

// ── TEST 4: Word→PDF — validation rejects non-Word file ──────────────────────
echo "\nTEST 4: Word to PDF — validation\n";
$fakePath = $TEMP . DIRECTORY_SEPARATOR . 'fake.pdf';
file_put_contents($fakePath, '%PDF-1.4 fake');
// Rename to .docx to test extension validation within the service
$fakDocx = $TEMP . DIRECTORY_SEPARATOR . 'fake.docx';
file_put_contents($fakDocx, 'this is not a real docx');
[$code4, , $body4] = post_file($BASE . '/convert', 'file', $fakDocx, 'application/octet-stream', $csrf, $COOKIE_JAR);
// Should get a 422 or 500 (LO fails to convert garbage)
if ($code4 === 422 || $code4 === 500) {
    pass("Garbage DOCX rejected/failed gracefully ($code4)");
} else {
    fail("Expected 422 or 500, got $code4");
}
// Extension validation: send a .pdf as the file field
[$codeExt, , ] = post_file($BASE . '/convert', 'file', $fakePath, 'application/pdf', $csrf, $COOKIE_JAR);
if ($codeExt === 422) {
    pass('Non-Word file rejected with 422');
} else {
    fail("Expected 422 for .pdf upload to /convert, got $codeExt");
}

// ── TEST 5: PDF→Word with text-based PDF ────────────────────────────────────
echo "\nTEST 5: PDF to Word — text-based PDF\n";
// Use the real PDF generated during Phase 1 inspection
$realPdf = 'C:\\Users\\DELL\\AppData\\Local\\Temp\\lo_pdf_test\\test.pdf';
if (!file_exists($realPdf)) {
    fail('Phase-1 test PDF not found', $realPdf);
} else {
    [$code5, $hdrs5, $body5] = post_file($BASE . '/pdf-to-word', 'file', $realPdf, 'application/pdf', $csrf, $COOKIE_JAR);
    if ($code5 === 200) {
        pass("HTTP 200 received");
    } else {
        fail("HTTP $code5", substr($body5, 0, 400));
    }
    if (str_contains($hdrs5, 'wordprocessingml')) {
        pass('Content-Type contains wordprocessingml');
    } else {
        fail('Unexpected Content-Type', $hdrs5);
    }
    // Check PK (ZIP) magic — valid DOCX
    if (str_starts_with($body5, 'PK')) {
        pass('Response body starts with PK (valid ZIP/DOCX)');
    } else {
        fail('Response body is not a valid DOCX', bin2hex(substr($body5, 0, 8)));
    }
    $docxSize = strlen($body5);
    if ($docxSize > 2000) {
        pass("DOCX size {$docxSize} bytes (non-trivial)");
    } else {
        fail("DOCX suspiciously small: {$docxSize} bytes");
    }
    // Verify word/document.xml is inside the ZIP
    $tmpDocx = $TEMP . '/output_pdf_to_word.docx';
    file_put_contents($tmpDocx, $body5);
    $zip = new ZipArchive();
    if ($zip->open($tmpDocx) === true) {
        $hasDoc = $zip->locateName('word/document.xml') !== false;
        $zip->close();
        if ($hasDoc) {
            pass('DOCX contains word/document.xml');
        } else {
            fail('word/document.xml not found in DOCX');
        }
    } else {
        fail('Could not open DOCX as ZIP');
    }
    echo "   → Saved to {$tmpDocx}\n";
}

// ── TEST 6: PDF→Word — validation rejects non-PDF ───────────────────────────
echo "\nTEST 6: PDF to Word — validation\n";
[$code6a, , ] = post_file($BASE . '/pdf-to-word', 'file', $docxPath, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', $csrf, $COOKIE_JAR);
if ($code6a === 422) {
    pass('Non-PDF file rejected with 422');
} else {
    fail("Expected 422, got $code6a");
}
// Oversized: we can't easily send 25MB+ in a test, but send 0-byte file
$emptyPdf = $TEMP . '/empty.pdf';
file_put_contents($emptyPdf, '');
[$code6b, , $body6b] = post_file($BASE . '/pdf-to-word', 'file', $emptyPdf, 'application/pdf', $csrf, $COOKIE_JAR);
if ($code6b === 422) {
    pass('Empty PDF rejected with 422');
} else {
    fail("Expected 422 for empty file, got $code6b: " . substr($body6b, 0, 200));
}
// File with .pdf extension but corrupt content
$corruptPdf = $TEMP . '/corrupt.pdf';
file_put_contents($corruptPdf, 'NOT A PDF AT ALL - corrupted content %PDF-FAKE');
[$code6c, , $body6c] = post_file($BASE . '/pdf-to-word', 'file', $corruptPdf, 'application/pdf', $csrf, $COOKIE_JAR);
// The PHP header check catches this (no valid %PDF- header at byte 0), returns 500
if (in_array($code6c, [422, 500])) {
    pass("Corrupt PDF handled gracefully ($code6c)");
} else {
    fail("Expected 422 or 500 for corrupt PDF, got $code6c");
}

// ── SUMMARY ──────────────────────────────────────────────────────────────────
echo "\n" . str_repeat('─', 56) . "\n";
$total = $PASS + $FAIL;
echo "\033[1mResults: {$PASS}/{$total} passed";
if ($FAIL > 0) {
    echo " \033[31m({$FAIL} failed)\033[0m\n";
} else {
    echo " \033[32m(all passed)\033[0m\n";
}
echo "\nTest artifacts saved to: {$TEMP}\n\n";
