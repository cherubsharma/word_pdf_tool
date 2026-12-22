"""Render PDF pages to PNG (pdfplumber) and report page count.

Usage:
  python render_pages.py <pdf> <abs_out_dir> [resolution=60]
  python render_pages.py --count <pdf>
Output files: <out_dir>/<pdfstem>_p001.png ...
"""
import os
import sys

import pdfplumber


def page_count(pdf_path):
    with pdfplumber.open(pdf_path) as pdf:
        return len(pdf.pages)


def render(pdf_path, out_dir, resolution=60):
    os.makedirs(out_dir, exist_ok=True)
    stem = os.path.splitext(os.path.basename(pdf_path))[0]
    outs = []
    with pdfplumber.open(pdf_path) as pdf:
        for i, page in enumerate(pdf.pages, 1):
            out = os.path.join(out_dir, f"{stem}_p{i:03d}.png")
            page.to_image(resolution=resolution).save(out)
            outs.append(out)
    return outs


if __name__ == "__main__":
    if len(sys.argv) >= 3 and sys.argv[1] == "--count":
        print(page_count(sys.argv[2]))
    elif len(sys.argv) >= 3:
        res = int(sys.argv[3]) if len(sys.argv) > 3 else 60
        files = render(sys.argv[1], sys.argv[2], res)
        print(f"{len(files)} pages rendered to {sys.argv[2]}")
    else:
        print(__doc__)
        sys.exit(1)
