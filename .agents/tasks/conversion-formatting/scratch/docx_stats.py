import sys, zipfile, re, glob, os
d = sys.argv[1]
for f in sorted(glob.glob(os.path.join(d, '*.docx'))):
    x = zipfile.ZipFile(f).read('word/document.xml').decode('utf8')
    paras = re.findall(r'<w:p>.*?</w:p>|<w:p/>', x, flags=re.S)
    empty = [p for p in paras if '<w:t' not in p and 'w:br' not in p]
    pb = x.count('w:type="page"')
    tbl = x.count('<w:tbl>')
    rows = x.count('<w:tr>')
    print(f'{os.path.basename(f)}: paras={len(paras)} emptyParas={len(empty)} pageBreaks={pb} tables={tbl} rows={rows} bold={x.count("<w:b/>")} italic={x.count("<w:i/>")} underline={x.count("<w:u ")} spacingBefore={x.count("w:before=")} jc_center={x.count("w:jc w:val=\"center\"")} ind={x.count("<w:ind")} sectPr={x.count("<w:sectPr")} gridSpan={x.count("gridSpan")}')
