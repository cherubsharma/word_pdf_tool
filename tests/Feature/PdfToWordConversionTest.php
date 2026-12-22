<?php

namespace Tests\Feature;

use App\Services\DocumentConverterService;
use App\Services\PdfToWordConverterService;
use Exception;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\BuildsPdfFixtures;
use Tests\Concerns\RunsRealConverters;
use Tests\TestCase;

/**
 * Baseline behaviour of PdfToWordConverterService with the real engines:
 * the pdfplumber extraction (primary), the LibreOffice fallback, and the
 * regression test for the old text-corruption bug ('support' + 'If' -> 'sIfu').
 */
#[Group('conversion')]
class PdfToWordConversionTest extends TestCase
{
    use BuildsPdfFixtures;
    use RunsRealConverters;

    private function pdfFixture(string $name): string
    {
        return $this->fixture('pdf/' . $name);
    }

    // ── Existing extraction behaviour (python + pdfplumber) ─────────────────

    public function test_extraction_returns_a_valid_docx_with_the_expected_name_and_parts(): void
    {
        $this->pythonOrSkip();
        $before = $this->tempConversionsSnapshot();

        $result = $this->app->make(PdfToWordConverterService::class)
            ->convertToDocx($this->realUpload($this->pdfFixture('08_pdf_paragraphs.pdf'), '08_pdf_paragraphs.pdf', 'application/pdf'));

        $this->assertSame('08_pdf_paragraphs.docx', $result['docx_name']);
        $this->assertSame('08_pdf_paragraphs.pdf', $result['original_name']);
        $this->assertStringStartsWith('PK', $result['content']);
        foreach (['word/document.xml', 'word/styles.xml', '[Content_Types].xml'] as $part) {
            $this->assertNotNull($this->docxXml($result['content'], $part), "{$part} missing from the DOCX");
        }
        $this->assertTempConversionsUnchanged($before);
    }

    public function test_extraction_keeps_every_word_of_the_pdf_in_reading_order(): void
    {
        $docx = $this->pdfToDocx($this->pdfFixture('08_pdf_paragraphs.pdf'));
        $probe = $this->probePdf((string) file_get_contents($this->pdfFixture('08_pdf_paragraphs.pdf')));

        $tokens = $this->docxTokens($this->docxXml($docx));

        $this->assertSame($this->probeWordTexts($probe), $tokens);
    }

    public function test_extraction_rebuilds_ruled_tables_as_real_word_tables(): void
    {
        $docx = $this->pdfToDocx($this->pdfFixture('09_pdf_complex_tables.pdf'));

        $xp = $this->wordXPath($this->docxXml($docx));

        $this->assertGreaterThanOrEqual(2, $xp->query('//w:body/w:tbl')->length);
    }

    // ── LibreOffice fallback ────────────────────────────────────────────────

    /** Service whose Python engine is reported as missing, so the LibreOffice path runs. */
    private function serviceWithoutPython(DocumentConverterService $lo): PdfToWordConverterService
    {
        $service = new class($lo) extends PdfToWordConverterService
        {
            protected function hasConversionLibrary(string $pythonBin): bool
            {
                return false;
            }

            public function python(): ?string
            {
                return $this->findPython();
            }
        };
        if ($service->python() !== null) {
            $this->markTestSkipped('PYTHON_BINARY forces the Python engine; the fallback cannot be selected here.');
        }

        return $service;
    }

    public function test_libreoffice_fallback_returns_a_valid_docx_with_the_text(): void
    {
        $lo = $this->loServiceOrSkip();
        $service = $this->serviceWithoutPython($lo);
        $before = $this->tempConversionsSnapshot();

        $result = $service->convertToDocx(
            $this->realUpload($this->pdfFixture('08_pdf_paragraphs.pdf'), '08_pdf_paragraphs.pdf', 'application/pdf')
        );

        $this->assertSame('08_pdf_paragraphs.docx', $result['docx_name']);
        $this->assertStringStartsWith('PK', $result['content']);
        $xml = $this->docxXml($result['content']);
        $this->assertNotNull($xml, 'word/document.xml missing from the fallback DOCX');
        $text = implode(' ', $this->docxTokens($xml));
        $this->assertStringContainsString('Annual Review', $text);
        $this->assertStringContainsString('Paragraph 1.', $text);
        $this->assertTempConversionsUnchanged($before);
    }

    public function test_without_any_engine_the_service_reports_it_and_cleans_up(): void
    {
        $lo = Mockery::mock(DocumentConverterService::class);
        $lo->shouldReceive('isAvailable')->andReturn(false);
        $service = $this->serviceWithoutPython($lo);
        $before = $this->tempConversionsSnapshot();

        try {
            $service->convertToDocx(
                $this->realUpload($this->pdfFixture('08_pdf_paragraphs.pdf'), '08_pdf_paragraphs.pdf', 'application/pdf')
            );
            $this->fail('An exception was expected.');
        } catch (Exception $e) {
            $this->assertStringContainsString('No conversion engine is available', $e->getMessage());
        }

        $this->assertTempConversionsUnchanged($before);
    }

    // ── Text-corruption regression ('support' + 'If' must never become 'sIfu') ─

    /**
     * A bordered cell holds two lines whose baselines are only 1.9pt apart:
     * 'If not, whether you have claimed' (written first) and 'support yourself?'.
     * Three mechanisms in scripts/pdf_to_docx.py keep them apart, and this test
     * fails if any of them regresses:
     *   - extract_words(use_text_flow=True): keeps the glyph stream order instead
     *     of sorting by x, which zippered the two lines character by character;
     *   - the inset cell bbox (CELL_CROP_INSET): a glyph belongs to one cell only;
     *   - group_words_by_baseline with its 1.0-1.5pt tolerance: the two lines are
     *     not merged back into one visual line.
     */
    public function test_two_close_lines_in_a_cell_are_never_interleaved(): void
    {
        $this->pythonOrSkip();
        $pdf = $this->makeTextPdf(300, 300, implode("\n", [
            '0.5 w',
            '20 220 180 50 re S',
            '200 220 80 50 re S',
            '20 170 180 50 re S',
            '200 170 80 50 re S',
            'BT /F1 9 Tf 25 250 Td (If not, whether you have claimed) Tj ET',
            'BT /F1 9 Tf 25 248.1 Td (support yourself?) Tj ET',
            'BT /F1 9 Tf 210 245 Td (Qty) Tj ET',
            'BT /F1 9 Tf 25 195 Td (Name) Tj ET',
            'BT /F1 9 Tf 210 195 Td (Done) Tj ET',
        ]));

        // (a) the fixture really reproduces the bug: plain extract_text() zippers it.
        $naive = $this->probePdf($pdf, true);
        $this->assertStringNotContainsString('If not, whether', $naive['pages'][0], 'fixture no longer reproduces the zipper');

        // (b) the converter keeps both lines intact inside a real table cell.
        $before = $this->tempConversionsSnapshot();
        $result = $this->app->make(PdfToWordConverterService::class)
            ->convertToDocx($this->uploadFromBytes($pdf, 'zipper.pdf', 'application/pdf'));
        $this->assertTempConversionsUnchanged($before);

        $xml = $this->docxXml($result['content']);
        $xp = $this->wordXPath($xml);
        $this->assertGreaterThanOrEqual(1, $xp->query('//w:tbl')->length, 'a w:tbl must be emitted');
        $cellTexts = [];
        foreach ($xp->query('//w:tc') as $tc) {
            $paras = [];
            foreach ($xp->query('.//w:p', $tc) as $p) {
                $text = '';
                foreach ($xp->query('.//w:t', $p) as $t) {
                    $text .= $t->textContent;
                }
                $paras[] = $text;
            }
            $cellTexts[] = preg_replace('/\s+/u', ' ', implode(' ', $paras));
        }
        $joined = implode(' | ', $cellTexts);
        $this->assertStringContainsString('If not, whether you have claimed', $joined);
        $this->assertStringContainsString('support yourself?', $joined);
        $this->assertStringNotContainsString('sIfu', implode('', $this->docxParagraphTexts($xml)));
    }
}
