import sys
print(sys.version, sys.executable)
try:
    import pdfplumber
    print("pdfplumber", pdfplumber.__version__)
    p = pdfplumber.open(r"C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf")
    print("pages", len(p.pages))
    try:
        im = p.pages[0].to_image(resolution=60)
        im.save(r"c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/probe.png")
        print("to_image OK")
    except Exception as e:
        print("to_image FAIL", repr(e))
except Exception as e:
    print("pdfplumber FAIL", repr(e))
for m in ("fitz", "pypdfium2", "docx", "lxml"):
    if m in ("docx", "lxml"):
        print(m, "skipped (unsafe)")
        continue
    try:
        __import__(m); print(m, "OK")
    except Exception as e:
        print(m, "missing")
