#!/usr/bin/env python3
"""
Probe the SOURCE pdf to prove whether the 'sIfu pnpoot' interleaving is a
source-PDF defect or a code artifact in our extraction.

We extract words from the region of page 2 (the PART-I continuation table)
using pdfplumber in three ways and compare.
"""
import sys
import pdfplumber

pdf_path = r"C:\Users\DELL\Downloads\draftofincomeaffidavitinmaintenancecase.pdf"

with pdfplumber.open(pdf_path) as pdf:
    # The '13. support yourself' cell is on the 2nd physical page region.
    # Scan the first 3 pages for the word 'support' / 'claimed'.
    for pno in range(min(3, len(pdf.pages))):
        page = pdf.pages[pno]
        words = page.extract_words(x_tolerance=2, y_tolerance=3,
                                   keep_blank_chars=False, use_text_flow=True)
        joined = " ".join(w["text"] for w in words)
        if "support" in joined or "claimed" in joined or "sufficient" in joined:
            print(f"\n===== PAGE {pno} : use_text_flow=True =====")
            # Print words with their coordinates near 'sufficient income'
            for w in words:
                if any(k in w["text"] for k in
                       ("suffic", "income", "support", "yourself", "claimed", "If")):
                    print(f"  text={w['text']!r:30} x0={w['x0']:.1f} x1={w['x1']:.1f} "
                          f"top={w['top']:.1f} bottom={w['bottom']:.1f}")

            print(f"\n----- PAGE {pno} : use_text_flow=False -----")
            words2 = page.extract_words(x_tolerance=2, y_tolerance=3,
                                        keep_blank_chars=False, use_text_flow=False)
            for w in words2:
                if any(k in w["text"] for k in
                       ("suffic", "income", "support", "yourself", "claimed", "If")):
                    print(f"  text={w['text']!r:30} x0={w['x0']:.1f} x1={w['x1']:.1f} "
                          f"top={w['top']:.1f} bottom={w['bottom']:.1f}")
            break
