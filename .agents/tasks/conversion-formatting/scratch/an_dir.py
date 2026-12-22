import sys, os, glob
sys.path.insert(0, 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/render')
import pdfplumber
from render_pages import render

d = sys.argv[1]
res = int(sys.argv[2]) if len(sys.argv) > 2 else 50
for f in sorted(glob.glob(os.path.join(d, '*.pdf'))):
    with pdfplumber.open(f) as pdf:
        print('==', os.path.basename(f), 'pages', len(pdf.pages))
        for i, p in enumerate(pdf.pages, 1):
            t = p.extract_text() or ''
            ws = p.extract_words()
            if ws:
                print(f'  p{i} {round(p.width)}x{round(p.height)} words={len(t.split())} x0={min(w["x0"] for w in ws):.0f} x1={max(w["x1"] for w in ws):.0f} top={min(w["top"] for w in ws):.0f} bottom={max(w["bottom"] for w in ws):.0f} fonts={sorted(set(c["fontname"].split("+")[-1] for c in p.chars))[:6]}')
            else:
                print(f'  p{i} {round(p.width)}x{round(p.height)} BLANK')
    out = os.path.join(d, 'png')
    render(f, out, res)
