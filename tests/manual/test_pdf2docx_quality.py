#!/usr/bin/env python3
"""
Quality comparison: current LibreOffice method vs pdf2docx.
Run: python tests/manual/test_pdf2docx_quality.py <pdf_path>
"""
import sys
import os
import subprocess
import tempfile
import zipfile
import xml.etree.ElementTree as ET
from pathlib import Path

pdf_path = sys.argv[1] if len(sys.argv) > 1 else \
    r"C:\Users\DELL\Downloads\Annexure_VI_Filled_Draft_Cherub_Sharma.pdf"

if not os.path.exists(pdf_path):
    print(f"PDF not found: {pdf_path}")
    sys.exit(1)

out_dir = Path(tempfile.mkdtemp(prefix="pdf2docx_quality_"))
output_docx = out_dir / "converted.docx"

print(f"=== pdf2docx Quality Test ===")
print(f"Source PDF: {pdf_path} ({os.path.getsize(pdf_path):,} bytes)")
print(f"Output dir: {out_dir}")
print()

# Run pdf2docx conversion
print("--- Converting with pdf2docx ---")
try:
    from pdf2docx import Converter
    cv = Converter(pdf_path)
    cv.convert(str(output_docx), start=0, end=None)
    cv.close()
    print(f"Success. Output: {output_docx} ({os.path.getsize(output_docx):,} bytes)")
except Exception as e:
    print(f"FAILED: {e}")
    sys.exit(1)

# Inspect the output DOCX
print()
print("--- Inspecting output DOCX ---")
ns = {'w': 'http://schemas.openxmlformats.org/wordprocessingml/2006/main'}

with zipfile.ZipFile(output_docx) as z:
    doc_xml = z.read('word/document.xml').decode('utf-8')
    print(f"document.xml size: {len(doc_xml):,} bytes")

root = ET.fromstring(doc_xml)
body = root.find('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}body')

paragraphs = root.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}p')
tables = root.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}tbl')
rows = root.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}tr')
cells = root.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}tc')
runs = root.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}r')

# Count textboxes (the bad sign)
textboxes = root.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}txbx')
# Also check for drawing/inline elements
drawings = root.findall('.//{http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing}inline')
drawings += root.findall('.//{http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing}anchor')

print(f"Paragraphs:   {len(paragraphs)}")
print(f"Tables:       {len(tables)}")
print(f"Table rows:   {len(rows)}")
print(f"Table cells:  {len(cells)}")
print(f"Text runs:    {len(runs)}")
print(f"Text boxes:   {len(textboxes)}  (0 = good; >0 = layout issue)")
print(f"Drawings:     {len(drawings)}")

print()
print("--- First 20 paragraphs ---")
count = 0
for p in paragraphs:
    if count >= 20:
        break
    texts = p.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}t')
    text = ''.join(t.text or '' for t in texts).strip()
    if text:
        print(f"  {text[:100]}")
        count += 1

if tables:
    print()
    print(f"--- Table structure (first {min(3, len(tables))} tables) ---")
    for ti, tbl in enumerate(tables[:3]):
        rows_el = tbl.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}tr')
        print(f"  Table {ti+1}: {len(rows_el)} rows")
        for ri, row in enumerate(rows_el[:4]):
            cells_el = row.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}tc')
            cell_texts = []
            for cell in cells_el:
                texts = cell.findall('.//{http://schemas.openxmlformats.org/wordprocessingml/2006/main}t')
                ct = ''.join(t.text or '' for t in texts).strip()
                cell_texts.append(ct[:20])
            print(f"    Row {ri+1} ({len(cells_el)} cells): {' | '.join(cell_texts)}")
        if len(rows_el) > 4:
            print(f"    ... ({len(rows_el)-4} more rows)")

print()
print("=== VERDICT ===")
if len(textboxes) == 0 and len(tables) > 0:
    print("EXCELLENT: No text boxes, real tables present. This is a proper flowing document.")
elif len(textboxes) == 0:
    print("GOOD: No text boxes. Flowing document without tables (PDF may not have them).")
elif len(textboxes) < 50:
    print(f"FAIR: {len(textboxes)} text boxes. Mostly flowing but some fixed elements.")
else:
    print(f"POOR: {len(textboxes)} text boxes. Document uses fixed-position layout (like LibreOffice).")

print(f"\nOutput saved to: {output_docx}")
