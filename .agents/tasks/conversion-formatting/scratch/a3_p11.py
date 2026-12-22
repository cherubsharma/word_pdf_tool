import pdfplumber, sys
S = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch'
for tag, f in [('ORIG', 'C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf'), ('CONV', S + '/a2/rt/draftofincomeaffidavitinmaintenancecase.pdf')]:
    with pdfplumber.open(f) as pdf:
        for pn in (2, 11):
            p = pdf.pages[pn - 1]
            ts = p.find_tables()
            print(tag, 'page', pn, 'tables', [(round(t.bbox[0]), round(t.bbox[1]), round(t.bbox[2]), round(t.bbox[3]), len(t.rows), max(len(r.cells) for r in t.rows)) for t in ts])
            words = p.extract_words()
            print('  x range', min(w['x0'] for w in words), max(w['x1'] for w in words), 'bottom', max(w['bottom'] for w in words))
            print('  fonts', sorted(set(c['fontname'].split('+')[-1] + ':' + str(round(c['size'], 1)) for c in p.chars))[:8])
            print('  text:', (p.extract_text() or '')[:400].replace('\n', ' | '))
