"""Generate conversion fixtures (pure stdlib, no lxml / python-docx).

Usage: python generate_fixtures.py [--no-pdf]
DOCX files are hand-written zip XML. PDFs are made by converting dedicated
DOCX sources with LibreOffice (source DOCX kept in ./pdf_sources).
"""
import os
import subprocess
import sys
import zipfile
from xml.sax.saxutils import escape

HERE = os.path.dirname(os.path.abspath(__file__))
WORD_DIR = os.path.join(HERE, "word")
PDF_SRC = os.path.join(HERE, "pdf_sources")
PDF_DIR = os.path.join(HERE, "pdf")
SOFFICE = r"C:\Program Files\LibreOffice\program\soffice.exe"
NS = ('xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
      'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"')

LOREM = ("The quick brown fox jumps over the lazy dog while the committee reviews the quarterly "
         "figures and agrees that formatting must survive conversion intact. ")


def run(text, b=False, i=False, u=False, sz=None, color=None):
    pr = ""
    if b: pr += "<w:b/>"
    if i: pr += "<w:i/>"
    if u: pr += '<w:u w:val="single"/>'
    if color: pr += f'<w:color w:val="{color}"/>'
    if sz: pr += f'<w:sz w:val="{sz * 2}"/>'
    return f'<w:r><w:rPr>{pr}</w:rPr><w:t xml:space="preserve">{escape(text)}</w:t></w:r>'


def para(text="", jc=None, before=None, after=None, line=None, rule="auto", left=None,
         right=None, first=None, page_break_before=False, runs=None, **rk):
    pr = ""
    if page_break_before: pr += "<w:pageBreakBefore/>"
    sp = ""
    if before is not None: sp += f' w:before="{before}"'
    if after is not None: sp += f' w:after="{after}"'
    if line is not None: sp += f' w:line="{line}" w:lineRule="{rule}"'
    if sp: pr += f"<w:spacing{sp}/>"
    ind = ""
    if left is not None: ind += f' w:left="{left}"'
    if right is not None: ind += f' w:right="{right}"'
    if first is not None: ind += f' w:firstLine="{first}"'
    if ind: pr += f"<w:ind{ind}/>"
    if jc: pr += f'<w:jc w:val="{jc}"/>'
    body = runs if runs is not None else (run(text, **rk) if text else "")
    return f"<w:p><w:pPr>{pr}</w:pPr>{body}</w:p>"


def br_page():
    return '<w:p><w:r><w:br w:type="page"/></w:r></w:p>'


def cell(content, w, span=None, vmerge=None, fill=None):
    pr = f'<w:tcW w:w="{w}" w:type="dxa"/>'
    if span: pr += f'<w:gridSpan w:val="{span}"/>'
    if vmerge == "restart": pr += '<w:vMerge w:val="restart"/>'
    elif vmerge == "cont": pr += "<w:vMerge/>"
    if fill: pr += f'<w:shd w:val="clear" w:color="auto" w:fill="{fill}"/>'
    if not content.startswith("<w:"):
        content = para(content)
    return f"<w:tc><w:tcPr>{pr}</w:tcPr>{content}</w:tc>"


def table(rows, widths, border="single", sz=4, color="000000"):
    b = "".join(f'<w:{s} w:val="{border}" w:sz="{sz}" w:space="0" w:color="{color}"/>'
                for s in ("top", "left", "bottom", "right", "insideH", "insideV"))
    grid = "".join(f'<w:gridCol w:w="{w}"/>' for w in widths)
    trs = "".join(f"<w:tr>{''.join(r)}</w:tr>" for r in rows)
    return (f'<w:tbl><w:tblPr><w:tblW w:w="{sum(widths)}" w:type="dxa"/><w:tblBorders>{b}'
            f'</w:tblBorders><w:tblLayout w:type="fixed"/></w:tblPr><w:tblGrid>{grid}</w:tblGrid>{trs}</w:tbl>')


def sect(w=11906, h=16838, m=1440, landscape=False, cols=1, hf=False):
    orient = ' w:orient="landscape"' if landscape else ""
    if landscape and w < h: w, h = h, w
    refs = ('<w:headerReference w:type="default" r:id="rId10"/>'
            '<w:footerReference w:type="default" r:id="rId11"/>') if hf else ""
    c = f'<w:cols w:num="{cols}" w:space="720"/>' if cols > 1 else ""
    mt, mr, mb, ml = m if isinstance(m, tuple) else (m, m, m, m)
    return (f'<w:sectPr>{refs}<w:pgSz w:w="{w}" w:h="{h}"{orient}/>'
            f'<w:pgMar w:top="{mt}" w:right="{mr}" w:bottom="{mb}" w:left="{ml}" '
            f'w:header="708" w:footer="708" w:gutter="0"/>{c}</w:sectPr>')


def hdr_xml(tag, inner):
    return f'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:{tag} {NS}>{inner}</w:{tag}>'


def page_field():
    return ('<w:r><w:t xml:space="preserve">Page </w:t></w:r>'
            '<w:fldSimple w:instr=" PAGE "><w:r><w:t>1</w:t></w:r></w:fldSimple>'
            '<w:r><w:t xml:space="preserve"> of </w:t></w:r>'
            '<w:fldSimple w:instr=" NUMPAGES "><w:r><w:t>1</w:t></w:r></w:fldSimple>')


def write_docx(path, body, sectpr, header=None, footer=None):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    ct = ('<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
          '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
          '<Default Extension="xml" ContentType="application/xml"/>'
          '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
          '<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>'
          '<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/></Types>')
    rels = ('<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>')
    drels = ('<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
             '<Relationship Id="rId10" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header1.xml"/>'
             '<Relationship Id="rId11" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/></Relationships>')
    doc = (f'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document {NS}><w:body>{body}{sectpr}</w:body></w:document>')
    with zipfile.ZipFile(path, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("[Content_Types].xml", ct)
        z.writestr("_rels/.rels", rels)
        z.writestr("word/document.xml", doc)
        if header is not None:
            z.writestr("word/_rels/document.xml.rels", drels)
            z.writestr("word/header1.xml", hdr_xml("hdr", header))
            z.writestr("word/footer1.xml", hdr_xml("ftr", footer))


def simple_rows(n, widths, header_fill="D9E2F3", prefix="Cell"):
    rows = [[cell(para(f"Col {c + 1}", b=True), w, fill=header_fill) for c, w in enumerate(widths)]]
    for r in range(n):
        rows.append([cell(f"{prefix} {r + 1}.{c + 1}", w) for c, w in enumerate(widths)])
    return rows


# ---------------------------------------------------------------- Word set
def w01():
    body = para("Simple Paragraphs", b=True, sz=18, after=200)
    for k in range(6):
        body += para(f"Paragraph {k + 1}. " + LOREM * 3, after=160)
    write_docx(f"{WORD_DIR}/01_simple_paragraphs.docx", body, sect())


def w02():
    body = para("Line spacing and paragraph formatting", b=True, sz=16)
    specs = [("Single (240)", dict(line=240)), ("1.5 lines (360)", dict(line=360)),
             ("Double (480)", dict(line=480)), ("Custom exact 30pt", dict(line=600, rule="exact")),
             ("At least 20pt", dict(line=400, rule="atLeast"))]
    for name, kw in specs:
        body += para(f"{name}: " + LOREM * 2, after=120, **kw)
    body += para("Space before 24pt / after 24pt. " + LOREM, before=480, after=480)
    body += para("Left indent 1 inch, right indent 0.5 inch. " + LOREM * 2, left=1440, right=720)
    body += para("First line indent 0.5 inch. " + LOREM * 2, first=720)
    for jc in ("left", "center", "right", "both"):
        body += para(f"Alignment {jc}: " + LOREM * 2, jc=jc, after=120)
    write_docx(f"{WORD_DIR}/02_line_spacing_indents_alignment.docx", body, sect())


def w03():
    body = para("Multiple tables", b=True, sz=16, after=120)
    w1 = [3000, 3000, 3000]
    body += table(simple_rows(4, w1), w1) + para("", after=120)
    w2 = [1500, 4500, 2000]
    rows = [[cell("ID", 1500, fill="FFE699"), cell("Description", 4500, fill="FFE699"), cell("Amount", 2000, fill="FFE699")]]
    for r in range(5):
        rows.append([cell(f"{r + 1}", 1500), cell("Item description " + str(r + 1), 4500),
                     cell(para(f"{(r + 1) * 125}.00", jc="right"), 2000, fill="F2F2F2" if r % 2 else None)])
    body += table(rows, w2, sz=12, color="1F4E79") + para("", after=120)
    w3 = [2000, 2000, 5000]
    body += table(simple_rows(3, w3, header_fill="C6E0B4"), w3, border="dashed", sz=8, color="7F7F7F")
    body += para("Text after the tables.", before=200)
    write_docx(f"{WORD_DIR}/03_multiple_tables.docx", body, sect())


def w04():
    body = para("Merged cells and nested table", b=True, sz=16, after=120)
    w = [2250, 2250, 2250, 2250]
    rows = [
        [cell(para("Merged across 4 columns", b=True, jc="center"), 9000, span=4, fill="BDD7EE")],
        [cell("Tall (vMerge)", 2250, vmerge="restart", fill="FCE4D6"), cell("B1", 2250), cell("C1", 2250), cell("D1", 2250)],
        [cell("", 2250, vmerge="cont"), cell("B2", 2250), cell(para("Span 2 cols"), 4500, span=2, fill="E2EFDA")],
        [cell("", 2250, vmerge="cont"), cell("B3", 2250), cell("C3", 2250), cell("D3", 2250)],
    ]
    body += table(rows, w) + para("", after=200)
    inner = table([[cell("n1", 2000), cell("n2", 2000)], [cell("n3", 2000), cell("n4", 2000, fill="FFF2CC")]], [2000, 2000])
    outer = table([[cell("Outer left", 4500), cell("Outer right with nested table:" and para("Outer right with nested table:") + inner + para(""), 4500)]], [4500, 4500])
    body += outer
    write_docx(f"{WORD_DIR}/04_merged_cells_nested_table.docx", body, sect())


def w05():
    header = para("Quarterly Report - Confidential", jc="right", i=True, sz=9)
    footer = f'<w:p><w:pPr><w:jc w:val="center"/></w:pPr>{page_field()}</w:p>'
    body = para("Header, footer and page numbers", b=True, sz=16, after=160)
    for k in range(18):
        body += para(f"Paragraph {k + 1}. " + LOREM * 3, after=160)
    write_docx(f"{WORD_DIR}/05_header_footer_page_numbers.docx", body, sect(hf=True), header, footer)


def w06():
    body = para("Page 1: before the first break", b=True, sz=16) + para(LOREM * 4) + br_page()
    body += para("Page 2: after first break", b=True, sz=16) + para(LOREM * 4) + br_page()
    body += br_page()  # page 3 is intentionally blank
    body += para("Page 4: after the intentionally blank page 3", b=True, sz=16) + para(LOREM * 4)
    body += para("Page 5: pageBreakBefore paragraph", b=True, sz=16, page_break_before=True) + para(LOREM * 2)
    write_docx(f"{WORD_DIR}/06_page_breaks_blank_page.docx", body, sect())


def w07():
    # multi-section: A4 portrait wide margins, Letter narrow margins, A4 landscape
    def sp(sec): return f"<w:p><w:pPr>{sec}</w:pPr></w:p>"
    body = para("Section 1: A4 portrait, margins 1in/2in", b=True, sz=16) + para(LOREM * 6)
    body += sp(sect(11906, 16838, (1440, 2880, 1440, 2880)))
    body += para("Section 2: US Letter portrait, margins 0.5in", b=True, sz=16) + para(LOREM * 8)
    body += sp(sect(12240, 15840, 720))
    body += para("Section 3: A4 landscape, margins 1in", b=True, sz=16) + para(LOREM * 8)
    write_docx(f"{WORD_DIR}/07_margins_page_sizes.docx", body, sect(11906, 16838, 1440, landscape=True))


# ---------------------------------------------------------------- PDF sources
def p08():
    body = para("Annual Review", b=True, sz=20, jc="center", after=240)
    for k in range(8):
        body += para(f"Paragraph {k + 1}. " + LOREM * 3, jc="both", after=160, line=300)
    write_docx(f"{PDF_SRC}/08_pdf_paragraphs.docx", body, sect())


def p09():
    body = para("Complex tables", b=True, sz=16, after=120)
    w = [1800, 1800, 1800, 1800, 1800]
    rows = [[cell(para("Region", b=True), 1800, fill="D9D9D9"), cell(para("Q1-Q4 Sales", b=True, jc="center"), 5400, span=3, fill="D9D9D9"),
             cell(para("Total", b=True), 1800, fill="D9D9D9")]]
    rows.append([cell("North", 1800), cell("100", 1800), cell("120", 1800), cell("130", 1800), cell(para("350", b=True), 1800)])
    rows.append([cell("South", 1800), cell("90", 1800), cell("95", 1800), cell("99", 1800), cell(para("284", b=True), 1800)])
    rows.append([cell(para("Grand total", b=True), 1800, fill="FFF2CC"), cell("", 5400, span=3), cell(para("634", b=True), 1800, fill="FFF2CC")])
    body += table(rows, w, sz=8) + para("", after=200)
    body += table(simple_rows(6, [3000, 3000, 3000], "BDD7EE"), [3000, 3000, 3000], sz=12)
    write_docx(f"{PDF_SRC}/09_pdf_complex_tables.docx", body, sect())


def p10():
    body = para("Two column layout", b=True, sz=16, after=120)
    for k in range(10):
        body += para(f"Column paragraph {k + 1}. " + LOREM * 3, jc="both", after=120)
    write_docx(f"{PDF_SRC}/10_pdf_multicolumn.docx", body, sect(cols=2))


def p11():
    header = para("ACME Corp - Internal Memo", i=True, sz=9)
    footer = f'<w:p><w:pPr><w:jc w:val="right"/></w:pPr>{page_field()}</w:p>'
    body = para("Memo body", b=True, sz=16)
    for k in range(18):
        body += para(f"Paragraph {k + 1}. " + LOREM * 3, after=160)
    write_docx(f"{PDF_SRC}/11_pdf_header_footer.docx", body, sect(hf=True), header, footer)


def p12():
    body = para("Title 24pt bold centered", b=True, sz=24, jc="center", after=200)
    body += para("Heading 16pt left bold", b=True, sz=16)
    body += para("", runs=run("Normal ") + run("bold ", b=True) + run("italic ", i=True) + run("underlined ", u=True)
                 + run("bold-italic-underline", b=True, i=True, u=True) + run(" then 8pt tiny", sz=8) + run(" and 14pt big.", sz=14))
    body += para("Right aligned 10pt: " + LOREM, jc="right", sz=10)
    body += para("Centered 12pt italic: " + LOREM, jc="center", i=True)
    body += para("Justified 11pt: " + LOREM * 3, jc="both")
    body += para("Small print 7pt: " + LOREM * 2, sz=7, color="555555")
    write_docx(f"{PDF_SRC}/12_pdf_mixed_fonts.docx", body, sect())


def convert_all():
    os.makedirs(PDF_DIR, exist_ok=True)
    profile = "file:///" + os.path.join(HERE, "_lo_profile").replace("\\", "/")
    for f in sorted(os.listdir(PDF_SRC)):
        if f.endswith(".docx"):
            subprocess.run([SOFFICE, f"-env:UserInstallation={profile}", "--headless", "--convert-to", "pdf",
                            "--outdir", PDF_DIR, os.path.join(PDF_SRC, f)],
                           stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
                           timeout=180)
    import shutil
    shutil.rmtree(os.path.join(HERE, "_lo_profile"), ignore_errors=True)


if __name__ == "__main__":
    for fn in (w01, w02, w03, w04, w05, w06, w07, p08, p09, p10, p11, p12):
        fn()
    if "--no-pdf" not in sys.argv:
        convert_all()
    print("done")
