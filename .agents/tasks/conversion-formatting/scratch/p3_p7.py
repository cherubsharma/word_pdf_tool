import pdfplumber
with pdfplumber.open("C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf") as pdf:
    p = pdf.pages[6]
    print("page", p.width, p.height, "bbox", p.bbox, "mediabox", p.mediabox, "cropbox", p.cropbox)
    for t in p.find_tables({"vertical_strategy": "lines", "horizontal_strategy": "lines", "snap_tolerance": 3, "join_tolerance": 3}):
        print("table", t.bbox)
    for w in p.extract_words(use_text_flow=True):
        if w["top"] > 700:
            print(round(w["x0"], 1), round(w["top"], 1), round(w["bottom"], 1), w["text"])
    p8 = pdf.pages[7]
    ws = p8.extract_words(use_text_flow=True)
    print("p8 first:", [(round(w["top"]), w["text"]) for w in ws[:12]])
