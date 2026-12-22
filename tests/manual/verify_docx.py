#!/usr/bin/env python3
"""
DOCX well-formedness + character-preservation checker for pdf_to_docx.py output.

Usage:
    py tests\\manual\\verify_docx.py <output.docx> <source.pdf>

Checks:
  A. The .docx is a valid OOXML package: PK header + all 6 expected parts.
  B. word/document.xml parses as well-formed XML.
  C. No literal '<w:' substring appears inside any <w:t> run text (no raw tags
     leaked into visible text).
  D. No known interleave signatures appear in the run text.
  E. Serial-number cells (narrow numeric column) read exactly '<n>.' / '<n>'.
  F. Character preservation: source tokens extracted with use_text_flow=True are
     present in the output text (sampled), and the output's total character
     count is within a sane band of the source's (nothing massively dropped or
     duplicated).

Prints PASS/FAIL per check and exits 0 only if all pass.
"""
import sys
import re
import zipfile
import xml.etree.ElementTree as ET

import pdfplumber

W = "{http://schemas.openxmlformats.org/wordprocessingml/2006/main}"

EXPECTED_PARTS = {
    "[Content_Types].xml",
    "_rels/.rels",
    "word/_rels/document.xml.rels",
    "word/document.xml",
    "word/styles.xml",
    "word/settings.xml",
}

INTERLEAVE_SIGNATURES = [
    "sIfu", "pnpoot", "mWahienttheenra", "rMeleamtiobnersh",
    "yhoeuthrseerl", "tyaoyuinr",
]

TABLE_SETTINGS = {
    "vertical_strategy": "lines",
    "horizontal_strategy": "lines",
    "snap_tolerance": 3,
    "join_tolerance": 3,
    "text_x_tolerance": 1,
    "text_y_tolerance": 3,
}


def tag(e):
    return e.tag.split("}", 1)[-1]


def run_texts(root):
    return [t.text or "" for t in root.iter(f"{W}t")]


def source_text_flow(pdf_path):
    chunks = []
    with pdfplumber.open(pdf_path) as pdf:
        for page in pdf.pages:
            words = page.extract_words(x_tolerance=2, y_tolerance=3,
                                       use_text_flow=True)
            chunks.append(" ".join(w["text"] for w in words))
    return "\n".join(chunks)


def main():
    if len(sys.argv) < 3:
        print("usage: verify_docx.py <docx> <source.pdf>")
        sys.exit(2)
    docx_path, pdf_path = sys.argv[1], sys.argv[2]

    results = []

    # A. package
    with open(docx_path, "rb") as fh:
        head = fh.read(2)
    pk_ok = head == b"PK"
    with zipfile.ZipFile(docx_path) as z:
        names = set(z.namelist())
        doc_xml = z.read("word/document.xml").decode("utf-8")
    parts_ok = EXPECTED_PARTS.issubset(names)
    results.append(("A package PK + 6 parts", pk_ok and parts_ok,
                    f"pk={pk_ok} missing={EXPECTED_PARTS - names}"))

    # B. well-formed XML
    try:
        root = ET.fromstring(doc_xml)
        xml_ok = True
        detail = "parsed"
    except ET.ParseError as e:
        root = None
        xml_ok = False
        detail = str(e)
    results.append(("B document.xml well-formed", xml_ok, detail))

    if root is None:
        _report(results)
        sys.exit(1)

    texts = run_texts(root)
    full = "".join(texts)

    # C. no raw tags inside run text
    bad = [t for t in texts if "<w:" in t]
    results.append(("C no raw <w: in run text", not bad,
                    f"{len(bad)} offending runs"))

    # D. no interleave signatures
    found = [s for s in INTERLEAVE_SIGNATURES if s in full]
    results.append(("D no interleave signatures", not found, f"found={found}"))

    # E. serial cells well-formed
    body = root.find(f"{W}body")
    serial_bad = []
    for tbl in body.iter(f"{W}tbl"):
        rows = tbl.findall(f"{W}tr")
        # gather column 0 body-cell texts
        col0 = []
        for tr in rows:
            tcs = tr.findall(f"{W}tc")
            if tcs:
                col0.append("".join(t.text or "" for t in tcs[0].iter(f"{W}t")))
        body_cells = [c for c in col0[1:] if c.strip()]
        if len(body_cells) < 3:
            continue
        pure = [c for c in body_cells if re.match(r"^\d+\.?$", c.strip())]
        has_tok = [c for c in body_cells if re.search(r"\b\d+\.", c)]
        # Mirror the script's own normalize_serial_column() gate exactly: a
        # column counts as a serial column ONLY when every non-empty body cell
        # contains a serial token AND at least half are pure serials. Any other
        # column (e.g. an expenditure column with a 'TOTAL …' row) is a text
        # column and is not required to be numeric.
        is_serial_col = (len(has_tok) == len(body_cells)
                         and len(pure) >= len(body_cells) * 0.5)
        if is_serial_col:
            for c in body_cells:
                if not re.match(r"^\d+\.?$", c.strip()):
                    serial_bad.append(c)
    results.append(("E serial cells are '<n>.'", not serial_bad,
                    f"bad={serial_bad[:10]}"))

    # F. character preservation
    src = source_text_flow(pdf_path)
    src_norm = re.sub(r"\s+", "", src)
    out_norm = re.sub(r"\s+", "", full)
    ratio = (len(out_norm) / len(src_norm)) if src_norm else 0
    # Sample long source words (document-agnostic): take distinct alphabetic
    # tokens >=6 chars sampled across the source and require them in the output.
    toks = re.findall(r"[A-Za-z]{6,}", src)
    seen, sample = set(), []
    step = max(1, len(toks) // 12)
    for i in range(0, len(toks), step):
        w = toks[i]
        if w.lower() not in seen:
            seen.add(w.lower())
            sample.append(w)
        if len(sample) >= 12:
            break
    missing = [w for w in sample if w not in full and w not in out_norm]
    preservation_ok = (0.9 <= ratio <= 1.15) and not missing
    results.append(("F char preservation", preservation_ok,
                    f"out/src ratio={ratio:.3f} "
                    f"(src={len(src_norm)} out={len(out_norm)}) "
                    f"missing_sampled_tokens={missing}"))

    _report(results)
    sys.exit(0 if all(ok for _, ok, _ in results) else 1)


def _report(results):
    print("\n==== verify_docx results ====")
    for name, ok, detail in results:
        print(f"[{'PASS' if ok else 'FAIL'}] {name}  :: {detail}")


if __name__ == "__main__":
    main()
