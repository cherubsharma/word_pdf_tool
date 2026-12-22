"""p3_verify.py <src.pdf> <out.docx> [<roundtrip.pdf>] [<png_dir>]
Text check: non-whitespace chars of source words (pdfplumber, use_text_flow)
vs DOCX text (body + header/footer once per page with field values)."""
import re, sys, zipfile, os
from collections import Counter
import xml.etree.ElementTree as ET
import pdfplumber

W = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"

def src_text(path):
    with pdfplumber.open(path) as pdf:
        pages = [" ".join(w["text"] for w in p.extract_words(x_tolerance=2, y_tolerance=3, use_text_flow=True)) for p in pdf.pages]
    return pages

def part_text(xml, page=None, npages=None):
    root = ET.fromstring(xml)
    out = []
    def walk(el):
        if el.tag == W + "fldSimple":
            instr = el.get(W + "instr", "")
            if page is not None and "NUMPAGES" in instr:
                out.append(str(npages)); return
            if page is not None and "PAGE" in instr:
                out.append(str(page)); return
        if el.tag == W + "t":
            out.append(el.text or "")
        if el.tag == W + "p":
            out.append(" ")
        for c in el:
            walk(c)
    walk(root)
    return "".join(out)

def nows(s):
    return Counter(ch for ch in s if not ch.isspace())

def main():
    src, docx = sys.argv[1], sys.argv[2]
    rt = sys.argv[3] if len(sys.argv) > 3 else None
    pages = src_text(src)
    n = len(pages)
    z = zipfile.ZipFile(docx)
    doc = z.read("word/document.xml").decode("utf8")
    body = part_text(doc)
    hf = ""
    names = z.namelist()
    for kind in ("header", "footer"):
        if f"word/{kind}1.xml" in names:
            for p in range(1, n + 1):
                nm = f"word/{kind}2.xml" if p == 1 and f"word/{kind}2.xml" in names else f"word/{kind}1.xml"
                hf += " " + part_text(z.read(nm).decode("utf8"), p, n)
    a, b = nows(" ".join(pages)), nows(body + hf)
    print(f"source pages={n} chars={sum(a.values())} docx chars={sum(b.values())}")
    print("TEXT_EQUAL" if a == b else f"TEXT_DIFF missing={dict(a - b)} extra={dict(b - a)}")
    stoks = " ".join(pages).split()
    dtoks = (body + hf).split()
    print(f"tokens src={len(stoks)} docx={len(dtoks)} multiset_equal={Counter(stoks) == Counter(dtoks)}")
    if Counter(stoks) != Counter(dtoks):
        print("  tok missing:", list((Counter(stoks) - Counter(dtoks)).items())[:15])
        print("  tok extra:", list((Counter(dtoks) - Counter(stoks)).items())[:15])
    print("paragraphs:", doc.count("<w:p>"), "tables:", doc.count("<w:tbl>"),
          "pageBreakBefore:", doc.count("pageBreakBefore"), "br page:", doc.count('w:type="page"'),
          "cols:", re.findall(r'w:cols w:num="(\d+)"', doc), "hdr/ftr:", [x for x in names if "header" in x or "footer" in x])
    if rt and os.path.exists(rt):
        with pdfplumber.open(rt) as pdf:
            rtp = [" ".join(w["text"] for w in p.extract_words(x_tolerance=2, y_tolerance=3, use_text_flow=True)) for p in pdf.pages]
            sizes = [(round(p.width), round(p.height)) for p in pdf.pages]
        with pdfplumber.open(src) as pdf:
            ssz = [(round(p.width), round(p.height)) for p in pdf.pages]
        print(f"roundtrip pages={len(rtp)} (source {n}) sizes_equal={sizes == ssz}")
        print("  words/page src:", [len(p.split()) for p in pages])
        print("  words/page rt :", [len(p.split()) for p in rtp])
        ra = nows(" ".join(rtp))
        print("  RT_TEXT_EQUAL" if ra == a else f"  RT_TEXT_DIFF missing={dict(a - ra)} extra={dict(ra - a)}")
        if len(sys.argv) > 4:
            d = sys.argv[4]; os.makedirs(d, exist_ok=True)
            stem = os.path.splitext(os.path.basename(src))[0]
            for path, tag in ((src, "orig"), (rt, "conv")):
                with pdfplumber.open(path) as pdf:
                    for i, p in enumerate(pdf.pages, 1):
                        p.to_image(resolution=50).save(os.path.join(d, f"{stem}_{tag}_p{i:03d}.png"))

main()
