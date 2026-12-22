import sys, zipfile, re
d = zipfile.ZipFile(sys.argv[1]).read("word/document.xml").decode("utf8")
d = re.sub(r"<w:rPr>.*?</w:rPr>", "", d)
i = d.rfind("</w:tbl>")
print(d[i - 2500:i + 3000])
print(re.findall(r"<w:sectPr>.*?</w:sectPr>", d))
