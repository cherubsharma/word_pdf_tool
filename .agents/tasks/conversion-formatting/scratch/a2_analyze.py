import sys, os, glob, subprocess
S = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch'
sys.path.insert(0, 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/render')
import pdfplumber
from render_pages import render

orig = {}
for f in glob.glob('c:/xampp/htdocs/word-pdf-tool/tests/Fixtures/conversion/pdf/*.pdf'):
    orig[os.path.splitext(os.path.basename(f))[0]] = f
for f in ['C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf', 'C:/Users/DELL/Downloads/Annexure_VI_Filled_Draft_Cherub_Sharma.pdf']:
    orig[os.path.splitext(os.path.basename(f))[0]] = f

for stem, f in sorted(orig.items()):
    rt = f'{S}/a2/rt/{stem}.pdf'
    with pdfplumber.open(f) as a, pdfplumber.open(rt) as b:
        wa = [len((p.extract_text() or '').split()) for p in a.pages]
        wb = [len((p.extract_text() or '').split()) for p in b.pages]
        print(f'== {stem}: orig pages={len(wa)} size={round(a.pages[0].width)}x{round(a.pages[0].height)} words={sum(wa)} | converted pages={len(wb)} size={round(b.pages[0].width)}x{round(b.pages[0].height)} words={sum(wb)}')
        print('  orig  words/page:', wa)
        print('  conv  words/page:', wb)
    od = f'{S}/a2/png_orig'
    cd = f'{S}/a2/png_conv'
    if stem.startswith('draftof'):
        res = 40
    else:
        res = 60
    render(f, od, res)
    render(rt, cd, res)
