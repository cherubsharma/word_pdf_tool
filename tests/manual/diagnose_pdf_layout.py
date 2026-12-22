#!/usr/bin/env python3
"""
Diagnostic script: analyses a PDF page-by-page and reports the raw layout
data that the converter sees — spans, gaps, alignment centroids, font sizes.
Run:  python tests/manual/diagnose_pdf_layout.py <pdf_path>
"""
import sys
from pathlib import Path
from collections import Counter

try:
    import pymupdf as fitz
except ImportError:
    import fitz

pdf_path = Path(sys.argv[1] if len(sys.argv) > 1 else
    r"C:\Users\DELL\Downloads\Annexure_VI_Filled_Draft_Cherub_Sharma.pdf")

doc = fitz.open(str(pdf_path))
print(f"PDF: {pdf_path.name}")
print(f"Pages: {len(doc)}\n")

for page_num in range(len(doc)):
    page = doc[page_num]
    r    = page.rect
    pw, ph = r.width, r.height
    print(f"{'='*60}")
    print(f"Page {page_num+1}  size={pw:.1f}×{ph:.1f}pt  "
          f"({pw/72*2.54:.1f}×{ph/72*2.54:.1f}cm)")
    print(f"{'='*60}")

    # --- Extract all spans ---
    spans = []
    for block in page.get_text("dict", flags=fitz.TEXT_PRESERVE_WHITESPACE)["blocks"]:
        if block.get("type") != 0:
            continue
        for line in block.get("lines", []):
            for span in line.get("spans", []):
                t = span.get("text", "").strip()
                if not t:
                    continue
                b = span["bbox"]
                fl = span.get("flags", 0)
                spans.append({
                    "text": t,
                    "x0": b[0], "y0": b[1], "x1": b[2], "y1": b[3],
                    "size": round(span.get("size", 11), 1),
                    "bold": bool(fl & (1 << 4)),
                    "italic": bool(fl & (1 << 1)),
                })
    spans.sort(key=lambda s: (round(s["y0"] / 3), s["x0"]))

    # --- Group into visual lines ---
    LINE_Y_SNAP = 3
    lines, cur = [], [spans[0]] if spans else []
    for s in spans[1:]:
        p = cur[-1]
        if abs(s["y0"] - p["y0"]) <= LINE_Y_SNAP or abs(s["y1"] - p["y1"]) <= LINE_Y_SNAP:
            cur.append(s)
        else:
            lines.append(sorted(cur, key=lambda x: x["x0"]))
            cur = [s]
    if cur:
        lines.append(sorted(cur, key=lambda x: x["x0"]))

    if not lines:
        print("  (no text)\n")
        continue

    # --- Line heights and gaps ---
    heights = [max(s["y1"] for s in l) - min(s["y0"] for s in l) for l in lines]
    avg_h   = sum(heights)/len(heights) if heights else 12

    # --- Page geometry ---
    left_xs  = [min(s["x0"] for s in l) for l in lines]
    page_left = min(left_xs) if left_xs else 56.7

    print(f"  Lines: {len(lines)}  |  avg line-height: {avg_h:.1f}pt  |  "
          f"page_left: {page_left:.1f}pt  |  para_gap_threshold: {avg_h*1.4:.1f}pt\n")

    # --- Print each line with diagnostics ---
    prev_y1 = None
    for li, line in enumerate(lines):
        y0  = min(s["y0"] for s in line)
        y1  = max(s["y1"] for s in line)
        x0  = min(s["x0"] for s in line)
        x1  = max(s["x1"] for s in line)
        cx  = (x0 + x1) / 2
        gap = (y0 - prev_y1) if prev_y1 is not None else 0.0
        prev_y1 = y1

        text = " ".join(s["text"] for s in line)
        sizes = [s["size"] for s in line]
        dom_sz = max(set(sizes), key=sizes.count)
        all_bold = all(s["bold"] for s in line)

        # Alignment
        if abs(cx - pw / 2) < 40:
            align = "CENTER"
        elif x1 > pw * 0.75 and x0 > pw * 0.5:
            align = "RIGHT"
        else:
            align = "left"

        # Indent relative to page_left
        indent = x0 - page_left

        # Paragraph break?
        is_para_break = gap > avg_h * 1.4 and prev_y1 is not None

        gap_marker = f" ↑GAP={gap:.1f}" if is_para_break else (f" gap={gap:.1f}" if gap > 2 else "")
        bold_marker = " BOLD" if all_bold else ""
        indent_marker = f" ind={indent:.0f}pt" if indent > 10 else ""
        align_marker  = f" [{align}]" if align != "left" else ""

        preview = text[:70] + ("…" if len(text) > 70 else "")
        print(f"  L{li:02d} y={y0:.0f}-{y1:.0f} x={x0:.0f}-{x1:.0f} "
              f"sz={dom_sz}{bold_marker}{align_marker}{indent_marker}{gap_marker}  "
              f"│ {preview}")

    print()

doc.close()
print("Diagnostic complete.")
