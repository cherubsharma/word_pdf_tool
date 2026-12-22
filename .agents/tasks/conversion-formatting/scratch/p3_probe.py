import sys, pdfplumber
path = sys.argv[1]
pages = [int(x) for x in sys.argv[2].split(",")] if len(sys.argv) > 2 else None
with pdfplumber.open(path) as pdf:
    print("npages", len(pdf.pages))
    for i, p in enumerate(pdf.pages, 1):
        if pages and i not in pages:
            continue
        print(f"=== page {i} {p.width}x{p.height} lines={len(p.lines)} rects={len(p.rects)} curves={len(p.curves)} chars={len(p.chars)}")
        ts = p.find_tables({"vertical_strategy": "lines", "horizontal_strategy": "lines", "snap_tolerance": 3, "join_tolerance": 3})
        for t in ts:
            print("  TABLE", [round(v, 1) for v in t.bbox], "rows", len(t.rows), "cols", [len(r.cells) for r in t.rows][:5])
        ws = p.extract_words(x_tolerance=2, y_tolerance=3, use_text_flow=True, extra_attrs=["fontname", "size"])
        for w in ws[:400]:
            print(f"  {w['x0']:.1f} {w['x1']:.1f} t={w['top']:.1f} b={w['bottom']:.1f} {w['fontname']} {w['size']:.1f} | {w['text']}")
        for r in p.rects[:30]:
            print("  RECT", round(r['x0'],1), round(r['top'],1), round(r['x1'],1), round(r['bottom'],1), r.get('fill'), r.get('non_stroking_color'), r.get('linewidth'))
        for l in p.lines[:30]:
            print("  LINE", round(l['x0'],1), round(l['top'],1), round(l['x1'],1), round(l['bottom'],1), l.get('linewidth'))
