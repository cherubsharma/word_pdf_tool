# Phase 2 Word->PDF notes

## Changed
Nothing in app code or tests. The Phase 1 audit found LibreOffice output faithful on all 7 Word fixtures and reproduced no defect. This phase re-converted them through the real `DocumentConverterService::convertToPdf` to confirm. No speculative change was made. No git state was changed.

## Ran
- `scratch/p2_run.php`: real service on `tests/Fixtures/conversion/word/*.docx`. Outputs are in `scratch/p2/pdf`. Log: `scratch/p2_run.log`.
- `scratch/p2_check.py`: page sizes, word counts and min x per page, plus PNG renders in `scratch/p2/png`. Log: `scratch/p2_check.log`.

## Results
| Fixture | Pages (expected) | PdfPageCounter | Notes |
|---|---|---|---|
| 01 | 1 | 1 | |
| 02 | 2 | 2 | |
| 03 | 1 | 1 | |
| 04 | 1 | 1 | |
| 05 | 2 | 2 | |
| 06 | 5 | 5 | page 3 has 0 words (intentional blank, kept) |
| 07 | 3 | 3 | 595x842, 612x792, 842x595. Left text edge 144 / 36 / 72 pt, matching the margins |

- No `/DecodeParms` in any LibreOffice output, so PdfPageCounter counts all of them and guest Word->PDF does not fail closed.
- `temp_conversions` had 0 leftover entries after the run.

## Viewed as PNG
- 02: single, 1.5, double, exact and at-least spacing, 24pt before/after, and indents.
- 04: merged and nested tables.
- 05: header and "Page 1 of 2" footer.
- 06 page 3: blank.

Fixtures 01, 03 and 07 were checked by numbers only in this pass. The audit viewed 03. These PNGs are the converted output only. The DOCX source cannot be rendered here, so expectations come from the fixture generator and the audit.
Fonts are pdfplumber substitutes in the renders.

## Not verified
Missing fonts on the Linux host, legacy `.doc`, images, and a table that ends at the page bottom. Known unfixed risk: `taskkill /F /IM soffice.exe` on timeout.
Regression tests for these fixtures (plan items 1-2) were not added, because this step was limited to targeted changes.
