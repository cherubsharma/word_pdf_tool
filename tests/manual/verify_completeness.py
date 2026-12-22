#!/usr/bin/env python3
"""
Content-completeness check: compares the set of alphabetic 'words' in the
source PDF against the generated DOCX to detect lost/duplicated content,
and counts how many table cells contain scrambled (interleaved) text.
"""
import sys, zipfile, re
import pdfplumber

pdf_path  = sys.argv[1]
docx_path = sys.argv[2]

# --- PDF text (via pdfplumber, table-aware) ---
pdf_words = []
with pdfplumber.open(pdf_path) as pdf:
    npages = len(pdf.pages)
    for page in pdf.pages:
        txt = page.extract_text(x_tolerance=2, y_tolerance=3) or ""
        pdf_words += re.findall(r"[A-Za-z0-9]+", txt)

# --- DOCX text ---
with zipfile.ZipFile(docx_path) as z:
    xml = z.read("word/document.xml").decode("utf-8")
docx_text = re.sub(r"<[^>]+>", " ", xml)
docx_words = re.findall(r"[A-Za-z0-9]+", docx_text)

print(f"Source PDF pages:     {npages}")
print(f"PDF alnum tokens:     {len(pdf_words)}")
print(f"DOCX alnum tokens:    {len(docx_words)}")

# Character-count comparison (scramble preserves characters, just reorders)
pdf_chars  = sorted("".join(pdf_words).lower())
docx_chars = sorted("".join(docx_words).lower())
print(f"PDF total chars:      {len(pdf_chars)}")
print(f"DOCX total chars:     {len(docx_chars)}")
ratio = len(docx_chars) / max(len(pdf_chars), 1)
print(f"Char preservation:    {ratio*100:.1f}%  (100% = no loss/dup)")

# Detect scrambled cells heuristically: a 'word' with mixed case in the middle
# e.g. 'sIfu', 'mWahienttheenra' — uppercase letter appearing after position 0
def looks_scrambled(w):
    if len(w) < 4:
        return False
    # uppercase after first char, surrounded by lowercase → interleaved
    return bool(re.search(r"[a-z][A-Z][a-z]", w))

scrambled = [w for w in docx_words if looks_scrambled(w)]
print(f"\nScrambled tokens:     {len(scrambled)} of {len(docx_words)} "
      f"({len(scrambled)/max(len(docx_words),1)*100:.1f}%)")
if scrambled:
    print("  examples:", scrambled[:12])
