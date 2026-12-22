<?php
/**
 * Inspect the structure of a DOCX file to understand formatting issues.
 * Run: php tests/manual/inspect_docx.php <path-to-docx>
 */

$docxPath = $argv[1] ?? 'C:\\Users\\DELL\\Downloads\\draftofincomeaffidavitinmaintenancecase.docx';

if (!file_exists($docxPath)) {
    echo "File not found: $docxPath\n";
    exit(1);
}

echo "=== DOCX Inspection: " . basename($docxPath) . " ===\n";
echo "File size: " . number_format(filesize($docxPath)) . " bytes\n\n";

// Open as ZIP
$zip = new ZipArchive();
if ($zip->open($docxPath) !== true) {
    echo "Cannot open as ZIP\n";
    exit(1);
}

// List all entries
echo "=== ZIP Entries ===\n";
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
    $stat = $zip->statIndex($i);
    echo "  $name (" . number_format($stat['size']) . " bytes)\n";
}

// Read document.xml
$docXml = $zip->getFromName('word/document.xml');
$zip->close();

if (!$docXml) {
    echo "\nCould not read word/document.xml\n";
    exit(1);
}

echo "\n=== Document XML size: " . number_format(strlen($docXml)) . " bytes ===\n";

// Parse XML
$dom = new DOMDocument();
$dom->loadXML($docXml, LIBXML_NOERROR | LIBXML_NOWARNING);
$xpath = new DOMXPath($dom);
$xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

// Count structural elements
$paragraphs = $xpath->query('//w:p');
$tables     = $xpath->query('//w:tbl');
$rows       = $xpath->query('//w:tr');
$cells      = $xpath->query('//w:tc');
$textRuns   = $xpath->query('//w:r');
$images     = $xpath->query('//w:drawing | //v:imagedata');
$pageBreaks = $xpath->query('//w:lastRenderedPageBreak | //w:br[@w:type="page"]');

echo "\n=== Structural Element Count ===\n";
echo "  Paragraphs:  " . $paragraphs->length . "\n";
echo "  Tables:      " . $tables->length . "\n";
echo "  Table rows:  " . $rows->length . "\n";
echo "  Table cells: " . $cells->length . "\n";
echo "  Text runs:   " . $textRuns->length . "\n";
echo "  Page breaks: " . $pageBreaks->length . "\n";

// Sample first 30 paragraphs text content
echo "\n=== First 30 Paragraph Texts ===\n";
$count = 0;
foreach ($paragraphs as $para) {
    if ($count >= 30) break;
    $textNodes = $xpath->query('.//w:t', $para);
    $text = '';
    foreach ($textNodes as $t) {
        $text .= $t->nodeValue;
    }
    $text = trim($text);
    if ($text !== '') {
        // Check for alignment
        $jc = $xpath->query('.//w:jc/@w:val', $para);
        $align = $jc->length > 0 ? $jc->item(0)->nodeValue : 'left';
        // Check indent
        $ind = $xpath->query('.//w:ind', $para);
        $indStr = '';
        if ($ind->length > 0) {
            $left = $ind->item(0)->getAttribute('w:left');
            if ($left) $indStr = " [indent:{$left}]";
        }
        // Check spacing
        $spacing = $xpath->query('.//w:spacing', $para);
        $spacStr = '';
        if ($spacing->length > 0) {
            $before = $spacing->item(0)->getAttribute('w:before');
            $after  = $spacing->item(0)->getAttribute('w:after');
            $line   = $spacing->item(0)->getAttribute('w:line');
            if ($before || $after || $line) $spacStr = " [sp:b{$before}/a{$after}/l{$line}]";
        }
        $preview = mb_substr($text, 0, 80);
        if (mb_strlen($text) > 80) $preview .= '…';
        echo "  [{$align}{$indStr}{$spacStr}] $preview\n";
        $count++;
    }
}

// Check tables structure
if ($tables->length > 0) {
    echo "\n=== Table Analysis (first 3 tables) ===\n";
    $tblCount = 0;
    foreach ($tables as $tbl) {
        if ($tblCount >= 3) break;
        $tblCount++;
        $tblRows = $xpath->query('.//w:tr', $tbl);
        echo "  Table $tblCount: " . $tblRows->length . " rows\n";
        $rowIdx = 0;
        foreach ($tblRows as $row) {
            if ($rowIdx >= 5) { echo "    ...\n"; break; }
            $cells = $xpath->query('.//w:tc', $row);
            $cellTexts = [];
            foreach ($cells as $cell) {
                $textNodes = $xpath->query('.//w:t', $cell);
                $ct = '';
                foreach ($textNodes as $t) $ct .= $t->nodeValue;
                $cellTexts[] = mb_substr(trim($ct), 0, 25);
            }
            echo "    Row " . ($rowIdx+1) . " (" . $cells->length . " cells): " . implode(' | ', $cellTexts) . "\n";
            $rowIdx++;
        }
    }
}

// Check for textboxes / absolute-positioned frames (common LO PDF import issue)
$frames = $xpath->query('//w:txbx | //mc:AlternateContent | //w:pict');
echo "\n=== Absolute-positioned frames/textboxes: " . $frames->length . " ===\n";
if ($frames->length > 0) {
    echo "  NOTE: Textboxes/frames indicate layout was imported as fixed-position\n";
    echo "  elements instead of flowing text. This causes misalignment.\n";
}

// Check paragraph styles  
$styles = [];
$styleNodes = $xpath->query('//w:pStyle/@w:val');
foreach ($styleNodes as $s) {
    $val = $s->nodeValue;
    $styles[$val] = ($styles[$val] ?? 0) + 1;
}
arsort($styles);
echo "\n=== Paragraph Styles Used ===\n";
foreach (array_slice($styles, 0, 10, true) as $name => $cnt) {
    echo "  $name: $cnt\n";
}

echo "\n=== Inspection Complete ===\n";
