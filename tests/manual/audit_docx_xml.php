<?php
/**
 * Deep audit of the generated DOCX document.xml.
 * Prints every paragraph with its spacing, alignment, indent, and text.
 * Run: php tests/manual/audit_docx_xml.php [path/to/file.docx]
 */
$docxPath = $argv[1] ?? 'C:\\Users\\DELL\\AppData\\Local\\Temp\\audit_current.docx';

$zip = new ZipArchive();
if ($zip->open($docxPath) !== true) { die("Cannot open: $docxPath\n"); }
$xml = $zip->getFromName('word/document.xml');
$zip->close();

$dom = new DOMDocument();
$dom->loadXML($xml, LIBXML_NOERROR|LIBXML_NOWARNING);
$xp = new DOMXPath($dom);
$xp->registerNamespace('w','http://schemas.openxmlformats.org/wordprocessingml/2006/main');

$body = $xp->query('//w:body')[0];
$children = $body->childNodes;

$pIdx = 0;
echo "=== DOCX Body Element Audit ===\n\n";

foreach ($children as $node) {
    $local = $node->localName ?? '';
    if ($local === 'p') {
        // Paragraph
        $texts = $xp->query('.//w:t', $node);
        $text  = '';
        foreach ($texts as $t) $text .= $t->nodeValue;
        $text = trim($text);

        // pPr attributes
        $styleNodes = $xp->query('.//w:pStyle/@w:val', $node);
        $style = $styleNodes->length ? $styleNodes[0]->nodeValue : 'Normal';

        $jcNodes = $xp->query('.//w:jc/@w:val', $node);
        $jc = $jcNodes->length ? $jcNodes[0]->nodeValue : 'left';

        $spacNodes = $xp->query('.//w:spacing', $node);
        $spAfter = $spBefore = $spLine = '';
        if ($spacNodes->length) {
            $s = $spacNodes[0];
            $spAfter  = $s->getAttribute('w:after')  ?: '';
            $spBefore = $s->getAttribute('w:before') ?: '';
            $spLine   = $s->getAttribute('w:line')   ?: '';
        }

        $indNodes = $xp->query('.//w:ind', $node);
        $indLeft = '';
        if ($indNodes->length) {
            $indLeft = $indNodes[0]->getAttribute('w:left') ?: '';
        }

        $brNodes = $xp->query('.//w:br[@w:type="page"]', $node);
        $isPageBreak = $brNodes->length > 0;

        // Run-level bold
        $boldNodes = $xp->query('.//w:b[not(@w:val="0")]', $node);
        $hasBold = $boldNodes->length > 0;

        if ($isPageBreak) {
            echo "  [PAGE BREAK]\n";
            continue;
        }

        if ($text === '') {
            $sp = $spAfter !== '' ? "after={$spAfter}" : '';
            echo "  P{$pIdx} [EMPTY] style={$style} {$sp}\n";
        } else {
            $attrs = implode(' ', array_filter([
                "style={$style}",
                "align={$jc}",
                $indLeft    ? "ind={$indLeft}"     : '',
                $spBefore   ? "before={$spBefore}" : '',
                $spAfter    ? "after={$spAfter}"   : '',
                $spLine     ? "line={$spLine}"      : '',
                $hasBold    ? 'BOLD'                : '',
            ]));
            $preview = mb_substr($text, 0, 80) . (mb_strlen($text) > 80 ? '…' : '');
            echo "  P{$pIdx} [{$attrs}]  ┃ {$preview}\n";
        }
        $pIdx++;

    } elseif ($local === 'tbl') {
        $rows = $xp->query('.//w:tr', $node);
        echo "\n  TABLE ({$rows->length} rows)\n";
        $ri = 0;
        foreach ($rows as $row) {
            $cells = $xp->query('.//w:tc', $row);
            $cellTexts = [];
            foreach ($cells as $cell) {
                $ct = '';
                foreach ($xp->query('.//w:t', $cell) as $t) $ct .= $t->nodeValue;
                // Get cell width
                $tcw = $xp->query('.//w:tcW/@w:w', $cell);
                $w   = $tcw->length ? $tcw[0]->nodeValue : '?';
                $cellTexts[] = "({$w}) " . mb_substr(trim($ct), 0, 25);
            }
            echo "    Row{$ri}: " . implode(' | ', $cellTexts) . "\n";
            $ri++;
            if ($ri >= 5) { echo "    ... ({$rows->length} total rows)\n"; break; }
        }
        echo "\n";
    } elseif ($local === 'sectPr') {
        $pgSz = $xp->query('.//w:pgSz', $node);
        $pgMar = $xp->query('.//w:pgMar', $node);
        $szStr = ''; $marStr = '';
        if ($pgSz->length) {
            $n = $pgSz[0];
            $szStr = "w={$n->getAttribute('w:w')} h={$n->getAttribute('w:h')} orient={$n->getAttribute('w:orient')}";
        }
        if ($pgMar->length) {
            $n = $pgMar[0];
            $marStr = "top={$n->getAttribute('w:top')} left={$n->getAttribute('w:left')} right={$n->getAttribute('w:right')}";
        }
        echo "\n  [SECTION] pgSz: {$szStr}  margins: {$marStr}\n";
    }
}

echo "\n=== Summary ===\n";
echo "Total paragraphs: {$pIdx}\n";
// Count spacing-after values
$allAfter = [];
foreach ($xp->query('//w:p//w:spacing/@w:after') as $a) $allAfter[] = $a->nodeValue;
$afterCounts = array_count_values($allAfter);
arsort($afterCounts);
echo "Spacing-after distribution: ";
$parts = [];
foreach (array_slice($afterCounts, 0, 8, true) as $v => $c) $parts[] = "{$v}({$c}x)";
echo implode(', ', $parts) . "\n";

// Count jc values
$allJc = [];
foreach ($xp->query('//w:p//w:jc/@w:val') as $j) $allJc[] = $j->nodeValue;
$jcCounts = array_count_values($allJc);
arsort($jcCounts);
echo "Alignment distribution: ";
$parts2 = [];
foreach ($jcCounts as $v => $c) $parts2[] = "{$v}({$c}x)";
echo implode(', ', $parts2) . "\n";

// Count indent values
$allInd = [];
foreach ($xp->query('//w:p//w:ind/@w:left') as $i) $allInd[] = $i->nodeValue;
$indCounts = array_count_values($allInd);
arsort($indCounts);
echo "Indent-left distribution: ";
$parts3 = [];
foreach (array_slice($indCounts, 0, 8, true) as $v => $c) $parts3[] = "{$v}({$c}x)";
echo implode(', ', $parts3) . "\n";
