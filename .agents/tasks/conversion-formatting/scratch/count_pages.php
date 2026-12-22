<?php
require 'c:/xampp/htdocs/word-pdf-tool/vendor/autoload.php';
$c = new App\Services\PdfPageCounter();
$out = [];
foreach (array_slice($argv, 1) as $dir) {
    foreach (glob($dir . '/*.pdf') as $f) {
        $b = file_get_contents($f);
        $n = $c->count($b);
        $hasPred = preg_match('/DecodeParms/', $b) ? 'DecodeParms-present' : 'no-DecodeParms';
        $objstm = strpos($b, '/ObjStm') !== false ? 'ObjStm' : 'noObjStm';
        $xref = strpos($b, '/XRef') !== false ? 'XRefStream' : 'classicXref';
        $enc = strpos($b, '/Encrypt') !== false ? 'ENCRYPT' : '';
        $out[] = basename($f) . ' => ' . var_export($n, true) . " ($hasPred, $objstm, $xref $enc) " . substr($b, 0, 8);
    }
}
echo implode("\n", $out), "\n";
