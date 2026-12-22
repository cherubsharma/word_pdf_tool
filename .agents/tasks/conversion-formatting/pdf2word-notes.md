# Phase 3 PDF->Word notes

No git state changed, nothing committed, no DB/migrate/seed. Only `scripts/pdf_to_docx.py` was changed in app code.
`app/Services/PdfToWordConverterService.php` was not modified: the CLI contract (args, exit codes, `OK:` line) is unchanged, pdfplumber stays primary and the LibreOffice `writer_pdf_import` fallback (selected through `findPython()`/`hasConversionLibrary()`) is untouched.
No new dependency: pdfplumber only, DOCX hand-written with `zipfile`, no lxml / python-docx / pdf2docx. The verification script uses stdlib `xml.etree`.

## Changes in scripts/pdf_to_docx.py (v4)
Text extraction / text-corruption protection
- One page-level `extract_words(use_text_flow=True, return_chars=True)` per page (same tolerances as before, X_TOL=2, Y_TOL=3).
- Table words: words whose centre is inside a `find_tables` (lines strategy) bbox belong to the table. Every glyph is owned by exactly one cell: the cell whose bbox inset by `CELL_CROP_INSET` (1pt) contains the glyph centre, else the full cell, else the nearest cell. A word straddling a rule stays whole (majority cell) unless a real gap separates the parts at the rule. This replaces the per-cell `page.crop` that duplicated overflowing glyphs (audit cause 8, affidavit +16 words).
- Cell words are the page-level `use_text_flow=True` words (cut only where glyphs belong to different cells); lines inside a cell are still built by `group_words_by_baseline` (1.0–1.5pt tolerance). Re-extracting words from each cell's chars merged separate glyph runs ("No.1.", "(viii)Details"), so that was not used.
- Prose lines are grouped by baseline (from the char matrix), tolerance 1.0–1.5pt, so overlapping lines are never interleaved.
- `normalize_serial_column` is kept as the detector of a serial column, but the stray header glyphs (`l`, `N`, `o.` of the stacked "Sl No." header that overflow into body cells) are MOVED back to the header cell instead of being dropped (no text omitted). Affidavit page 1 header now reads "S l N o.".
- Distinct pdfplumber words are always separated by one space (as the old `line_to_text`). A line ending in letter+`-` is joined to the next line without a space (characters unchanged).

Layout
- Page breaks: `w:pageBreakBefore` on the first paragraph of each page (holder paragraph when a page starts with a table); the old standalone `<w:br w:type="page"/>` paragraph is gone. Blank source pages emit one 1pt holder (intentional blank pages kept). No empty paragraph after tables, only a 1pt holder between two adjacent tables or before a table that needs a gap.
- Sections per run of pages with the same size/orientation (`w:orient` for landscape); margins measured (per-side minimum over the section's pages, ≥14.4pt); bottom margin reduced by one median line pitch plus the summed row-border widths of the densest page as slack.
- Paragraphs: lines grouped by pitch (> 1.2 × in-paragraph pitch, which is the smallest common baseline pitch up to 3 × size), font-size change, bold change, list marker, short previous line, centre/left class change and indent change. Alignment left/center/right/both measured against the text block, `w:ind` left/right/firstLine/hanging, `w:spacing line=<pitch> lineRule=exact`, `before` from the measured gap (cursor based), `after=0`. Normal/docDefaults spacing set to 0. The PARA_GAP_MULT blank paragraphs and the ALL-CAPS Heading2 heuristic are removed.
- Runs: font family (Times/Arial/Courier/Calibri/Cambria/DejaVu mapping, subset prefix stripped), bold, italic, size, colour (non-black), underline (thin rules under a word). Fill-in blank rules (`I______, son of`) become underlined non-breaking spaces of the same width. Kerning enabled in docDefaults (`w:kern`); without it LibreOffice set text ~1.6% wider and fixture 11 spilled to 3 pages.
- Tables: real `w:tbl` with grid from cell geometry, `w:gridSpan`, `w:vMerge`, measured `w:gridCol`, `w:tblInd`, `w:trHeight atLeast`, border width/colour from the ruling lines, cell shading from filled rects (≥90% coverage, non-white), cell text formatting from the glyphs (no forced bold row 0), cell paragraphs with alignment/indent, cell margins from the text offset. Widths scaled down only if wider than the printable width. Text overflowing a row to the right (Annexure) continues in that row's last cell with a negative right indent; a ruled column that `find_tables` misses (affidavit p11 "Amount / (in Rs.)") becomes an extra grid column.
- Multi-column bands (≥4 two-sided lines sharing an empty gutter in the middle 20–80% and aligned column starts) become a continuous section with explicit `w:cols` widths and a column break; column 1 is emitted before column 2.
- Headers/footers: lines in the top/bottom 12% repeated on every page (same text after page-number normalisation, y ±3pt) go to `word/header1.xml`/`footer1.xml` (with `titlePg` + first-page parts when page 1 differs), page numbers as `PAGE`/`NUMPAGES` fields, `w:header`/`w:footer` distances measured.

## Commands run
- `scratch/p3_run.ps1`: for every fixture in `tests/Fixtures/conversion/pdf/` and the two user PDFs: `python scripts/pdf_to_docx.py <pdf> scratch/p3/docx/<stem>.docx`, round-trip `soffice --convert-to pdf` (isolated profile `scratch/lo_profile_p3`), then `scratch/p3_verify.py` (text check, structure counts, round-trip page count/size, words per page, PNG renders at 50 dpi in `scratch/p3/png/<stem>_{orig,conv}_pNNN.png`). Log: `scratch/p3/run.log`.
- Text check = multiset of non-whitespace characters of the source words (pdfplumber `extract_words(use_text_flow=True)`) vs the DOCX text (body + header/footer once per page with field values); also token multiset and round-trip PDF characters.
- Debug helpers: `scratch/p3_probe.py`, `p3_dbg.py`, `p3_p7.py`, `p3_find.py`, `p3_tail.py`, `p3_line.py`.

## Results (final run)
| Input | Source pages | Round-trip pages | Text (chars) | Tokens | Structure |
|---|---|---|---|---|---|
| 08 paragraphs | 2 | 2 | equal | equal | 10 paragraphs (was 42), justified, centred title, 1 pageBreakBefore |
| 09 complex tables | 1 | 1 | equal | equal | 2 tables, gridSpan 3 header, shading, 1pt / 1.5pt borders, bold totals |
| 10 multicolumn | 2 | 2 (was 3) | equal | equal | `w:cols num=2`, column 1 then column 2 |
| 11 header/footer | 2 | 2 (was 4) | equal | equal | header1/footer1 parts, `Page {PAGE} of {NUMPAGES}`, words/page 677/675 = source |
| 12 mixed fonts | 1 | 1 | equal | equal | 24/16/14/11/10/8/7pt, bold/italic/underline, right/center/both |
| Annexure_VI | 1 | 1 | equal | equal | 1 table (29 rows), overflow text kept in its row |
| Affidavit | 31 | 32 | equal (13584 chars) | 2527 vs 2526: `e-`+`mail` at a line end joined to `e-mail` (same characters) | 35 tables, 30 pageBreakBefore, no page-break paragraphs |

All round-trip PDFs also have the same characters as the source (`RT_TEXT_EQUAL`). Fixture page sizes are equal; the user PDFs are 595.56x842.04 and come back as A4 595x842 (`sizes_equal=False` is a sub-point difference).

Affidavit extra page: source page 7 has two lines below the table, `(viii) Net income` (y 793–806) and `(ix) Value of stock option benefits if provided by` (y 829–843, past the 842pt page edge). They are clipped in the original (the rendered source page shows nothing below the table). The converter keeps all text, so those two lines need room and flow to a new page. Hiding them would hide legal text, so it was not done. All other affidavit pages match the source word counts, except a 3-word and a 1-word difference on two later pages (words split differently by LibreOffice's render, characters equal).

## Viewed as PNG (orig vs conv)
- Fixture 12 p1: sizes, bold/italic/underline, right/centred/justified paragraphs match.
- Fixture 11 p1: header, body wrap and footer "Page 1 of 2" match after the kerning fix (before it, lines wrapped one word earlier).
- Fixture 10 p1: two real columns, correct order.
- Fixture 09 p1: spanned header, shading, borders, bold totals match.
- Annexure p1: table matches, text that overflows the table in the source also overflows in the conversion, note paragraph on the same page.
- Affidavit p1 (final run): title, blanks rendered as underlines, "PART - I" and "PERSONAL INFORMATION RELATING TO THE DEPONENT" as separate centred bold headings (before the pitch threshold went from 1.3 to 1.2 they were merged), table with "S l N o." header.
- Text-corruption regression: affidavit p2 reads `13. If not, whether you have claimed` / `support yourself?` intact (no `sIfu` zipper).

## Test suite
`C:/xampp/php/php.exe artisan test` (log `scratch/p3_full.log`): 366 passed (1834 assertions), 0 failed, exit 0.
- Affidavit p2: rows 10–20; overflow lines that the source clips inside cells ("support yourself?", "home?", "much?", "relationship and income …") are visible in the row where their glyph centre lies (same placement as the old converter; text complete).
- Affidavit p7/p8: list items now one paragraph each, "(v)" justified with hanging indent; p8 holds the two clipped lines described above.
- Affidavit p11 (conv p12): "Amount / (in Rs.)" now a table column; clipped overflow text in the description cells visible.

## Not verified / limitations
- Word itself was not available; all rendering is LibreOffice 26.8 + pdfplumber renders (glyph shapes are substitutes, layout reliable).
- Fonts not installed on the Linux host (Times New Roman, Calibri, DejaVu Sans) will be substituted there; metric-compatible substitutes (Liberation, Carlito) keep wrapping, others may not.
- The LibreOffice fallback path was not re-run (unchanged code).
- No PHPUnit tests were added in this step (the prompt limited changes to the script); the regression tests of plan items 4–10 are still open.
- Remaining affidavit pages other than 1, 2, 7, 8, 11 were compared by word counts only.
