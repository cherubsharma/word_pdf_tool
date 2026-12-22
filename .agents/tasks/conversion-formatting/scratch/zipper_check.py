"""Scratch: prove the zipper regression test fixture fails with use_text_flow=False.
Builds the same PDF as PdfToWordConversionTest, converts it with the real script
and with a scratch copy where extract_words uses use_text_flow=False."""
import os, re, subprocess, sys, zipfile

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.abspath(os.path.join(HERE, "..", "..", "..", ".."))
content = "\n".join([
    "0.5 w",
    "20 220 180 50 re S", "200 220 80 50 re S", "20 170 180 50 re S", "200 170 80 50 re S",
    "BT /F1 9 Tf 25 250 Td (If not, whether you have claimed) Tj ET",
    "BT /F1 9 Tf 25 248.1 Td (support yourself?) Tj ET",
    "BT /F1 9 Tf 210 245 Td (Qty) Tj ET",
    "BT /F1 9 Tf 25 195 Td (Name) Tj ET",
    "BT /F1 9 Tf 210 195 Td (Done) Tj ET",
])
objs = {
    1: "<< /Type /Catalog /Pages 2 0 R >>",
    2: "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
    3: "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] /Contents 4 0 R"
       " /Resources << /Font << /F1 << /Type /Font /Subtype /Type1 /BaseFont /Helvetica >> >> >> >>",
    4: f"<< /Length {len(content)} >>\nstream\n{content}\nendstream",
}
out = "%PDF-1.4\n"; offs = {}
for n, b in objs.items():
    offs[n] = len(out); out += f"{n} 0 obj\n{b}\nendobj\n"
x = len(out)
out += "xref\n0 5\n0000000000 65535 f \n" + "".join("%010d 00000 n \n" % offs[i] for i in range(1, 5))
out += f"trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n{x}\n%%EOF\n"
pdf = os.path.join(HERE, "zipper.pdf")
open(pdf, "w", newline="\n").write(out)

src = open(os.path.join(ROOT, "scripts", "pdf_to_docx.py"), encoding="utf-8").read()
mod = src.replace("keep_blank_chars=False, use_text_flow=True,", "keep_blank_chars=False, use_text_flow=False,")
assert mod != src, "pattern not found"
modpath = os.path.join(HERE, "pdf_to_docx_noflow.py")
open(modpath, "w", encoding="utf-8").write(mod)

for label, script in (("real", os.path.join(ROOT, "scripts", "pdf_to_docx.py")), ("no_text_flow", modpath)):
    docx = os.path.join(HERE, f"zipper_{label}.docx")
    r = subprocess.run([sys.executable, script, pdf, docx], capture_output=True, text=True)
    xml = zipfile.ZipFile(docx).read("word/document.xml").decode("utf-8")
    text = " | ".join("".join(re.findall(r"<w:t[^>]*>([^<]*)</w:t>", p)) for p in re.findall(r"<w:p[ >].*?</w:p>", xml))
    ok = "If not, whether you have claimed" in text and "support yourself?" in text
    print(f"{label}: rc={r.returncode} tbl={xml.count('<w:tbl>')} intact={ok}\n  {text}")
