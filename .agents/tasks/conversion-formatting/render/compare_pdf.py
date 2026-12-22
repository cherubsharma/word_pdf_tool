"""Print page count, page size, per-page word count and text of a PDF.

Usage: python compare_pdf.py <pdf> [--brief]
"""
import sys

import pdfplumber


def summarize(path):
    with pdfplumber.open(path) as pdf:
        return [(round(p.width), round(p.height), (p.extract_text() or "")) for p in pdf.pages]


if __name__ == "__main__":
    if len(sys.argv) < 2:
        print(__doc__)
        sys.exit(1)
    pages = summarize(sys.argv[1])
    brief = "--brief" in sys.argv
    print(f"pages: {len(pages)}  total words: {sum(len(t.split()) for _, _, t in pages)}")
    for n, (w, h, t) in enumerate(pages, 1):
        print(f"--- page {n} ({w}x{h}pt) words={len(t.split())}{' BLANK' if not t.strip() else ''}")
        if not brief:
            print(t)
