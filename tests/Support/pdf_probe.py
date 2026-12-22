"""Test helper: dump pdfplumber words of a PDF as JSON (pdfplumber only).

Usage:
    python pdf_probe.py <pdf>            -> {"pages": [{"width", "height", "words": [...]}]}
    python pdf_probe.py --naive <pdf>    -> {"pages": ["<page.extract_text()>", ...]}

Words use extract_words(x_tolerance=2, y_tolerance=3, use_text_flow=True), the
same tolerances as scripts/pdf_to_docx.py. The --naive mode uses the plain
extract_text() (no text flow), which zippers two vertically-close lines; the
text-corruption regression test uses it to prove its fixture reproduces the bug.
"""
import json
import sys

try:
    import pdfplumber
except ImportError:
    print("pdfplumber is not installed", file=sys.stderr)
    sys.exit(1)


def main(argv):
    naive = len(argv) >= 2 and argv[1] == "--naive"
    args = argv[2:] if naive else argv[1:]
    if len(args) != 1:
        print("usage: pdf_probe.py [--naive] <pdf>", file=sys.stderr)
        return 1
    out = {"pages": []}
    with pdfplumber.open(args[0]) as pdf:
        for page in pdf.pages:
            if naive:
                out["pages"].append(page.extract_text() or "")
                continue
            words = page.extract_words(x_tolerance=2, y_tolerance=3, use_text_flow=True)
            out["pages"].append({
                "width": float(page.width),
                "height": float(page.height),
                "words": [{"text": w["text"], "x0": float(w["x0"]), "x1": float(w["x1"]),
                           "top": float(w["top"]), "bottom": float(w["bottom"])} for w in words],
            })
    sys.stdout.write(json.dumps(out))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main(sys.argv))
    except Exception as exc:  # report and fail, the PHP side checks the exit code
        print(f"pdf_probe failed: {exc}", file=sys.stderr)
        sys.exit(1)
