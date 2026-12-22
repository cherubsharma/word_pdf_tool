import sys, zipfile, re
d = zipfile.ZipFile(sys.argv[1]).read("word/document.xml").decode("utf8")
d = re.sub(r"<w:rPr>.*?</w:rPr>", "", d)
for p in re.findall(r"<w:p>.*?</w:p>", d):
    if sys.argv[2] in p:
        print(p[:1500])
