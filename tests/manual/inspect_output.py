#!/usr/bin/env python3
"""Inspect a generated DOCX: count paragraphs/tables, dump text, detect anomalies."""
import sys, zipfile, re
from pathlib import Path

docx = Path(sys.argv[1])
with zipfile.ZipFile(str(docx)) as z:
    names = z.namelist()
    xml = z.read("word/document.xml").decode("utf-8", "replace")

print("=== ZIP ENTRIES ===")
for n in names:
    print(" ", n)

# Count structures
n_tbl = xml.count("<w:tbl>")
n_tr  = xml.count("<w:tr>")
n_tc  = xml.count("<w:tc>")
n_p   = xml.count("<w:p>") + xml.count("<w:p ")
n_br  = xml.count('w:type="page"')
print(f"\n=== COUNTS ===")
print(f"tables={n_tbl} rows={n_tr} cells={n_tc} paragraphs~={n_p} pagebreaks={n_br}")

# Extract all <w:t> text in order
texts = re.findall(r"<w:t[^>]*>(.*?)</w:t>", xml, re.S)
import html as _html
texts = [_html.unescape(t) for t in texts]
full = "".join(texts)
print(f"\n=== TEXT STATS ===")
print(f"text runs={len(texts)}  total chars={len(full)}")

print("\n=== FIRST 60 TEXT RUNS ===")
for i, t in enumerate(texts[:60]):
    print(f"[{i:3}] {t!r}")

print("\n=== FULL TEXT (first 4000 chars) ===")
print(full[:4000])
