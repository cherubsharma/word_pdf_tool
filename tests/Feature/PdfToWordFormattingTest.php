<?php

namespace Tests\Feature;

use App\Services\PdfPageCounter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\RunsRealConverters;
use Tests\TestCase;

/**
 * PDF -> Word layout regression tests on tests/Fixtures/conversion/pdf/08-12.
 * They run the real PdfToWordConverterService (pdfplumber script) and inspect
 * the DOCX XML; round-trip checks convert the DOCX back with the real Word ->
 * PDF service (LibreOffice). Skipped when python + pdfplumber or soffice is missing.
 */
#[Group('conversion')]
class PdfToWordFormattingTest extends TestCase
{
    use RunsRealConverters;

    private const ALL = [
        '08_pdf_paragraphs.pdf',
        '09_pdf_complex_tables.pdf',
        '10_pdf_multicolumn.pdf',
        '11_pdf_header_footer.pdf',
        '12_pdf_mixed_fonts.pdf',
    ];

    private function pdfPath(string $name): string
    {
        return $this->fixture('pdf/' . $name);
    }

    private function docxFor(string $name): string
    {
        return $this->pdfToDocx($this->pdfPath($name));
    }

    private function documentXml(string $name): string
    {
        $xml = $this->docxXml($this->docxFor($name));
        $this->assertNotNull($xml);

        return $xml;
    }

    /** @return array<string, mixed> */
    private function sourceProbe(string $name): array
    {
        return $this->probePdf((string) file_get_contents($this->pdfPath($name)));
    }

    private function sourcePages(string $name): int
    {
        return (new PdfPageCounter)->count((string) file_get_contents($this->pdfPath($name)));
    }

    /** @return array<int, string> tokens of the DOCX the fixture PDF was made from */
    private function sourceDocxTokens(string $name): array
    {
        $src = $this->fixture('pdf_sources/' . pathinfo($name, PATHINFO_FILENAME) . '.docx');
        $xml = $this->docxXml((string) file_get_contents($src));
        $this->assertNotNull($xml);

        return $this->docxTokens($xml);
    }

    /** @return array<string, array{string}> */
    public static function fixtures(): array
    {
        return array_combine(
            array_map(fn ($f) => pathinfo($f, PATHINFO_FILENAME), self::ALL),
            array_map(fn ($f) => [$f], self::ALL)
        );
    }

    // ── Page breaks, blank pages, blank paragraphs ──────────────────────────

    #[DataProvider('fixtures')]
    public function test_pages_are_separated_without_break_paragraphs_or_blank_paragraph_runs(string $file): void
    {
        $xml = $this->documentXml($file);
        $xp = $this->wordXPath($xml);

        $this->assertStringNotContainsString('w:type="page"', $xml, 'no standalone page-break paragraphs');

        // Fixture 10 changes section on page 2 (column band), which breaks the page itself.
        if ($file !== '10_pdf_multicolumn.pdf') {
            $this->assertSame($this->sourcePages($file) - 1, $xp->query('//w:pageBreakBefore')->length);
        }

        $prevEmpty = false;
        foreach ($xp->query('/w:document/w:body/*') as $node) {
            $empty = $node->localName === 'p' && $xp->query('.//w:t', $node)->length === 0;
            $this->assertFalse($prevEmpty && $empty, 'two consecutive empty paragraphs in the body');
            $prevEmpty = $empty;
        }
    }

    /** @return array<string, array{string}> */
    public static function roundTrips(): array
    {
        return [
            '08 paragraphs'    => ['08_pdf_paragraphs.pdf'],
            '09 tables'        => ['09_pdf_complex_tables.pdf'],
            '10 two columns'   => ['10_pdf_multicolumn.pdf'],
            '11 header/footer' => ['11_pdf_header_footer.pdf'],
            '12 mixed fonts'   => ['12_pdf_mixed_fonts.pdf'],
        ];
    }

    #[DataProvider('roundTrips')]
    public function test_round_trip_keeps_the_page_count(string $file): void
    {
        $docx = $this->docxFor($file);
        $pdf = $this->docxBytesToPdf($docx, pathinfo($file, PATHINFO_FILENAME) . '.docx');

        $this->assertSame($this->sourcePages($file), (new PdfPageCounter)->count($pdf),
            'no extra, blank or trailing pages after DOCX -> PDF');
    }

    // ── Text completeness and order ──────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function flowFixtures(): array
    {
        return [
            '08 paragraphs'   => ['08_pdf_paragraphs.pdf'],
            '10 two columns'  => ['10_pdf_multicolumn.pdf'],
        ];
    }

    #[DataProvider('flowFixtures')]
    public function test_text_order_matches_the_source_document(string $file): void
    {
        $this->assertSame($this->sourceDocxTokens($file), $this->docxTokens($this->documentXml($file)));
    }

    /** @return array<string, array{string}> */
    public static function multisetFixtures(): array
    {
        return [
            '09 tables'      => ['09_pdf_complex_tables.pdf'],
            '12 mixed fonts' => ['12_pdf_mixed_fonts.pdf'],
        ];
    }

    #[DataProvider('multisetFixtures')]
    public function test_no_word_is_lost_duplicated_merged_or_split(string $file): void
    {
        $this->assertSameMultiset(
            $this->probeWordTexts($this->sourceProbe($file)),
            $this->docxTokens($this->documentXml($file))
        );
    }

    // ── Paragraphs, alignment, spacing ───────────────────────────────────────

    public function test_lines_are_grouped_into_real_paragraphs_with_alignment_and_measured_spacing(): void
    {
        $xml = $this->documentXml('08_pdf_paragraphs.pdf');
        $xp = $this->wordXPath($xml);

        $nonEmpty = array_values(array_filter($this->docxParagraphTexts($xml), fn ($t) => trim($t) !== ''));
        $this->assertGreaterThanOrEqual(9, count($nonEmpty));
        $this->assertLessThanOrEqual(11, count($nonEmpty), 'lines must be grouped into paragraphs (title + 8)');

        $this->assertGreaterThanOrEqual(8, $xp->query('//w:p[w:pPr/w:jc/@w:val="both"]')->length);
        $title = $xp->query('//w:p[.//w:t[contains(., "Annual Review")]]')->item(0);
        $this->assertNotNull($title);
        $this->assertSame('center', $xp->evaluate('string(w:pPr/w:jc/@w:val)', $title));

        // Line pitch written to the DOCX follows the measured source pitch.
        $page = $this->sourceProbe('08_pdf_paragraphs.pdf')['pages'][0];
        $lines = $this->probeLines($page);
        $diffs = [];
        for ($i = 1; $i < count($lines); $i++) {
            $diffs[] = $lines[$i]['bottom'] - $lines[$i - 1]['bottom'];
        }
        $min = min($diffs);
        $close = array_values(array_filter($diffs, fn ($d) => $d <= $min * 1.2));
        sort($close);
        $pitch = $close[intdiv(count($close), 2)];
        foreach ($xp->query('//w:p[w:pPr/w:jc/@w:val="both"]') as $p) {
            $line = (float) $xp->evaluate('string(w:pPr/w:spacing/@w:line)', $p) / 20;
            $this->assertEqualsWithDelta($pitch, $line, $pitch * 0.1, 'w:line must follow the source line pitch');
            $this->assertSame('exact', $xp->evaluate('string(w:pPr/w:spacing/@w:lineRule)', $p));
            $this->assertSame('0', $xp->evaluate('string(w:pPr/w:spacing/@w:after)', $p));
        }
    }

    public function test_run_formatting_and_alignment_are_detected(): void
    {
        $xml = $this->documentXml('12_pdf_mixed_fonts.pdf');

        $this->assertStringContainsString('<w:sz w:val="48"/>', $xml, '24pt title');
        $this->assertStringContainsString('<w:sz w:val="32"/>', $xml, '16pt heading');
        $this->assertStringContainsString('<w:b/>', $xml);
        $this->assertStringContainsString('<w:i/>', $xml);
        $this->assertStringContainsString('<w:u w:val="single"/>', $xml);
        foreach (['right', 'center', 'both'] as $jc) {
            $this->assertStringContainsString('<w:jc w:val="' . $jc . '"/>', $xml);
        }
    }

    // ── Multi-column layout ──────────────────────────────────────────────────

    public function test_two_column_text_becomes_a_word_column_section(): void
    {
        $this->assertStringContainsString('w:cols w:num="2"', $this->documentXml('10_pdf_multicolumn.pdf'));

        foreach (['08_pdf_paragraphs.pdf', '12_pdf_mixed_fonts.pdf'] as $single) {
            $this->assertDoesNotMatchRegularExpression('/w:cols w:num="([2-9])"/', $this->documentXml($single),
                "{$single} has no columns (no false positive)");
        }
    }

    // ── Headers and footers ──────────────────────────────────────────────────

    public function test_repeated_header_and_footer_go_to_real_parts_with_page_fields(): void
    {
        $docx = $this->docxFor('11_pdf_header_footer.pdf');
        $header = $this->docxXml($docx, 'word/header1.xml');
        $footer = $this->docxXml($docx, 'word/footer1.xml');
        $body = $this->docxXml($docx);

        $this->assertNotNull($header);
        $this->assertNotNull($footer);
        $this->assertSame(1, substr_count(implode(' ', $this->docxParagraphTexts($header)), 'ACME Corp - Internal Memo'));
        $this->assertStringNotContainsString('ACME Corp', implode(' ', $this->docxParagraphTexts($body)));
        $this->assertMatchesRegularExpression('/<w:fldSimple w:instr=" PAGE "/', $footer);
        $this->assertStringContainsString('w:headerReference', $body);
        $this->assertStringContainsString('w:footerReference', $body);

        // Every source word except the repeated header/footer lines is kept in the body.
        $expected = [];
        foreach ($this->sourceProbe('11_pdf_header_footer.pdf')['pages'] as $page) {
            foreach ($this->probeLines($page) as $line) {
                if ($line['text'] === 'ACME Corp - Internal Memo' || preg_match('/^Page \d+ of \d+$/', $line['text'])) {
                    continue;
                }
                array_push($expected, ...explode(' ', $line['text']));
            }
        }
        $this->assertSameMultiset($expected, $this->docxTokens($body));

        foreach (['08_pdf_paragraphs.pdf', '09_pdf_complex_tables.pdf', '10_pdf_multicolumn.pdf', '12_pdf_mixed_fonts.pdf'] as $other) {
            $this->assertNull($this->docxXml($this->docxFor($other), 'word/header1.xml'), "{$other} has no header part");
            $this->assertNull($this->docxXml($this->docxFor($other), 'word/footer1.xml'), "{$other} has no footer part");
        }
    }

    public function test_round_trip_renders_the_page_numbers_of_the_footer(): void
    {
        $pdf = $this->docxBytesToPdf($this->docxFor('11_pdf_header_footer.pdf'), '11_pdf_header_footer.docx');
        $probe = $this->probePdf($pdf);

        $this->assertCount(2, $probe['pages']);
        foreach ([1, 2] as $n) {
            $text = $this->probePageText($probe['pages'][$n - 1]);
            $this->assertStringContainsString("Page {$n} of 2", $text);
            $this->assertStringContainsString('ACME Corp - Internal Memo', $text);
        }
    }

    // ── Tables ───────────────────────────────────────────────────────────────

    public function test_tables_keep_spans_shading_borders_and_bold_cells(): void
    {
        $xp = $this->wordXPath($this->documentXml('09_pdf_complex_tables.pdf'));

        $this->assertGreaterThanOrEqual(2, $xp->query('//w:body/w:tbl')->length);
        $span = $xp->query('//w:tc[w:tcPr/w:gridSpan/@w:val="3"][.//w:t[contains(., "Q1-Q4")]]');
        $this->assertSame(1, $span->length, 'the "Q1-Q4 Sales" header spans 3 columns');

        $fills = [];
        foreach ($xp->query('//w:tcPr/w:shd/@w:fill') as $attr) {
            $fills[] = strtoupper($attr->value);
        }
        $this->assertNotEmpty(array_diff($fills, ['FFFFFF', 'AUTO']), 'shaded cells keep their fill');

        $this->assertGreaterThan(0, $xp->query('//w:tblBorders/w:top[@w:val="single"]')->length);

        $total = $xp->query('//w:tc[.//w:t[normalize-space(.)="634"]]')->item(0);
        $this->assertNotNull($total);
        $this->assertGreaterThan(0, $xp->query('.//w:rPr/w:b', $total)->length, 'the total cell stays bold');
    }
}
