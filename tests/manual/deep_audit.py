#!/usr/bin/env python3
"""
Deep audit: shows every span with its raw PDF coordinates, then shows what
the current grouping logic does to them step-by-step.
Run: python tests/manual/deep_audit.py <pdf_path>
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

for page_num in range(min(len(doc), 3)):  # audit first 3 pages
    page = doc[page_num]
    pw, ph = page.rect.width, page.rect.height

    print(f"\n{'='*70}")
    print(f"PAGE {page_num+1}  ({pw:.1f} x {ph:.1f} pt)")
    print(f"{'='*70}")

    # ── Raw blocks from PyMuPDF ──────────────────────────────────────────────
    raw_blocks = page.get_text("dict", flags=fitz.TEXT_PRESERVE_WHITESPACE)["blocks"]
    print(f"\n[A] RAW PYMUPDF BLOCKS ({len(raw_blocks)} total):")
    for bi, blk in enumerate(raw_blocks):
        btype = blk.get("type", "?")
        if btype != 0:
            print(f"  Block {bi}: type={btype} (non-text, skipped)")
            continue
        lines_in_block = blk.get("lines", [])
        print(f"  Block {bi}: {len(lines_in_block)} lines, bbox={[round(v,1) for v in blk['bbox']]}")
        for li, line in enumerate(lines_in_block[:4]):
            spans = line.get("spans", [])
            all_text = " ".join(s.get("text","").strip() for s in spans if s.get("text","").strip())
            if all_text:
                b = line.get("bbox", [0,0,0,0])
                print(f"    line {li}: y={b[1]:.0f}-{b[3]:.0f} x={b[0]:.0f}-{b[2]:.0f}  |  {all_text[:60]}")
        if len(lines_in_block) > 4:
            print(f"    ... ({len(lines_in_block)} lines total)")

    # ── After span extraction (the flatten step) ─────────────────────────────
    spans = []
    for blk in raw_blocks:
        if blk.get("type") != 0:
            continue
        for line in blk.get("lines", []):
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
                    "block": id(blk),
                })

    print(f"\n[B] AFTER SPAN FLATTEN: {len(spans)} spans")

    # Sort order
    spans.sort(key=lambda s: (round(s["y0"] / 3), s["x0"]))
    print("   (sorted by Y/3-bucket then X)")

    # ── LINE GROUPING (current logic) ────────────────────────────────────────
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

    print(f"\n[C] AFTER LINE GROUPING: {len(lines)} lines")
    avg_h = sum(max(s["y1"] for s in l) - min(s["y0"] for s in l) for l in lines) / max(len(lines),1)
    para_gap = avg_h * 1.4
    print(f"   avg_line_height={avg_h:.1f}pt  para_gap_threshold={para_gap:.1f}pt")

    # Detect page left margin
    all_x0 = [min(s["x0"] for s in l) for l in lines]
    page_left = min(all_x0) if all_x0 else 56.7

    print(f"   page_left={page_left:.1f}pt  page_width={pw:.1f}pt  centre={pw/2:.1f}pt")

    print(f"\n[D] LINE-BY-LINE ANALYSIS:")
    prev_y1 = None
    for li, line in enumerate(lines):
        y0 = min(s["y0"] for s in line)
        y1 = max(s["y1"] for s in line)
        x0 = min(s["x0"] for s in line)
        x1 = max(s["x1"] for s in line)
        cx = (x0 + x1) / 2
        gap = (y0 - prev_y1) if prev_y1 is not None else 0
        prev_y1 = y1

        text = " ".join(s["text"] for s in line)

        # Current alignment logic
        CENTRE_TOL = 40
        if abs(cx - pw / 2) < CENTRE_TOL:
            align = "CENTER"
        elif x1 > pw * 0.75 and x0 > pw * 0.5:
            align = "RIGHT"
        else:
            align = "left"

        indent_pt = x0 - page_left
        indent_tw = int(indent_pt * 20)

        gap_flag = "  *** PARA_GAP ***" if gap > para_gap else ""
        align_flag = f"  [{align}]" if align != "left" else ""
        ind_flag = f"  ind={indent_tw}tw" if indent_tw > 100 else ""

        print(f"  L{li:02d} y={y0:.0f} x={x0:.0f}-{x1:.0f} cx={cx:.0f}"
              f" gap={gap:.1f}{gap_flag}{align_flag}{ind_flag}")
        print(f"       '{text[:70]}'")

    # ── TABLE DETECTION ──────────────────────────────────────────────────────
    TABLE_COL_SNAP = 8
    TABLE_MIN_COLS = 2
    TABLE_MIN_ROWS = 2

    def snap(x): return round(x / TABLE_COL_SNAP) * TABLE_COL_SNAP
    all_x_count = Counter()
    for line in lines:
        seen = set()
        for s in line:
            sx = snap(s["x0"])
            if sx not in seen:
                all_x_count[sx] += 1
                seen.add(sx)

    min_hit = max(TABLE_MIN_ROWS, int(len(lines) * 0.35))
    col_xs = sorted(x for x, cnt in all_x_count.items() if cnt >= min_hit)

    merged = []
    for cx in col_xs:
        if merged and cx - merged[-1] < TABLE_COL_SNAP * 2:
            merged[-1] = (merged[-1] + cx) // 2
        else:
            merged.append(cx)

    print(f"\n[E] TABLE COLUMN DETECTION:")
    print(f"   x0 counts (top 10): {dict(list(sorted(all_x_count.items(), key=lambda i:-i[1])[:10]))}")
    print(f"   min_hit threshold: {min_hit}")
    print(f"   raw col_xs: {col_xs}")
    print(f"   merged cols: {merged}")
    if len(merged) >= TABLE_MIN_COLS:
        print(f"   → TABLE DETECTED with {len(merged)} columns")
    else:
        print(f"   → no table detected (need {TABLE_MIN_COLS} cols, have {len(merged)})")

doc.close()
