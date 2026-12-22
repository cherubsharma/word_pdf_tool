#!/usr/bin/env python3
"""Check ruling-line table detection across all pages of the affidavit."""
import sys
import pdfplumber

pdf_path = sys.argv[1] if len(sys.argv) > 1 else \
    r"C:\Users\DELL\Downloads\draftofincomeaffidavitinmaintenancecase.pdf"

with pdfplumber.open(pdf_path) as pdf:
    print(f"Total pages: {len(pdf.pages)}")
    for pno, page in enumerate(pdf.pages):
        tbls = page.find_tables()  # default = lines strategy
        # Count words outside tables
        words = page.extract_words(x_tolerance=2, y_tolerance=3)
        n_words = len(words)
        print(f"\nPage {pno+1}: {len(tbls)} table(s), {n_words} words")
        for ti, t in enumerate(tbls):
            data = t.extract()
            ncols = max((len(r) for r in data), default=0)
            print(f"   T{ti}: {len(data)}r x {ncols}c  bbox=({t.bbox[0]:.0f},{t.bbox[1]:.0f},{t.bbox[2]:.0f},{t.bbox[3]:.0f})")
            # Show first 2 rows as sample
            for row in data[:2]:
                cells = [((c or '').replace(chr(10),' '))[:28] for c in row]
                print(f"        {cells}")
