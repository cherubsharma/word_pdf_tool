# Conversion formatting: integration and test report (iteration 1)

Scope: Word->PDF (`DocumentConverterService`, LibreOffice) and PDF->Word (`PdfToWordConverterService` + `scripts/pdf_to_docx.py`, pdfplumber primary, LibreOffice `writer_pdf_import` fallback). Work was done in place. No git state was changed, nothing was committed, and no migrate, seed or MySQL access happened. Tests use the in-memory SQLite from `phpunit.xml`.

**Status:** the new conversion tests pass after the fixes: 52 passed, 695 assertions, run twice.

The full suite gave 417 of 418 passed. The single failure is a wall-clock artifact in an auth rate-limit test: the host was suspended mid-test, and the same test passes on re-run. Details are in "Commands run" (items 5 and 6).

## Root causes (from `audit.md`, confirmed or refuted by the tests)

Word->PDF
- No layout defect was reproduced on the 7 Word fixtures. LibreOffice's default `writer_pdf_Export` output has the right page counts, keeps the intentional blank page, and gets page sizes, margins, spacing, tables and header/footer page numbers right. Because the audit found nothing to fix, nothing was changed. The new regression tests now lock this behaviour.
- Remaining risks that were not reproduced here: missing fonts on the Linux host (metrics change, so wrapping and page count can change), legacy `.doc` files, and a table that ends exactly at the page bottom.

PDF->Word (original causes, all inside `scripts/pdf_to_docx.py`)
1. Multi-column text was merged across the full page width, which scrambled reading order and spilled onto extra pages.
2. A standalone `<w:br w:type="page"/>` paragraph, fixed 11pt text and fixed spacing pushed dense pages past one page. This produced the extra pages (fixture 11: 4 pages instead of 2).
3. Headers and footers were written as body text, and page numbers were plain text.
4. Run formatting was flattened (one size, Calibri, no italic/underline, no right or justified alignment).
5. Every visual line became its own paragraph, and blank paragraphs were used as spacing (fixture 08: 42 paragraphs for 8).
6. Tables were flattened: no `gridSpan`/`vMerge`, no shading, row 0 forced bold, fixed margins.
7. `find_tables` missed a ruled column (affidavit page 11 "Amount / in Rs.").
8. Per-cell `page.crop` gave text that overflows a cell to two cells (+16 duplicated words in the affidavit).
9. Found in this iteration: when one page mixes font sizes, the in-paragraph line pitch was taken from the smallest print on the page. On fixture 12 the 7pt pitch (~8.5pt) made every 11pt line (pitch ~13.5pt) start a new paragraph. The justified paragraph therefore came out as 5 separate left-aligned one-line paragraphs, with no `w:jc="both"`. The new test `test_run_formatting_and_alignment_are_detected` caught this.

## Word->PDF improvements
None in app code (no defect reproduced). Regression tests were added: `tests/Feature/WordToPdfFormattingTest.php`.

## PDF->Word improvements
Phase 3 (`pdf2word-notes.md`) changed `scripts/pdf_to_docx.py` in these ways:
- Glyph ownership by exactly one cell. The use_text_flow / inset / baseline protection is kept.
- `pageBreakBefore` replaces break paragraphs.
- Sections are measured per page size.
- Real paragraphs with measured alignment, indent and exact line pitch.
- Run fonts, sizes, bold, italic, underline and colour.
- Tables with spans, shading, borders and the missing-column fallback.
- Word column sections.
- Header and footer parts with PAGE/NUMPAGES fields.

This iteration: one integration fix in `group_paragraphs`. The paragraph-break threshold now uses the common baseline pitch of lines with the same font size, when that pitch is plausible for single-spaced text (≤ 1.6 × font size). Otherwise it falls back to the old page-wide pitch. Documents with a single font size are unaffected, because the per-size pitch equals the old value.

Re-run of `scratch/p3_run.ps1` after the fix (`scratch/p3/run.log`; it converts every fixture and both real PDFs, round-trips each DOCX with soffice and checks text):
- Fixture 12 went from 13 to 8 paragraphs, and the justified paragraph is now one `w:jc="both"` paragraph.
- Every other input is identical to the Phase 3 run: paragraphs 08=10, 09=40, 10=13, 11=19, affidavit=730, Annexure=60. Per-page word counts, round-trip page counts (2/1/2/2/1/32/1) and `TEXT_EQUAL` / `RT_TEXT_EQUAL` are also unchanged.

## Files modified in this iteration
- `scripts/pdf_to_docx.py`: per-font-size pitch in `group_paragraphs` (about 20 lines).
- `tests/Concerns/BuildsPdfFixtures.php`: added `makeTextPdf()` (additive).
- New: `tests/Concerns/RunsRealConverters.php`, `tests/Support/pdf_probe.py`, `tests/Feature/WordToPdfFormattingTest.php`, `tests/Feature/PdfToWordConversionTest.php`, `tests/Feature/PdfToWordFormattingTest.php`.
- Earlier phases changed only `scripts/pdf_to_docx.py`. `app/` is untouched (services, controllers, guest limit, validation, routes, cleanup).

## Dependencies added
None. The tests use PHPUnit, ZipArchive and DOM, plus the existing Python + pdfplumber through the same interpreter that `findPython()` selects. The DOCX is still written by hand with `zipfile`. No lxml, python-docx or pdf2docx.

## Tests added
All tests run the real engines and `markTestSkipped` when soffice or python+pdfplumber is missing. No network is used. Inputs are copied to the OS temp dir as real `UploadedFile` instances. Each conversion asserts that `storage/app/temp_conversions` is unchanged afterwards.
- `WordToPdfFormattingTest` (26 cases):
  - page counts 1/2/1/1/2/5/3 through `PdfPageCounter`;
  - no blank page except fixture 06 page 3, and no extra trailing page;
  - page breaks start pages 1, 2, 4 and 5 with their headings;
  - line spacing ratios 1.5 and 2.0 (±0.15) and exact 30pt (±1);
  - 24pt before/after gaps;
  - even gaps between ordinary paragraphs (no inflation);
  - page sizes and margins per section (fixture 07);
  - text order (01, 02, 06) and table text completeness (03, 04);
  - nested/merged table stays inside the margins;
  - header plus "Page N of 2" on each page.
- `PdfToWordConversionTest` (6 cases):
  - existing extraction: name, parts, every word in reading order (08), real `w:tbl` (09);
  - LibreOffice fallback with Python disabled: valid DOCX containing "Annual Review" / "Paragraph 1.";
  - no engine available: the "No conversion engine is available" error, and the temp dir is clean;
  - text-corruption regression: a cell holds two lines 1.9pt apart, `If not, whether you have claimed` and `support yourself?`. The test asserts that plain `extract_text()` zippers them, which proves the fixture reproduces the bug. It then asserts that the converter keeps both lines intact in a `w:tc` and that `sIfu` never appears.
- `PdfToWordFormattingTest` (20 cases):
  - no page-break paragraphs; `pageBreakBefore` count = pages - 1; no consecutive empty body paragraphs (08-12);
  - round-trip DOCX->PDF page count = source for 08-12;
  - text order equals the source DOCX (08, 10), and token multisets are equal (09, 12);
  - 08 paragraph grouping, centred title, justified paragraphs, `w:line` within 10% of the measured pitch;
  - 12 sizes 24/16pt, bold/italic/underline, right/center/both;
  - 10 `w:cols num=2`, with no false columns on 08 or 12;
  - 11 header/footer parts, PAGE field, header text removed from the body, body words complete; round-trip "Page N of 2";
  - 09 gridSpan=3 "Q1-Q4" header, non-white shading, single borders, bold total "634".

## Commands run and results
1. `scratch/run_tests.ps1 -filter WordToPdfFormattingTest` → `test-output.txt`. Two runs overlapped by accident (a queued background run and a `Start-Process` run). Each run saw the other's `temp_conversions/<uuid>` dir, so the run that was recorded shows 15 failed and 11 passed, all on the temp-dir assertion. This is test interference, not a converter defect. `run_tests.ps1` now refuses to start while another `artisan test` is running.
2. `scratch/run_tests.ps1 -filter "FormattingTest|PdfToWordConversionTest"` → `scratch/new-tests.txt`: **52 tests, 50 passed, 2 failed (684 assertions), 156 s**. Results per class:
   - `PdfToWordConversionTest` 6/6 passed, including the LibreOffice fallback (8.7 s) and the zipper regression.
   - `WordToPdfFormattingTest` 26/26 passed.
   - `PdfToWordFormattingTest` 18/20 passed. Failures:
     - (a) `run formatting and alignment are detected`: no `w:jc="both"` in fixture 12. This is converter root cause 9 above, fixed in `group_paragraphs`.
     - (b) `repeated header and footer ...`: a test bug. The test excluded every word in the top/bottom 12% of the page, which also removed real body lines ("Memo body", "Paragraph 1.", "10."). The test now excludes only the lines whose text is the header or the `Page N of M` footer.
3. `python scratch/zipper_check.py` → `scratch/zipper_check.log`. It converts the same zipper PDF with the real script and with a scratch copy where `extract_words` uses `use_text_flow=False`. Real script: `If not, whether you have claimed | support yourself?` (intact). Without text flow: `have claimed | Isfu npopto, rwt hyeotuhresre lyf?ou` (zippered). So the regression test does fail if the protection is removed.
4. After both fixes: `scratch/run_tests.ps1 -filter "FormattingTest|PdfToWordConversionTest"` → `scratch/new-tests.txt`, run twice (EXIT 0 at 23:13:04 and at 23:17:49).
   - Each run: **52 passed, 0 failed, 695 assertions**.
   - Per class: PdfToWordConversionTest 6/6, PdfToWordFormattingTest 20/20, WordToPdfFormattingTest 26/26. No skips.
   - The `scratch/p3_run.ps1` fixture + real-PDF re-run was done in between (see "PDF->Word improvements").
5. **Full suite**: `php artisan test` → `test-output.txt` (started 2026-11-18 23:18, `EXIT:1`).
   - Result: **418 tests: 417 passed, 1 failed (2526 assertions)**. That is 366 tests before this iteration plus the 52 new ones.
   - The failure is `Tests\Feature\Auth\RegistrationValidationTest > login throttle key uses the normalised email` ("Session is missing expected key [errors]").
   - PHPUnit reports a time of **60370 s** for that single test, and 82302 s for the whole run. The host was suspended during the run: the wall clock jumped about 23 hours between START and EXIT. The test makes 5 bad logins, then expects the 6th attempt to still be locked out. A 60 s rate-limit window that expires during a suspend gives exactly this failure.
   - This is a wall-clock artifact, not a regression. The test does not touch any converter code, and nothing under `app/` or the auth code was changed.
   - It passed in the follow-up run (item 6, 1.16 s), and it passed in Phase 3.
6. `php artisan test --testsuite=Feature` → `scratch/feature-only.txt` (started 2026-11-19 22:09).
   - Every class through `UserProfileTest` passed, including `RegistrationValidationTest` (throttle test 1.16 s), `PdfToWordConversionTest` 6/6 and `PdfToWordFormattingTest` 20/20.
   - The last class (`WordToPdfFormattingTest`) and the `Tests:` summary line had not been written when this report was finalised, so the Feature-suite totals are not available. Expected: 417 tests, exactly one fewer than the plain run (the Unit `ExampleTest`).
   - `WordToPdfFormattingTest` passed 26/26 in item 4 (twice) and in item 5.

Earlier record: Phase 3 full suite (`pdf2word-notes.md`): 366 passed, 0 failed.

## Known limitations
- Word->PDF fidelity depends on fonts on the host. The Linux/Docker host was not tested.
- PDF->Word page fit depends on font metrics in the consuming app. The round trips use LibreOffice 26.8, not Microsoft Word. Word was not available.
- Affidavit (Phase 3 run): the round trip gives 32 pages for 31 source pages. Page 7 has two lines below the table that the source clips at the page edge. The converter keeps the text, so those lines flow to a new page.
- The affidavit `e-`/`mail` line-end hyphen join produces one token instead of two. The characters are the same.
- Centred paragraphs whose first line nearly fills the width are split into a left-aligned first line and a centred rest. Fixture 12 shows this. It is not asserted by any test and not fixed.
- The LibreOffice fallback is only tested for a valid DOCX and text presence, not for layout.

## Cases that cannot be reproduced exactly
- Glyph-exact fonts when the PDF embeds subset fonts that are not installed.
- Text that the source PDF clips (outside the page or the cell): it is kept and becomes visible.
- Absolute-positioned and overlapping layouts beyond ruled tables, column bands and flowing paragraphs.

## Verified visually vs not
- Viewed as PNG in earlier phases (audit, Phase 2, Phase 3): Word fixtures 02, 03, 04, 05 and 06 page 3; PDF fixtures 09, 10, 11 and 12 (original vs converted); affidavit pages 1, 2, 7, 8 and 11; Annexure page 1. These renders are LibreOffice output rendered with pdfplumber, so glyph shapes are substitutes.
- Viewed in this iteration: fixture 12 page 1, original next to the round trip (`scratch/p3/png/12_pdf_mixed_fonts_{orig,conv}_p001.png`, 50 dpi). These match: title, heading, mixed-run line, right-aligned, centred-italic, justified (now one justified block) and 7pt grey paragraphs. One difference: the justified paragraph wraps at different words ("…reviews the quarterly / figures…" instead of "…reviews the / quarterly…"). This is because LibreOffice re-flows the text with its own metrics. It is still 5 lines on 1 page.
- Not viewed in this iteration: the affidavit and the other fixtures after the `group_paragraphs` fix. They are checked by numbers only, and those numbers are identical to Phase 3.
