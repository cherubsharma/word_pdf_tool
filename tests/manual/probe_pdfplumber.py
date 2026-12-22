#!/usr/bin/env python3
"""Probe what pdfplumber extracts: words (with spaces), lines, and tables."""
import sys
import pdfplumber

pdf_path = sys.argv[1] if len(sys.argv) > 1 else \
    r"C:\Users\DELL\Downloads\draftofincomeaffidavitinmaintenancecase.pdf"

with pdfplumber.open(pdf_path) as pdf:
    print(f"Pages: {len(pdf.pages)}")
    for pno, page in enumerate(pdf.pages[:2]):
        print(f"\n{'='*70}\nPAGE {pno+1}  ({page.width:.0f} x {page.height:.0f})\n{'='*70}")

        # --- extract_text (reading order, spaces preserved) ---
        print("\n[A] extract_text() first 1200 chars:")
        txt = page.extract_text(x_tolerance=2, y_tolerance=3) or ""
        print(txt[:1200])

        # --- find_tables with default (lines) strategy ---
        print("\n[B] Tables via default (ruling lines):")
        tbls = page.find_tables()
        print(f"   found {len(tbls)} tables")
        for ti, t in enumerate(tbls):
            data = t.extract()
            print(f"   Table {ti}: {len(data)} rows x {len(data[0]) if data else 0} cols")
            for row in data[:4]:
                print(f"      {row}")

        # --- find_tables with text strategy ---
        print("\n[C] Tables via text-alignment strategy:")
        tbls2 = page.find_tables(table_settings={
            "vertical_strategy": "text",
            "horizontal_strategy": "text",
            "min_words_vertical": 2,
            "min_words_horizontal": 1,
        })
        print(f"   found {len(tbls2)} tables")
        for ti, t in enumerate(tbls2[:1]):
            data = t.extract()
            print(f"   Table {ti}: {len(data)} rows")
            for row in data[:6]:
                print(f"      {row}")
