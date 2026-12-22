<?php

namespace Tests\Concerns;

use App\Services\DocumentConverterService;
use App\Services\PdfToWordConverterService;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\UploadedFile;

/**
 * Helpers for tests that run the real converters (LibreOffice, Python +
 * pdfplumber). Tests skip cleanly when an engine is missing. Inputs are copied
 * to the OS temp dir first, because the services move() the upload away.
 */
trait RunsRealConverters
{
    /** @var array<string, string> converted bytes per input, shared by the tests of one class */
    protected static array $conversionCache = [];

    protected static string|false|null $probePython = false;

    protected function fixture(string $relative): string
    {
        return base_path('tests/Fixtures/conversion/' . $relative);
    }

    protected function loServiceOrSkip(): DocumentConverterService
    {
        $service = $this->app->make(DocumentConverterService::class);
        if (! $service->isAvailable()) {
            $this->markTestSkipped('LibreOffice (soffice) is not available.');
        }

        return $service;
    }

    protected function pythonOrSkip(): string
    {
        if (static::$probePython === false) {
            $probe = new class(new DocumentConverterService) extends PdfToWordConverterService
            {
                public function python(): ?string
                {
                    return $this->findPython();
                }
            };
            static::$probePython = $probe->python();
        }
        if (static::$probePython === null) {
            $this->markTestSkipped('Python with pdfplumber is not available.');
        }

        return static::$probePython;
    }

    protected function realUpload(string $sourcePath, string $clientName, string $mime): UploadedFile
    {
        $this->assertFileExists($sourcePath);
        $copy = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cf_' . bin2hex(random_bytes(6)) . '_' . $clientName;
        copy($sourcePath, $copy);

        return new UploadedFile($copy, $clientName, $mime, null, true);
    }

    protected function uploadFromBytes(string $bytes, string $clientName, string $mime): UploadedFile
    {
        $copy = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cf_' . bin2hex(random_bytes(6)) . '_' . $clientName;
        file_put_contents($copy, $bytes);

        return new UploadedFile($copy, $clientName, $mime, null, true);
    }

    /** @return array<int, string> */
    protected function tempConversionsSnapshot(): array
    {
        $dir = storage_path('app' . DIRECTORY_SEPARATOR . 'temp_conversions');
        if (! is_dir($dir)) {
            return [];
        }
        $items = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        sort($items);

        return $items;
    }

    /** @param array<int, string> $before */
    protected function assertTempConversionsUnchanged(array $before): void
    {
        $this->assertSame($before, $this->tempConversionsSnapshot(), 'temp_conversions must be left unchanged.');
    }

    /** Real LibreOffice Word -> PDF conversion of a fixture (cached per class). */
    protected function wordToPdf(string $docxPath): string
    {
        $key = 'w2p:' . $docxPath;
        if (! isset(static::$conversionCache[$key])) {
            $service = $this->loServiceOrSkip();
            $before = $this->tempConversionsSnapshot();
            $name = basename($docxPath);
            $result = $service->convertToPdf($this->realUpload(
                $docxPath, $name, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            ));
            $this->assertTempConversionsUnchanged($before);
            $this->assertSame(pathinfo($name, PATHINFO_FILENAME) . '.pdf', $result['pdf_name']);
            $this->assertStringStartsWith('%PDF-', $result['content']);
            static::$conversionCache[$key] = $result['content'];
        }

        return static::$conversionCache[$key];
    }

    /** Real PDF -> DOCX conversion through PdfToWordConverterService (Python engine, cached per class). */
    protected function pdfToDocx(string $pdfPath): string
    {
        $key = 'p2w:' . $pdfPath;
        if (! isset(static::$conversionCache[$key])) {
            $this->pythonOrSkip();
            $before = $this->tempConversionsSnapshot();
            $name = basename($pdfPath);
            $result = $this->app->make(PdfToWordConverterService::class)
                ->convertToDocx($this->realUpload($pdfPath, $name, 'application/pdf'));
            $this->assertTempConversionsUnchanged($before);
            $this->assertSame(pathinfo($name, PATHINFO_FILENAME) . '.docx', $result['docx_name']);
            $this->assertStringStartsWith('PK', $result['content']);
            static::$conversionCache[$key] = $result['content'];
        }

        return static::$conversionCache[$key];
    }

    /** Convert DOCX bytes back to PDF with the real Word -> PDF service. */
    protected function docxBytesToPdf(string $docxBytes, string $clientName): string
    {
        $service = $this->loServiceOrSkip();
        $before = $this->tempConversionsSnapshot();
        $result = $service->convertToPdf($this->uploadFromBytes(
            $docxBytes, $clientName, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
        ));
        $this->assertTempConversionsUnchanged($before);

        return $result['content'];
    }

    /**
     * Run tests/Support/pdf_probe.py on PDF bytes.
     *
     * @return array<string, mixed>
     */
    protected function probePdf(string $pdfBytes, bool $naive = false): array
    {
        $python = $this->pythonOrSkip();
        $base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cf_probe_' . bin2hex(random_bytes(6));
        file_put_contents($base . '.pdf', $pdfBytes);
        $cmd = [$python, base_path('tests/Support/pdf_probe.py')];
        if ($naive) {
            $cmd[] = '--naive';
        }
        $cmd[] = $base . '.pdf';
        try {
            $proc = proc_open($cmd, [
                0 => ['pipe', 'r'],
                1 => ['file', $base . '.json', 'w'],
                2 => ['file', $base . '.err', 'w'],
            ], $pipes);
            $this->assertIsResource($proc, 'Could not start pdf_probe.py');
            fclose($pipes[0]);
            $code = proc_close($proc);
            $json = (string) @file_get_contents($base . '.json');
            $err = (string) @file_get_contents($base . '.err');
            $this->assertSame(0, $code, 'pdf_probe.py failed: ' . $err);
            $data = json_decode($json, true);
            $this->assertIsArray($data, 'pdf_probe.py returned invalid JSON');

            return $data;
        } finally {
            foreach (['.pdf', '.json', '.err'] as $ext) {
                @unlink($base . $ext);
            }
        }
    }

    /** @return array<int, string> probe words of every page, in order */
    protected function probeWordTexts(array $probe): array
    {
        $out = [];
        foreach ($probe['pages'] as $page) {
            foreach ($page['words'] as $w) {
                $out[] = $w['text'];
            }
        }

        return $out;
    }

    /** Space-joined words of one probe page. */
    protected function probePageText(array $page): string
    {
        return implode(' ', array_map(fn ($w) => $w['text'], $page['words']));
    }

    /**
     * Visual lines of a probe page (words with a bottom within 2pt), top to bottom.
     *
     * @return array<int, array{text: string, top: float, bottom: float, x0: float, x1: float}>
     */
    protected function probeLines(array $page): array
    {
        $words = $page['words'];
        usort($words, fn ($a, $b) => [$a['bottom'], $a['x0']] <=> [$b['bottom'], $b['x0']]);
        $lines = [];
        foreach ($words as $w) {
            $last = count($lines) - 1;
            if ($last >= 0 && abs($lines[$last]['ref'] - $w['bottom']) <= 2.0) {
                $lines[$last]['words'][] = $w;
                continue;
            }
            $lines[] = ['ref' => $w['bottom'], 'words' => [$w]];
        }
        $out = [];
        foreach ($lines as $ln) {
            $ws = $ln['words'];
            usort($ws, fn ($a, $b) => $a['x0'] <=> $b['x0']);
            $out[] = [
                'text' => implode(' ', array_map(fn ($w) => $w['text'], $ws)),
                'top' => min(array_column($ws, 'top')),
                'bottom' => max(array_column($ws, 'bottom')),
                'x0' => min(array_column($ws, 'x0')),
                'x1' => max(array_column($ws, 'x1')),
            ];
        }

        return $out;
    }

    protected function docxXml(string $docxBytes, string $part = 'word/document.xml'): ?string
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('The zip extension is not available.');
        }
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cf_docx_' . bin2hex(random_bytes(6)) . '.docx';
        file_put_contents($tmp, $docxBytes);
        try {
            $zip = new \ZipArchive;
            $this->assertTrue($zip->open($tmp) === true, 'DOCX is not a readable zip');
            $xml = $zip->getFromName($part);
            $zip->close();

            return $xml === false ? null : $xml;
        } finally {
            @unlink($tmp);
        }
    }

    protected function wordXPath(string $xml): DOMXPath
    {
        $dom = new DOMDocument;
        $this->assertTrue($dom->loadXML($xml), 'WordprocessingML part is not well-formed XML');
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        return $xp;
    }

    /** @return array<int, string> text of every w:p (its w:t texts concatenated), in document order */
    protected function docxParagraphTexts(string $xml): array
    {
        $xp = $this->wordXPath($xml);
        $out = [];
        foreach ($xp->query('//w:p') as $p) {
            $text = '';
            foreach ($xp->query('.//w:t', $p) as $t) {
                $text .= $t->textContent;
            }
            $out[] = $text;
        }

        return $out;
    }

    /** @return array<int, string> whitespace-separated tokens of all paragraphs, in order */
    protected function docxTokens(string $xml): array
    {
        $tokens = [];
        foreach ($this->docxParagraphTexts($xml) as $text) {
            foreach (preg_split('/[\s\x{00A0}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $tok) {
                $tokens[] = $tok;
            }
        }

        return $tokens;
    }

    /** @param array<int, string> $expected @param array<int, string> $actual */
    protected function assertSameMultiset(array $expected, array $actual, string $message = ''): void
    {
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual, $message);
    }
}
