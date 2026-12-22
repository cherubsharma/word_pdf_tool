import sys, importlib.util, pdfplumber
spec = importlib.util.spec_from_file_location("p2d", "c:/xampp/htdocs/word-pdf-tool/scripts/pdf_to_docx.py")
m = importlib.util.module_from_spec(spec); spec.loader.exec_module(m)
with pdfplumber.open("C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf") as pdf:
    pg = m.analyze_page(pdf.pages[6])
    for t in pg["tables"]:
        for c in t["cells"]:
            for p in c["paras"]:
                if c["box"][0] > 150 and c["box"][1] < 100:
                    print("cell box", [round(v, 1) for v in c["box"]], "mar", t["mar"], "L,R", round(p["L"], 1), round(p["R"], 1), p["align"])
                    for l in p["lines"]:
                        print(round(l["x0"], 1), round(l["x1"], 1), round(l["baseline"], 1), l["size"], l["bold"],
                              " ".join(f'{w["text"]}[{w["size"]:.0f}{"b" if w["bold"] else ""}]' for w in l["words"]))
