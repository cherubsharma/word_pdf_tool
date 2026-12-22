# Phase 1 audit: conversion formatting

No application code, git state or DB was touched. Experiments live in `scratch/` (a1 = Word->PDF, a2 = PDF->Word via `scripts/pdf_to_docx.py`, round-tripped to PDF with LibreOffice 26.8 for rendering).

Legend: [V] verified by viewing a rendered PNG, [T] verified by text/XML/numbers only, [C] code reading only, [N] not verified.

PNGs were rendered with pdfplumber (`render_pages.py`), so glyph shapes in the images are pdfplumber's substitutes, not the real fonts. Layout, spacing and structure are reliable. Font faces are not.

## 1. Word -> PDF (`DocumentConverterService`)

Command (Windows via .bat, Linux via proc_open):
`soffice -env:UserInstallation=file:///<tmp>/lo_profiles/<uuid> --headless --norestore --nofirststartwizard --convert-to pdf --outdir <work> <file>`.
No filter options, so LibreOffice's default `writer_pdf_Export` is used. A new profile directory is created per request and deleted afterwards (cold start: first run 8.8 s, then 2.5-3.1 s).

### Experiment results (7 Word fixtures, converted with the same command)
| Fixture | Expected | Got | Viewed |
|---|---|---|---|
| 01 simple | 1 pg | 1 | [T] |
| 02 spacing/indent/align | 2 | 2 | [V] `scratch/a1/png/02_..._p001.png`: single/1.5/double/exact/at-least spacing, 24pt before/after, left+right indent and first-line indent all visible and correct |
| 03 tables | 1 | 1 | [V] `03_multiple_tables_p001.png`: three tables, header shading, unequal columns, thick blue and dashed borders, right-aligned amounts correct |
| 04 merged/nested | 1 | 1 | [V] `04_..._p001.png`: gridSpan, vMerge, nested table all preserved. Nested table's bottom edge sits flush with the outer cell border (cosmetic, matches source) |
| 05 header/footer | 2 | 2 | [V] `05_..._p001.png`: italic right header, centered "Page 1 of 2" footer correct |
| 06 page breaks | 5, page 3 blank | 5, p3 BLANK | [T] blank page kept (intentional) |
| 07 margins/sizes | 3 (A4, Letter, A4 landscape) | 3, 595x842 / 612x792 / 842x595 | [T] text x-extents match margins (144 / 36 / 72 pt) |

**Conclusion: on these fixtures LibreOffice's Word->PDF output is faithful. I could not reproduce any blank-page, extra-trailing-page, spacing or table defect.** The fixtures are synthetic and Calibri-based; a real-world failure (extra trailing page after a full-page table, a document with fonts not installed, legacy `.doc`) was not reproduced and remains unverified [N]. Word fixtures contain no images, so PDF image downsampling (default JPEG 90% / 300 dpi) is also [N].

Candidate causes from the brief:
- **Rendering configuration**: nothing in the command alters layout. Default export settings are used. No defect found. Possible hardening only: an explicit `writer_pdf_Export` filter (e.g. `ReduceImageResolution=false`, `UseTaggedPDF`), which changes nothing on text layout.
- **Missing fonts**: output fonts are Calibri / Calibri-Bold / Calibri-Italic in the PDF, so Calibri resolves on this machine [T]. No font-substitution reflow was observed. Not tested with an absent font. The production host (Docker/Linux, per the install instructions) may lack Calibri/Times; there, LibreOffice would substitute (Carlito if installed) and metrics could shift. [N] cannot be tested here.
- **Compatibility / page breaks / table layout / margins**: all correct in the table above.
- **Operational risks [C]**: on timeout, `taskkill /F /IM soffice.exe` kills every LibreOffice instance on the machine (it can kill a concurrent user's conversion or the PDF->Word fallback). Windows branch always returns exit code 0, so failures are detected only by absence of output.

### PdfPageCounter on LibreOffice output (guest Word->PDF)
`scratch/count_pages.php` ran `PdfPageCounter::count()` on all LO outputs [T]: all 7 returned the right count (1,2,1,1,2,5,3). LO 26.8 writes classic xref, no `/ObjStm`, no `/DecodeParms`, so the `decodeFlate` rejection of predictors is never reached. Guest Word->PDF does not fail closed. Latent risk only: if a future LO writes xref/object streams with a predictor, counting would return null and guests would be rejected with the "could not verify" message. Several of the user's own PDFs with ObjStm/XRefStream also counted correctly (e.g. 26, 29, 65 pages). One with DecodeParms (`YOUNG1506...pdf`) counted 1, presumably because the predictor is only on a non-page-tree stream. `draftofincomeaffidavit...pdf` = 31 (classic xref).

## 2. PDF -> Word (`scripts/pdf_to_docx.py`, primary engine)

Flow (code): per page `find_tables` (lines strategy), per-cell crop with 1pt inset and `extract_words(use_text_flow=True)`, baseline grouping (`group_words_by_baseline`, y_tol 1.0-1.5), prose words outside table bboxes grouped by `LINE_Y_SNAP=4`, blocks sorted by `top`, hand-written DOCX XML.

### Existing text-corruption protection: confirmed [T]
The original affidavit page 2 read with plain pdfplumber text shows the zipper corruption (`13. sIfu pnpoot,r wt yhoeuthrseerl yf?o u have claimed`). The converted DOCX (rendered) reads `13. If not, whether you have claimed support yourself?` (`scratch/a3_p11.log`). So `use_text_flow=True`, the tight crop and baseline grouping are doing their job, and must be kept. I did not re-run with `use_text_flow=False` as a separate experiment; the zipper in the raw extraction above is the same failure mode.

### Results
| Input | Orig pages | Conv pages | Words orig/conv | Viewed |
|---|---|---|---|---|
| 08 paragraphs | 2 | 2 | 594/594 | [T] only (docx stats: 42 paragraphs, one per line) |
| 09 complex tables | 1 | 1 | 61/61 | [V] |
| 10 multicolumn | 2 | **3** | 753/753 | [V] |
| 11 header/footer | 2 | **4** | 1352/1352 | [V] |
| 12 mixed fonts | 1 | 1 | 198/198 | [V] |
| Annexure_VI draft | 1 | 1 | 185/185 | [T] |
| affidavit (31 pp) | 31 | 31 | 2513/2529 (+16) | [V] pages 2 and 11 |

Images (all under `scratch/a2/`; `png_orig` vs `png_conv`): `10_pdf_multicolumn_p001`, `11_pdf_header_footer_p001/p002`, `12_pdf_mixed_fonts_p001`, `09_pdf_complex_tables_p001`, `draftofincomeaffidavitinmaintenancecase_p002/p011`. The image viewer returned images without labels and not always in request order. I matched orig vs converted by content (formatting richness, text, and numeric checks in `a3_p11.log`), not by order.

### Confirmed root causes
1. **Multi-column text is interleaved (text order broken)** [V]. `group_words_into_lines` merges words across the full page width by `top`, so left- and right-column lines are joined into a single paragraph and sentences are scrambled. Evidence: converted page 1 of fixture 10 reads "Two column layout quick brown fox jumps over the lazy dog while" with fragments of both columns mixed, where the original has two clean columns. This also spills to a 3rd page (400/273/80 words vs 673/80). Word count is preserved, order is not. No column detection exists.
2. **Extra pages from the hand-written page-break scheme** [V]. Every page after the first is preceded by `PAGE_BREAK`, a paragraph holding `<w:br type=page>`, and each page's content is emitted at fixed 11pt Calibri with `line=264` (1.1) and `after=40/60`. When the source page is dense (e.g. the 11pt-ish memo page with a header and footer), the converted page holds less than the original page's content in the available height, so the tail spills over and a mostly empty extra page appears. Fixture 11: 599/78/613/62 words per page vs 677/675 [V: `11_..._p002.png` shows one paragraph and the footer text alone on the page]. The break paragraph itself also consumes a line. There is no page-fit logic and no use of `pageBreakBefore`.
3. **Header/footer become body text, mid-page** [V]. No header/footer parts are written (the DOCX has only document/styles/settings). Repeated header text ("ACME Corp - Internal Memo") becomes the first body paragraph and the "Page 1 of 2" footer is emitted as a paragraph after the content, which is what lands on the extra page in cause 2. Page numbers are plain text, not fields.
4. **All run formatting is flattened** [V on fixtures 12 and 09, T on XML]. Docx stats show no italic (`<w:i/>`: 0), no underline, no `w:ind`, no `w:spacing before`, and `build_paragraph` uses a constant `size_hp=22` (except a hard-coded 13pt for "centered ALL-CAPS" headings). Font family is always Calibri: in the affidavit the source is Times New Roman 14pt (`a3_p11.log` chars), the output Calibri 11pt. In fixture 12, 24pt/16pt/8pt/7pt sizes, bold/italic/underline mix, right alignment and justification were all lost; every line is left aligned at one size. Only table header-row bold and the heading heuristic produce bold.
5. **Every visual line is a paragraph** [T]. Fixture 08: 42 paragraphs for 8 source paragraphs. `build_paragraph` is called per line; blank paragraphs are inserted by a vertical-gap heuristic (`> 1.6 x median line height`). The affidavit DOCX has 666 paragraphs, 236 of them empty (also one `empty_paragraph(after=80)` after every table). The source's line spacing and paragraph grouping are therefore not reproduced and lines cannot reflow in Word. Alignment is only left/center (centre-heuristic); right/justified never emitted [V fixture 12].
6. **Table structure flattening** [V fixture 09]. Cells are plain text: no `gridSpan`/`vMerge` (docx stats gridSpan=0), so the "Q1-Q4 Sales" spanned header is split over empty cells; no shading, no thick/coloured borders (a fixed `TableGrid` style), row 0 is always bolded as a header, bold totals are lost, row heights become compact (cell margin 40 twips, `line=240`). Page margins are a fixed 56.7pt (2 cm) on all sides instead of measured.
7. **Table detection can cut off a column** [V + T]. In the affidavit page 11, `find_tables` on the source returns a bbox x 118-454 while text extends to x=577; the "Amount" header column lies outside the detected table. Words outside table bboxes are emitted as prose, so "Amount / in Rs." shows up as loose paragraphs under the table (converted page 11 image) instead of a column. The fixed-rule ('lines' only) table finder has no text-alignment fallback.
8. **Duplicated words from per-cell crops** [T]. Converted affidavit has 16 more words than the source (2529 vs 2513). The converted page-11 text repeats `expenditur al care/clothing`, `Box charges &`, `Internet services`, because text in the source overflows its cell's rule lines and is captured by both the cell and its neighbour. Two lines that overlap by about 2pt also leave `home? much?` stray on a row below the one it belongs to [T]. This is a text-completeness defect in a correct page count.
9. **Tall-row rendering** [V]. Source rows in the affidavit are taller (about 1.5-2 line gaps, e.g. "(a) Dependent" on its own line) than the converted rows, since cell text is collapsed to one line (`clean_cell` joins lines). Row heights and cell-internal line breaks are not preserved.

### Blank-page behaviour in PDF->Word
No blank paragraphs-only page was produced in the 31-page affidavit (31 pages, same count) [T], but only because converted pages are compact. The risk is structural (cause 2): the page-break paragraph + at-edge content spill. No section breaks are written; page size comes only from page 1 (`section_props(first_page)`), so mixed-size/orientation PDFs are all forced into page-1 geometry [C].

## 3. LibreOffice fallback for PDF->Word (`PdfToWordConverterService`)
[C] `findPython()` accepts the first of python/python3/py that can `import pdfplumber`. If none, it falls back to `soffice --infilter="writer_pdf_import" --convert-to "docx:MS Word 2007 XML"`. Observations:
- There is **no fallback when the Python script fails** (timeout, exception): `runPythonConverter` throws and the request returns 500. The fallback is chosen only when Python/pdfplumber are missing.
- Windows branch of the Python runner only errors if stderr is non-empty AND no output file exists.
- Error and comment text still mention PyMuPDF (stale).
- **Experiment not completed [N]**: I started a fallback run (`scratch/a4_lofallback.ps1`, writer_pdf_import on fixtures 08-11 and the affidavit) but the shell stopped returning output/writing files, so no fallback results (page counts, text boxes vs. flowing text) were obtained. The file header describes the fallback as producing positioned text boxes; that is unverified by me. This must be re-run in Phase 3 if the fallback is to be regression-tested.

## 4. Temp file handling [C]
Work dir: `storage/app/temp_conversions/<uuid>` (input moved in, .bat/stdout/stderr/sentinel files written there). LO profile: `sys_get_temp_dir()/lo_profiles/<uuid>`. Both deleted in `finally`. Fine. Per-request cold profile costs 2.5-9 s per conversion. Nothing there affects formatting.

## 5. Existing tests and guest limit [C]
- `tests/Feature/DocumentConversionTest.php` mocks `DocumentConverterService`; no real conversion is exercised. There is no test for `PdfToWordConverterService` or `pdf_to_docx.py`. `tests/Concerns/BuildsPdfFixtures.php` builds synthetic PDFs for page counting. `phpunit.xml` runs `tests/Unit` and `tests/Feature` on in-memory SQLite. `tests/Fixtures/conversion/` (7 DOCX, 5 PDF, generator, README) is available. Loose scripts in `tests/Manual` (run_tests.php, verify_docx.py, ...) are not part of phpunit.
- Guest limit: Word->PDF checks the produced PDF (`checkPdfBytes`), PDF->Word checks the uploaded PDF (`checkPdfUpload`); both fail closed on null. Not to be changed.
- Image-to-PDF, QR, auth, history and analytics are untouched by anything proposed below.

## 6. Implementation plan (no major architecture change needed)
**Word->PDF**: no defect reproduced, so no behaviour change is justified now. Phase 2 should be limited to: regression tests that run the real LO command on the existing fixtures (page counts 1,2,1,1,2,5,3, blank page 3 kept, page sizes, margins) and skip if LO is absent; a PdfPageCounter test over real LO output; and optionally make `taskkill` target only the PID/profile of this job. If the user has a specific Word file that misbehaves, I need it (and the host font set) to reproduce.

**PDF->Word** (all inside `scripts/pdf_to_docx.py`, keeping pdfplumber, the tight-crop/use_text_flow/baseline logic and the LO fallback):
1. Column detection for prose (cluster words by x gaps; emit column 1 then column 2) so reading order is correct.
2. Group lines into paragraphs using gap, left edge and line fullness; write real indent, spacing and line spacing from measured values; use alignment detection (left/center/right/justified) from line extents against the text block.
3. Run formatting from `chars`: size, bold/italic from fontname, underline from rects/lines; map the font family name when a standard one.
4. Measured margins from the page's text/table bbox, per-page size/orientation via section breaks (no break paragraphs); drop the page-break paragraph in favour of a section break or `pageBreakBefore` on the first paragraph of each page, and size content so a page cannot spill.
5. Tables: add a text-alignment fallback / extend bbox for columns with text outside the detected table; derive `gridSpan`/`vMerge` from the cell geometry; carry shading and bold from rects/fonts; de-duplicate words claimed by two cells (assign each word to one cell by its midpoint, no re-crop of overflow).
6. Header/footer: detect lines repeated at the same y on most pages and write them to header/footer parts.
These are targeted changes to one file; no new dependency, so I see no need for a proposal that requires approval.

## 7. Not verified
- Word->PDF with missing fonts, legacy `.doc`, images, a table ending exactly at the page bottom (Word's mandatory trailing paragraph).
- LO `writer_pdf_import` fallback output (see section 3).
- Original vs converted pages of the second user PDF (`Annexure_VI...`, 1 page) visually: only page count and word count (185/185) were compared; `Annexure` DOCX has a single 29-row table and 3 empty paragraphs [T].
- Affidavit pages other than 2 and 11 were compared by word count only.
