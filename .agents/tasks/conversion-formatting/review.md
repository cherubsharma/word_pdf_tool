# Layout-preserving PDF→Word rewrite plus formatting regression tests for both directions

The PDF→Word converter (`scripts/pdf_to_docx.py`) now produces structured Word output instead of one paragraph per visual line. It builds real paragraphs with measured alignment, indent and line pitch, keeps run fonts and styles, rebuilds tables with spans, shading and borders, emits Word column sections, and writes header/footer parts with PAGE/NUMPAGES fields. Pages are separated with `pageBreakBefore`, which replaces the old standalone break paragraphs that produced extra pages. Word→PDF code is unchanged because the audit reproduced no defect. That behaviour is now covered by 26 regression tests, alongside 26 new PDF→Word tests. The coder reports 52/52 new tests passing twice and a full suite of 417/418, with the one failure explained as a host-suspend artifact in an auth throttle test.

Watch for: PDF→Word has no test for keeping an intentional blank page (**confirmed** gap; the code does keep blank pages). A line ending in `letter-` is joined to the next line without a space, which drops a real space in phrases like "pre- and post-" (**confirmed**, rare). The full suite was never re-run cleanly to completion after the throttle failure (**confirmed**; the isolated re-run passed).

**Verdict**: APPROVED

## High-level view

The architecture is the same as before. `PdfToWordConverterService` still prefers Python + pdfplumber when `findPython()`/`hasConversionLibrary()` succeeds, and still falls back to LibreOffice `writer_pdf_import`. If neither engine is available it raises the same "No conversion engine is available" error. The DOCX is still written by hand with `zipfile`. No dependency was added: there are no `requirements`, Docker or `composer.json` matches for lxml, python-docx or pdf2docx, and the script imports only the standard library plus pdfplumber. `GuestPageLimitService::MAX_GUEST_PAGES` is still 10. The Word→PDF output is still counted by `PdfPageCounter`, which the new tests use directly.

The text-corruption protection is intact and has been strengthened. Page words come from `extract_words(use_text_flow=True)`, and lines are grouped by baseline. The per-cell `page.crop` was replaced by per-glyph cell ownership with an inset-first lookup, which stops overflowing text from being duplicated into two cells. A regression test builds a cell with two lines 1.9pt apart. It proves that plain `extract_text()` zippers them, then asserts the converter keeps both lines intact and never emits `sIfu`. The coder also showed that the test fails when `use_text_flow` is turned off (`scratch/zipper_check.log`).

The script's stated rule is "every extracted glyph is emitted exactly once", and the tests check text against the source: same order for 08 and 10, same token multiset for 09 and 12, all body words for 11. Two transformations come close to that line. Repeated top/bottom lines move into header/footer parts, with the page numbers turned into fields. Line-end hyphens are joined to the next line. The header move keeps the text and only changes where it lives. The hyphen join can lose a space.

Blank-page and spacing handling is not uniform compression. Pages with no regions become an exact-height holder paragraph with `pageBreakBefore`, so blank pages survive. Spacing before and after is measured per paragraph, not forced to a constant. On the Word→PDF side, the tests lock in fixture 06's intentional blank page 3, the page-break starts, and 1.5/2.0/exact-30pt line spacing.

The report is honest. It separates what was viewed as PNG from what was checked only by numbers, says Microsoft Word was never used, says the Linux host fonts were not tested, and admits that the Feature-suite re-run summary was not captured.

<details>
<summary>Issues (3)</summary>

1. **No PDF→Word intentional-blank-page test** — the holder-paragraph path for pages with no regions has no test. Add a fixture PDF with a blank middle page and assert that the round-trip page count matches and the page stays blank.
2. **Hyphen join drops a real space** — `para_runs` joins any line ending in `letter-` to the next line without a space, so "pre-" + "and" becomes "pre-and". Consider joining only when the next line starts with a lowercase letter that continues a word, or document the trade-off.
3. **No clean full-suite run after the throttle failure** — the only complete `php artisan test` run shows 417/418. The Feature-only re-run stopped before its summary. A complete re-run would close the gap. This does not block, because the failing test does not touch converter code and passed in isolation (1.16 s).

</details>

<details>
<summary>Details</summary>

### Scope: unrelated features

The shell was unavailable in this review session, so `git diff` could not be run independently. Scope was checked from three other sources. First, the coder's notes (`pdf2word-notes.md`, `report.md`) say that only `scripts/pdf_to_docx.py` and new or additive test files changed, and that `app/` is untouched. Second, `app/Services/PdfToWordConverterService.php` and `GuestPageLimitService.php` still contain the expected fallback, engine-selection and 10-page-limit code. Third, the full-suite log (`test-output.txt`) shows the existing classes for the other features passing: GuestRestrictionsTest (including `PdfPageCounter` classic and xref-stream cases), ConversionHistoryTrackingTest (Image-to-PDF row included), ConversionHistoryPageTest, AnalyticsTest, ConversionSettingsEnforcementTest (upload limits), RouteAccessTest, the auth classes and the QR front-end assertion. Nothing indicates Docker or deployment changes.

### Cell glyph ownership and the zipper regression

```
page words (use_text_flow=True)
        │
        ├─ chars inside a ruled cell ──► cell by inset box → plain box → nearest
        │     a word straddling a rule with no real gap stays whole (majority cell)
        │     a word split by a >1pt gap keeps its glyphs in their own cells
        │           └─► group_words_by_baseline (1.0–1.5pt) → cell lines
        └─ other words ──► baseline lines → columns / group_paragraphs
```

This design replaces the "tight cell crop bbox" with something stricter. A glyph cannot land in two cells, so the 16 duplicated affidavit words are gone. Baseline grouping still separates lines that are close together. `tests/Support/pdf_probe.py` uses the same tolerances and `use_text_flow=True`, and its `--naive` mode reproduces the bug. Text checks for 09, 11 and 12 compare against this probe, so they share the extractor's view of the PDF. Fixtures 08 and 10 compare against the source DOCX, which gives an independent check.

The serial-column clean-up now moves stray header glyphs back to the header cell instead of dropping them. Affidavit page 1 therefore reads "S l N o.". That is less readable than the source, but no text is lost.

### Text exactness: headers, fields and hyphens

`detect_hf` moves a line into a header or footer only when its text key and baseline (±3pt) match on every page after the first. On a two-page document it must also match on page 1. A number that differs from page to page is only allowed when it equals the page number or the page count, so a varying running line stays in the body. That is the safe failure direction. The header test confirms that the header text is removed from the body and that body words near the page edge ("Memo body", "Paragraph 1.") survive. That edge case first showed up as a test bug and was fixed.

The hyphen rule at `para_runs` (`t.endswith("-") and t[-2].isalpha()`) is the one place where whitespace from the source can disappear. It is correct for words broken across lines ("e-"/"mail" → "e-mail"). It is wrong for suspended hyphens at a line end ("pre-" / "and post-processing" → "pre-and"). The notes call this "characters unchanged", which is true, but the token boundary is lost. The case is rare and does not block.

### Blank pages, page breaks and spacing

PDF→Word: a page whose regions list is empty becomes `holder(1.0, pb=True)` in the current section, or a new `nextPage` section when the geometry changes. A page that held only a running header or footer also becomes a blank page, not a dropped one. The tests assert that the `pageBreakBefore` count equals pages − 1, that there are no break paragraphs and no runs of empty body paragraphs, and that the DOCX→PDF round-trip page count equals the source for 08–12. None of those fixtures has a blank page, so the blank-page path is untested (Issue 1).

Word→PDF: the tests cover page counts for all 7 fixtures, the intentional blank page in fixture 06, no trailing page, headings that start each page after a break, line-spacing ratios, 24pt before/after gaps, even ordinary gaps, per-section page size and margins, table bounds and "Page N of 2" footers.

### Test harness hygiene

`RunsRealConverters` skips with `markTestSkipped` when soffice, Python+pdfplumber or ZipArchive is missing. It copies inputs to the OS temp dir as real `UploadedFile`s and snapshots `storage/app/temp_conversions` around every conversion. Nothing touches the network. The fallback test forces `hasConversionLibrary()` to false through a subclass, and skips if `PYTHON_BINARY` would still select Python. The no-engine test mocks LibreOffice as unavailable and asserts the error and a clean temp dir. The earlier 15-failure run came from two overlapping test runs seeing each other's temp dirs. It was correctly diagnosed, and the run script now refuses to start while another run is active.

### Report accuracy

The report gives the numbers with their raw logs: 52/52 new tests (695 assertions) twice, and a full suite of 417/418 (2526 assertions). The one failing test logged 60370 s, which fits a 60 s rate-limit window expiring during a host suspend. It states its limits: LibreOffice 26.8 only (no Microsoft Word), Linux fonts untested, the affidavit's 32 vs 31 pages caused by source-clipped text, the centred-first-line split, a fallback test that checks only text presence, and which renders were viewed at 50 dpi versus checked by numbers. Nothing in it overclaims.

</details>

<details>
<summary>File map</summary>

- `scripts/pdf_to_docx.py`: rewritten layout pipeline (glyph-owned cells, paragraphs, runs, tables with spans, columns, header/footer fields, `pageBreakBefore`, per-size line pitch in `group_paragraphs`).
- `tests/Concerns/BuildsPdfFixtures.php`: added `makeTextPdf()`.
- `tests/Concerns/RunsRealConverters.php` (new): real-engine helpers, skips, temp_conversions snapshots, DOCX XPath helpers.
- `tests/Support/pdf_probe.py` (new): pdfplumber word dump and `--naive` mode.
- `tests/Feature/WordToPdfFormattingTest.php` (new): 26 Word→PDF layout cases.
- `tests/Feature/PdfToWordConversionTest.php` (new): extraction, fallback, no-engine and zipper regression tests.
- `tests/Feature/PdfToWordFormattingTest.php` (new): 20 PDF→Word structure and round-trip cases.

Full change: `git -C c:/xampp/htdocs/word-pdf-tool diff` plus the untracked files above.

</details>
