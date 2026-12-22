import sys, zipfile, re
z = zipfile.ZipFile(sys.argv[1])
d = z.read("word/document.xml").decode("utf8")
print(re.findall(r"<w:sectPr>.*?</w:sectPr>", d))
for n in z.namelist():
    if "header" in n or "footer" in n:
        print(n, z.read(n).decode("utf8")[:1500])
paras = re.findall(r"<w:p>.*?</w:p>", d)
for p in paras[: int(sys.argv[2]) if len(sys.argv) > 2 else 6]:
    print(re.sub(r"<w:rPr>.*?</w:rPr>", "", p)[:700])
    print("--")
