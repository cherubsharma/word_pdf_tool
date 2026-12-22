<?php
// Phase 2: convert Word fixtures through the real DocumentConverterService.
require 'c:/xampp/htdocs/word-pdf-tool/vendor/autoload.php';
$app = require 'c:/xampp/htdocs/word-pdf-tool/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$out = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/p2/pdf';
@mkdir($out, 0777, true);
$svc = $app->make(App\Services\DocumentConverterService::class);
$counter = new App\Services\PdfPageCounter();
$before = is_dir(storage_path('app/temp_conversions')) ? array_diff(scandir(storage_path('app/temp_conversions')), ['.', '..']) : [];
foreach (glob('c:/xampp/htdocs/word-pdf-tool/tests/Fixtures/conversion/word/*.docx') as $f) {
    $copy = sys_get_temp_dir() . '/' . basename($f);
    copy($f, $copy);
    $up = new Illuminate\Http\UploadedFile($copy, basename($f), null, null, true);
    $t = microtime(true);
    try {
        $r = $svc->convertToPdf($up);
        file_put_contents($out . '/' . $r['pdf_name'], $r['content']);
        printf("%s => %s bytes=%d pages(PdfPageCounter)=%s DecodeParms=%s %.1fs\n", basename($f), $r['pdf_name'], strlen($r['content']), var_export($counter->count($r['content']), true), strpos($r['content'], 'DecodeParms') !== false ? 'yes' : 'no', microtime(true) - $t);
    } catch (Throwable $e) {
        echo basename($f), ' FAILED: ', $e->getMessage(), "\n";
    }
}
$after = is_dir(storage_path('app/temp_conversions')) ? array_diff(scandir(storage_path('app/temp_conversions')), ['.', '..']) : [];
echo 'temp_conversions leftover new entries: ', count(array_diff($after, $before)), "\n";
