"""Verify fixtures: converts each DOCX with LibreOffice into a temp dir, opens every PDF with pdfplumber.

Usage: python verify_fixtures.py
"""
import glob
import os
import shutil
import subprocess
import tempfile

import pdfplumber

_print = print


def print(*a):  # flush each line so redirected logs show progress
    _print(*a, flush=True)

HERE = os.path.dirname(os.path.abspath(__file__))
SOFFICE = r"C:\Program Files\LibreOffice\program\soffice.exe"


def pages(path):
    with pdfplumber.open(path) as pdf:
        return [(p.extract_text() or "").strip() for p in pdf.pages]


tmp = tempfile.mkdtemp()
profile = "file:///" + os.path.join(tmp, "profile").replace("\\", "/")
ok = True
for d in ("word", "pdf_sources"):
    for f in sorted(glob.glob(os.path.join(HERE, d, "*.docx"))):
        try:
            subprocess.run([SOFFICE, f"-env:UserInstallation={profile}", "--headless", "--convert-to", "pdf",
                            "--outdir", tmp, f], stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                           stderr=subprocess.DEVNULL, timeout=180)
        except subprocess.TimeoutExpired:
            pass
        out = os.path.join(tmp, os.path.splitext(os.path.basename(f))[0] + ".pdf")
        if os.path.exists(out):
            pg = pages(out)
            print(f"DOCX {os.path.basename(f)}: converts, {len(pg)} pages, blank pages {[i + 1 for i, t in enumerate(pg) if not t]}")
        else:
            ok = False
            print(f"DOCX {os.path.basename(f)}: FAILED")
for f in sorted(glob.glob(os.path.join(HERE, "pdf", "*.pdf"))):
    pg = pages(f)
    print(f"PDF {os.path.basename(f)}: {len(pg)} pages, words {sum(len(t.split()) for t in pg)}")
    ok = ok and bool(pg)
shutil.rmtree(tmp, ignore_errors=True)
print("ALL OK" if ok else "FAILURES")
