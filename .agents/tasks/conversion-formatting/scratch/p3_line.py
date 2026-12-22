import sys, pdfplumber
for path in sys.argv[1:3]:
    with pdfplumber.open(path) as pdf:
        p = pdf.pages[int(sys.argv[3]) if len(sys.argv) > 3 else 0]
        ws = p.extract_words(x_tolerance=2, y_tolerance=3, use_text_flow=True, extra_attrs=["fontname", "size"])
        print("==", path)
        tops = sorted(set(round(w["top"]) for w in ws))[:6]
        for t in tops:
            ln = sorted([w for w in ws if round(w["top"]) == t], key=lambda w: w["x0"])
            print(t, ln[0]["fontname"], ln[0]["size"], " ".join(f"{w['text']}@{w['x0']:.1f}-{w['x1']:.1f}" for w in ln))
