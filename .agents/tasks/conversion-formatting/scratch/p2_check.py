import glob, os, sys
sys.path.insert(0, r"c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/render")
import pdfplumber
from render_pages import render

base = r"c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/p2"
for f in sorted(glob.glob(base + "/pdf/*.pdf")):
    with pdfplumber.open(f) as pdf:
        info = []
        for p in pdf.pages:
            ws = p.extract_words()
            x0 = min((w["x0"] for w in ws), default=None)
            info.append((round(p.width), round(p.height), len(ws), None if x0 is None else round(x0)))
    print(os.path.basename(f), len(info), info)
    render(f, base + "/png", 60)
