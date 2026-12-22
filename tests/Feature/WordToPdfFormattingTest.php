<?php

namespace Tests\Feature;

use App\Services\PdfPageCounter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Concerns\RunsRealConverters;
use Tests\TestCase;

/**
 * Word -> PDF regression tests. They run the real DocumentConverterService
 * (LibreOffice) on the fixtures in tests/Fixtures/conversion/word and lock the
 * layout the converter produces today: page counts, no blank or trailing
 * pages, intentional page breaks, spacing, margins, tables, headers/footers.
 *
 * Skipped when soffice is missing (page counts) or when python + pdfplumber is
 * missing (everything that inspects the rendered PDF).
 */
#[Group('conversion')]
class WordToPdfFormattingTest extends TestCase
{
    use RunsRealConverters;

    private const WORD_DIR = 'word/';

    private function docx(string $name): string
    {
        return $this->fixture(self::WORD_DIR . $name);
    }

    /** @return array<string, mixed> */
    private function probeFixture(string $name): array
    {
        return $this->probePdf($this->wordToPdf($this->docx($name)));
    }

    /** @return array<int, string> body tokens of the source DOCX */
    private function sourceTokens(string $name): array
    {
        $xml = $this->docxXml((string) file_get_contents($this->docx($name)));
        $this->assertNotNull($xml);

        return $this->docxTokens($xml);
    }

    /**
     * All visual lines of the document with their page index.
     *
     * @return array<int, array<string, mixed>>
     */
    private function flatLines(array $probe): array
    {
        $out = [];
        foreach ($probe['pages'] as $pi => $page) {
            foreach ($this->probeLines($page) as $ln) {
                $ln['page'] = $pi;
                $out[] = $ln;
            }
        }

        return $out;
    }

    private function lineIndex(array $lines, string $prefix): int
    {
        foreach ($lines as $i => $ln) {
            if (str_starts_with($ln['text'], $prefix)) {
                return $i;
            }
        }
        $this->fail("No line starts with '{$prefix}'.");
    }

    /** Median baseline pitch of the lines [from, to) that sit on the same page as their predecessor. */
    private function medianPitch(array $lines, int $from, int $to): float
    {
        $pitches = [];
        for ($i = $from + 1; $i < $to; $i++) {
            if ($lines[$i]['page'] === $lines[$i - 1]['page']) {
                $pitches[] = $lines[$i]['bottom'] - $lines[$i - 1]['bottom'];
            }
        }
        $this->assertNotEmpty($pitches, 'Paragraph has fewer than two lines on one page.');
        sort($pitches);

        return $pitches[intdiv(count($pitches), 2)];
    }

    /** Vertical gap between the last line of the previous paragraph and the line at $index. */
    private function gapBefore(array $lines, int $index): float
    {
        $this->assertSame($lines[$index]['page'], $lines[$index - 1]['page'], 'Gap measured across a page break.');

        return $lines[$index]['top'] - $lines[$index - 1]['bottom'];
    }

    // ── Page counts (needs only LibreOffice) ─────────────────────────────────

    /** @return array<string, array{string, int}> */
    public static function pageCounts(): array
    {
        return [
            '01 simple paragraphs'       => ['01_simple_paragraphs.docx', 1],
            '02 spacing/indents'         => ['02_line_spacing_indents_alignment.docx', 2],
            '03 multiple tables'         => ['03_multiple_tables.docx', 1],
            '04 merged + nested tables'  => ['04_merged_cells_nested_table.docx', 1],
            '05 header/footer'           => ['05_header_footer_page_numbers.docx', 2],
            '06 page breaks'             => ['06_page_breaks_blank_page.docx', 5],
            '07 margins/page sizes'      => ['07_margins_page_sizes.docx', 3],
        ];
    }

    #[DataProvider('pageCounts')]
    public function test_page_count_matches_the_document(string $file, int $expected): void
    {
        $pdf = $this->wordToPdf($this->docx($file));

        // PdfPageCounter is what the guest limit uses, so real LibreOffice output
        // must stay countable (no fail-closed null) and equal to the real count.
        $this->assertSame($expected, (new PdfPageCounter)->count($pdf));
    }

    // ── Blank and trailing pages (needs python + pdfplumber) ────────────────

    #[DataProvider('pageCounts')]
    public function test_no_unexpected_blank_page_and_no_extra_trailing_page(string $file, int $expected): void
    {
        $probe = $this->probeFixture($file);

        $this->assertCount($expected, $probe['pages']);
        foreach ($probe['pages'] as $i => $page) {
            // Fixture 06 has one intentional blank page: page 3.
            if ($file === '06_page_breaks_blank_page.docx' && $i === 2) {
                $this->assertCount(0, $page['words'], 'The intentional blank page 3 must stay blank.');

                continue;
            }
            $this->assertNotEmpty($page['words'], 'Unexpected blank page ' . ($i + 1) . " in {$file}.");
        }
        $this->assertNotEmpty(end($probe['pages'])['words'], 'The last page must hold content (no extra trailing page).');
    }

    public function test_intentional_page_breaks_start_the_expected_pages(): void
    {
        $probe = $this->probeFixture('06_page_breaks_blank_page.docx');

        $starts = [
            0 => 'Page 1: before the first break',
            1 => 'Page 2: after first break',
            3 => 'Page 4: after the intentionally blank page 3',
            4 => 'Page 5: pageBreakBefore paragraph',
        ];
        foreach ($starts as $pageIndex => $title) {
            $lines = $this->probeLines($probe['pages'][$pageIndex]);
            $this->assertSame($title, $lines[0]['text'], 'Page ' . ($pageIndex + 1) . ' must start with its heading.');
        }
        // Text before a break does not leak onto the page after it.
        $this->assertStringNotContainsString('Page 2:', $this->probePageText($probe['pages'][0]));
        $this->assertStringNotContainsString('Page 4:', $this->probePageText($probe['pages'][1]));
    }

    // ── Spacing ──────────────────────────────────────────────────────────────

    public function test_line_spacing_single_one_and_a_half_double_and_exact(): void
    {
        $lines = $this->flatLines($this->probeFixture('02_line_spacing_indents_alignment.docx'));

        $iSingle = $this->lineIndex($lines, 'Single (240):');
        $i15 = $this->lineIndex($lines, '1.5 lines (360):');
        $iDouble = $this->lineIndex($lines, 'Double (480):');
        $iExact = $this->lineIndex($lines, 'Custom exact 30pt:');
        $iAtLeast = $this->lineIndex($lines, 'At least 20pt:');

        $single = $this->medianPitch($lines, $iSingle, $i15);
        $oneHalf = $this->medianPitch($lines, $i15, $iDouble);
        $double = $this->medianPitch($lines, $iDouble, $iExact);
        $exact = $this->medianPitch($lines, $iExact, $iAtLeast);

        $this->assertGreaterThan(8.0, $single);
        $this->assertEqualsWithDelta(1.5, $oneHalf / $single, 0.15, '1.5 line spacing');
        $this->assertEqualsWithDelta(2.0, $double / $single, 0.15, 'double line spacing');
        $this->assertEqualsWithDelta(30.0, $exact, 1.0, 'exact 30pt line spacing');
    }

    public function test_paragraph_spacing_before_and_after_is_preserved(): void
    {
        $lines = $this->flatLines($this->probeFixture('02_line_spacing_indents_alignment.docx'));

        $iSpaced = $this->lineIndex($lines, 'Space before 24pt');
        $iNext = $this->lineIndex($lines, 'Left indent 1 inch');
        $iNormal = $this->lineIndex($lines, 'Alignment center:'); // preceded by a paragraph with after=6pt

        $before = $this->gapBefore($lines, $iSpaced);
        $after = $this->gapBefore($lines, $iNext);
        $normal = $this->gapBefore($lines, $iNormal);

        $this->assertGreaterThanOrEqual(23.0, $before, 'space before 24pt');
        $this->assertGreaterThanOrEqual(23.0, $after, 'space after 24pt');
        $this->assertGreaterThan($normal + 12.0, $before, 'the 24pt gap must be clearly larger than the normal gap');
    }

    public function test_gaps_between_ordinary_paragraphs_are_even_and_not_inflated(): void
    {
        $lines = $this->flatLines($this->probeFixture('01_simple_paragraphs.docx'));

        $gaps = [];
        for ($k = 2; $k <= 6; $k++) {
            $gaps[] = $this->gapBefore($lines, $this->lineIndex($lines, "Paragraph {$k}."));
        }
        $this->assertLessThanOrEqual(1.2, max($gaps) / min($gaps), 'paragraph gaps must be consistent');

        // after=8pt on a ~12pt line: the gap stays well below two line heights.
        $pitch = $this->medianPitch($lines, $this->lineIndex($lines, 'Paragraph 1.'), $this->lineIndex($lines, 'Paragraph 2.'));
        $this->assertLessThan(2 * $pitch, max($gaps), 'no unnecessary gap between paragraphs');
    }

    // ── Page size and margins ────────────────────────────────────────────────

    public function test_page_sizes_and_margins_follow_the_sections(): void
    {
        $probe = $this->probeFixture('07_margins_page_sizes.docx');

        // [width, height, left margin, right margin] per page, in pt.
        $expected = [
            [595.0, 842.0, 144.0, 144.0],   // A4 portrait, 2in left/right
            [612.0, 792.0, 36.0, 36.0],     // US Letter, 0.5in
            [842.0, 595.0, 72.0, 72.0],     // A4 landscape, 1in
        ];
        $this->assertCount(3, $probe['pages']);
        foreach ($expected as $i => [$w, $h, $left, $right]) {
            $page = $probe['pages'][$i];
            $this->assertEqualsWithDelta($w, $page['width'], 1.0, "page " . ($i + 1) . ' width');
            $this->assertEqualsWithDelta($h, $page['height'], 1.0, "page " . ($i + 1) . ' height');
            $this->assertEqualsWithDelta($left, min(array_column($page['words'], 'x0')), 3.0, "page " . ($i + 1) . ' left margin');
            $this->assertLessThanOrEqual($w - $right + 2.0, max(array_column($page['words'], 'x1')), 'text must not enter the right margin');
        }
    }

    // ── Text completeness and order ──────────────────────────────────────────

    /** @return array<string, array{string}> */
    public static function flowDocuments(): array
    {
        return [
            '01 simple paragraphs' => ['01_simple_paragraphs.docx'],
            '02 spacing/indents'   => ['02_line_spacing_indents_alignment.docx'],
            '06 page breaks'       => ['06_page_breaks_blank_page.docx'],
        ];
    }

    #[DataProvider('flowDocuments')]
    public function test_text_is_complete_and_in_order(string $file): void
    {
        $probe = $this->probeFixture($file);

        $this->assertSame($this->sourceTokens($file), $this->probeWordTexts($probe));
    }

    /** @return array<string, array{string}> */
    public static function tableDocuments(): array
    {
        return [
            '03 multiple tables'  => ['03_multiple_tables.docx'],
            '04 merged + nested'  => ['04_merged_cells_nested_table.docx'],
        ];
    }

    #[DataProvider('tableDocuments')]
    public function test_table_text_is_complete(string $file): void
    {
        $probe = $this->probeFixture($file);

        $this->assertSameMultiset($this->sourceTokens($file), $this->probeWordTexts($probe));
    }

    public function test_merged_and_nested_tables_stay_inside_the_page_text_area(): void
    {
        $probe = $this->probeFixture('04_merged_cells_nested_table.docx');

        $page = $probe['pages'][0];
        foreach ($page['words'] as $w) {
            $this->assertGreaterThanOrEqual(70.0, $w['x0'], "'{$w['text']}' starts left of the margin");
            $this->assertLessThanOrEqual($page['width'] - 70.0, $w['x1'], "'{$w['text']}' overflows the right margin");
            $this->assertLessThanOrEqual($page['height'] - 70.0, $w['bottom'], "'{$w['text']}' is clipped at the bottom");
        }
    }

    // ── Headers, footers, page numbers ───────────────────────────────────────

    public function test_header_footer_and_page_numbers_are_rendered_on_every_page(): void
    {
        $probe = $this->probeFixture('05_header_footer_page_numbers.docx');
        $header = $this->docxXml((string) file_get_contents($this->docx('05_header_footer_page_numbers.docx')), 'word/header1.xml');
        $this->assertNotNull($header);
        $headerText = trim(implode(' ', $this->docxParagraphTexts($header)));
        $this->assertSame('Quarterly Report - Confidential', $headerText);

        $this->assertCount(2, $probe['pages']);
        foreach ([1, 2] as $n) {
            $text = $this->probePageText($probe['pages'][$n - 1]);
            $this->assertStringContainsString($headerText, $text, "header on page {$n}");
            $this->assertStringContainsString("Page {$n} of 2", $text, "page number on page {$n}");
        }
    }
}
