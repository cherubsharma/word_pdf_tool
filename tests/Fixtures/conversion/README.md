# Conversion formatting fixtures

Small generated documents for testing Word to PDF and PDF to Word formatting preservation.
Everything is produced by `generate_fixtures.py` using only the Python standard library
(hand-written OOXML in a zip, no lxml / python-docx / pdf2docx). PDFs are made by converting
the DOCX files in `pdf_sources/` with LibreOffice headless.

## Regenerate / verify

```powershell
python tests/Fixtures/conversion/generate_fixtures.py          # DOCX + PDFs (needs LibreOffice)
python tests/Fixtures/conversion/generate_fixtures.py --no-pdf # DOCX only
python tests/Fixtures/conversion/verify_fixtures.py            # LibreOffice-converts every DOCX, opens every PDF with pdfplumber
powershell -NoProfile -ExecutionPolicy Bypass -File tests/Fixtures/conversion/run_verify.ps1  # same, output to v.log
```

LibreOffice path: `C:\Program Files\LibreOffice\program\soffice.exe` (isolated temp profile is used).
Expected page counts below come from LibreOffice 26.8 (`verify_fixtures.py` output).

## Word set (`word/`), inputs for Word to PDF

| File | Exercises | Expected PDF |
|---|---|---|
| `01_simple_paragraphs.docx` | Title plus 6 normal paragraphs, 8pt space after | 1 page, A4 |
| `02_line_spacing_indents_alignment.docx` | Line spacing single (240), 1.5 (360), double (480), exact 30pt, at-least 20pt; 24pt before/after; left/right indent; first-line indent; left/center/right/justified | 2 pages |
| `03_multiple_tables.docx` | 3 fixed-layout tables: equal widths with header shading; unequal widths with thick blue borders, right-aligned amounts, alternating shading; dashed grey borders; text after tables | 1 page |
| `04_merged_cells_nested_table.docx` | gridSpan across 4 columns, vMerge over 3 rows, 2-col span in middle row, nested 2x2 table in a cell | 1 page |
| `05_header_footer_page_numbers.docx` | Right-aligned italic header, centered footer "Page N of M" (PAGE/NUMPAGES fields), 18 paragraphs over 2 pages | 2 pages |
| `06_page_breaks_blank_page.docx` | Explicit `w:br type=page` breaks, two consecutive breaks giving an intentionally blank page 3, and a `pageBreakBefore` paragraph | 5 pages, page 3 blank (must be kept) |
| `07_margins_page_sizes.docx` | 3 sections: A4 portrait with 1in/2in margins, US Letter with 0.5in margins, A4 landscape with 1in margins | 3 pages (595x842, 612x792, 842x595 pt) |

## PDF set (`pdf/`), inputs for PDF to Word

Source DOCX for each PDF is in `pdf_sources/` with the same name.

| File | Exercises | Pages |
|---|---|---|
| `08_pdf_paragraphs.pdf` | Centered bold title, 8 justified paragraphs, 1.25 line spacing, 8pt after | 2 |
| `09_pdf_complex_tables.pdf` | Table with a 3-column spanned header, shaded header/total cells, bold totals, empty spanned cell; second 3-col table with 6 rows and thick borders | 1 |
| `10_pdf_multicolumn.pdf` | Two-column section (text order must read column 1 then column 2) | 2 |
| `11_pdf_header_footer.pdf` | Repeated italic header, right-aligned footer "Page N of 2" on every page | 2 |
| `12_pdf_mixed_fonts.pdf` | 24pt bold centered title, 16pt heading, one line mixing normal/bold/italic/underline/bold-italic-underline/8pt/14pt runs, right-aligned 10pt, centered italic, justified, 7pt grey | 1 |

## Helpers (outside this folder)

- `.agents/tasks/conversion-formatting/render/render_pages.py <pdf> <abs_out_dir> [dpi]` renders every page to `<stem>_pNNN.png` with pdfplumber; `--count <pdf>` prints page count.
- `.agents/tasks/conversion-formatting/render/compare_pdf.py <pdf> [--brief]` prints page count, page sizes, per-page word count (flags blank pages) and per-page text.
