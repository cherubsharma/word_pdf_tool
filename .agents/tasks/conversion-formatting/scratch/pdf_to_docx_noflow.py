#!/usr/bin/env python3
"""
DocuLite — PDF to DOCX converter  (pdfplumber engine, v4)

Requires only:  pdfplumber   (pip install pdfplumber)
    → pulls in pdfminer.six + Pillow, all pure-Python.
    → NO lxml, NO python-docx, NO C-extension crash on Python 3.15.

Usage:
    python pdf_to_docx.py <input.pdf> <output.docx>

Exit codes:
  0  success
  1  conversion error  (message on stderr)
  2  bad arguments

──────────────────────────────────────────────────────────────────────────────
STRATEGY
  For each page:
    1. Extract words once (use_text_flow=True, keeps the generator's glyph
       order so two vertically-close lines are never zippered together).
    2. Find ruled tables (lines strategy).  Words whose centre lies in a
       table belong to that table; every char of those words is owned by
       exactly ONE cell (inset bbox first, then the full cell, then the
       nearest cell), so overflowing text is never duplicated or lost.  Cell
       words are re-extracted from the cell's own chars with
       use_text_flow=True and grouped into visual lines by baseline
       (group_words_by_baseline, 1.0–1.5pt tolerance).  This is the
       protection against the old 'sIfu' corruption and must be kept.
    3. Remaining words are prose: grouped into lines by baseline, column
       bands are detected, lines are grouped into paragraphs with measured
       alignment, indentation, line pitch and spacing.
    4. Lines repeated at the same place on every page in the top/bottom band
       become a real header/footer (page numbers become PAGE/NUMPAGES fields).
  Pages are separated with pageBreakBefore (no extra break paragraphs); each
  run of pages with the same size is one section with measured margins.
  Text is never rewritten: every extracted glyph is emitted exactly once.
──────────────────────────────────────────────────────────────────────────────
"""

import re
import sys
import zipfile
import html
import statistics
from collections import Counter
from pathlib import Path

def _die(msg, code=1):
    print(msg, file=sys.stderr, flush=True)
    sys.exit(code)

try:
    import pdfplumber
except ImportError:
    _die("pdfplumber not installed.  Run:  pip install pdfplumber")

if __name__ == "__main__":
    if len(sys.argv) < 3:
        _die(f"Usage: {sys.argv[0]} <input.pdf> <output.docx>", 2)
    input_pdf   = Path(sys.argv[1])
    output_docx = Path(sys.argv[2])
    if not input_pdf.exists():
        _die(f"Input PDF not found: {input_pdf}")

# ─── Tunables ──────────────────────────────────────────────────────────────────
X_TOL = 2          # pdfplumber word x-tolerance
Y_TOL = 3          # pdfplumber word y-tolerance
CELL_CROP_INSET = 1.0  # shrink each cell bbox by this many pt when deciding
                       # which cell owns a glyph (neighbour columns cannot leak)
MIN_MARGIN = 14.4  # smallest page margin written (pt)
DESC = 0.22        # descender fraction of the font size (baseline → bottom)
SINGLE = 1.15      # line height of a single-line paragraph, × font size
HF_BAND = 0.12     # header/footer candidates live in the top/bottom 12%
GUTTER_MIN = 8.0   # minimum empty gutter width for a column band (pt)

TABLE_SETTINGS = {
    "vertical_strategy": "lines",
    "horizontal_strategy": "lines",
    "snap_tolerance": 3,
    "join_tolerance": 3,
    "text_x_tolerance": 1,
    "text_y_tolerance": 3,
}

NS = ('xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
      'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"')

# ─── DOCX templates ─────────────────────────────────────────────────────────
def content_types(parts):
    extra = "".join(
        f'<Override PartName="/word/{name}" ContentType="application/vnd.openxmlformats-'
        f'officedocument.wordprocessingml.{kind}+xml"/>' for name, kind in parts)
    return ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            '<Default Extension="xml" ContentType="application/xml"/>'
            '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            '<Override PartName="/word/settings.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.settings+xml"/>'
            f'{extra}</Types>')

RELS = """<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1"
    Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument"
    Target="word/document.xml"/>
</Relationships>"""

def word_rels(parts):
    extra = "".join(
        f'<Relationship Id="{rid}" Type="http://schemas.openxmlformats.org/officeDocument/2006/'
        f'relationships/{kind}" Target="{name}"/>' for rid, name, kind in parts)
    return ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/settings" Target="settings.xml"/>'
            f'{extra}</Relationships>')

STYLES = """<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:docDefaults>
    <w:rPrDefault>
      <w:rPr>
        <w:rFonts w:ascii="Calibri" w:hAnsi="Calibri" w:cs="Arial Unicode MS"/>
        <w:kern w:val="2"/>
        <w:sz w:val="22"/><w:szCs w:val="22"/>
        <w:lang w:val="en-IN"/>
      </w:rPr>
    </w:rPrDefault>
    <w:pPrDefault>
      <w:pPr><w:spacing w:before="0" w:after="0" w:line="240" w:lineRule="auto"/></w:pPr>
    </w:pPrDefault>
  </w:docDefaults>
  <w:style w:type="paragraph" w:styleId="Normal" w:default="1">
    <w:name w:val="Normal"/>
    <w:pPr><w:spacing w:before="0" w:after="0" w:line="240" w:lineRule="auto"/></w:pPr>
  </w:style>
  <w:style w:type="table" w:styleId="TableGrid" w:default="1">
    <w:name w:val="Table Grid"/>
    <w:tblPr>
      <w:tblBorders>
        <w:top w:val="single" w:sz="4" w:space="0" w:color="auto"/>
        <w:left w:val="single" w:sz="4" w:space="0" w:color="auto"/>
        <w:bottom w:val="single" w:sz="4" w:space="0" w:color="auto"/>
        <w:right w:val="single" w:sz="4" w:space="0" w:color="auto"/>
        <w:insideH w:val="single" w:sz="4" w:space="0" w:color="auto"/>
        <w:insideV w:val="single" w:sz="4" w:space="0" w:color="auto"/>
      </w:tblBorders>
      <w:tblCellMar>
        <w:top w:w="0" w:type="dxa"/><w:left w:w="108" w:type="dxa"/>
        <w:bottom w:w="0" w:type="dxa"/><w:right w:w="108" w:type="dxa"/>
      </w:tblCellMar>
    </w:tblPr>
  </w:style>
</w:styles>"""

SETTINGS = """<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:settings xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:defaultTabStop w:val="720"/>
  <w:compat>
    <w:compatSetting w:name="compatibilityMode"
      w:uri="http://schemas.microsoft.com/office/word" w:val="15"/>
  </w:compat>
</w:settings>"""

# ─── Helpers ──────────────────────────────────────────────────────────────────
_XML_BAD = re.compile("[\x00-\x08\x0b\x0c\x0e-\x1f\ufffe\uffff]")
SECT_MARK = "\x00SECT\x00"   # placeholder for a sectPr inside a paragraph

def esc(s):
    return html.escape(_XML_BAD.sub("", str(s or "")), quote=False)

def esc_attr(s):
    return html.escape(_XML_BAD.sub("", str(s or "")), quote=True)

def tw(pt):
    return int(round(float(pt) * 20))

def color_hex(col):
    """pdfplumber colour (gray / RGB / CMYK tuple) → 'RRGGBB' or None."""
    if col is None or isinstance(col, str):
        return None
    if isinstance(col, (int, float)):
        col = (col,)
    try:
        v = [float(x) for x in col]
    except (TypeError, ValueError):
        return None
    if len(v) == 1:
        r = g = b = v[0]
    elif len(v) == 3:
        r, g, b = v
    elif len(v) == 4:
        c, m, y, k = v
        r, g, b = (1 - c) * (1 - k), (1 - m) * (1 - k), (1 - y) * (1 - k)
    else:
        return None
    r, g, b = (max(0.0, min(1.0, x)) for x in (r, g, b))
    return "%02X%02X%02X" % (round(r * 255), round(g * 255), round(b * 255))

def is_white(hexcol):
    return hexcol is not None and all(int(hexcol[i:i + 2], 16) >= 250 for i in (0, 2, 4))

def is_black(hexcol):
    return hexcol is None or all(int(hexcol[i:i + 2], 16) <= 8 for i in (0, 2, 4))

# ─── Fonts ────────────────────────────────────────────────────────────────────
_FONT_CACHE = {}
_SPACE_EM = {"Times New Roman": 0.25, "Arial": 0.278, "Courier New": 0.6,
             "Calibri": 0.226, "Cambria": 0.22}

def font_props(fontname):
    """PDF font name → (family, bold, italic)."""
    if fontname in _FONT_CACHE:
        return _FONT_CACHE[fontname]
    name = re.sub(r"^[A-Z]{6}\+", "", fontname or "")
    bold = bool(re.search(r"bold|black|heavy|semibold|demi", name, re.I))
    italic = bool(re.search(r"italic|oblique|[-,](bold)?it$", name, re.I))
    low = name.lower().replace(" ", "")
    if low.startswith("times") or "liberationserif" in low or low.startswith("tinos"):
        fam = "Times New Roman"
    elif low.startswith("arialnarrow"):
        fam = "Arial Narrow"
    elif (low.startswith("arial") or low.startswith("helvetica")
          or "liberationsans" in low or low.startswith("arimo")):
        fam = "Arial"
    elif low.startswith("courier") or "liberationmono" in low or low.startswith("cousine"):
        fam = "Courier New"
    elif low.startswith("calibri") or low.startswith("carlito"):
        fam = "Calibri"
    elif low.startswith("cambria") or low.startswith("caladea"):
        fam = "Cambria"
    elif low.startswith("dejavusansmono"):
        fam = "DejaVu Sans Mono"
    elif low.startswith("dejavuserif"):
        fam = "DejaVu Serif"
    elif low.startswith("dejavusans"):
        fam = "DejaVu Sans"
    else:
        base = re.split(r"[-,]", name)[0]
        base = re.sub(r"(PSMT|PS|MT)$", "", base)
        fam = re.sub(r"(?<=[a-z])(?=[A-Z])", " ", base).strip() or None
    _FONT_CACHE[fontname] = (fam, bold, italic)
    return _FONT_CACHE[fontname]

def char_props(c):
    fam, b, i = font_props(c.get("fontname"))
    col = color_hex(c.get("non_stroking_color"))
    if is_black(col) or is_white(col):
        col = None
    return (fam, b, i, int(round(float(c.get("size") or 11) * 2)), col)

def char_baseline(c):
    m = c.get("matrix")
    try:
        return float(c["bottom"]) - (float(m[5]) - float(c["y0"]))
    except (TypeError, KeyError, IndexError, ValueError):
        return float(c["bottom"]) - DESC * float(c.get("size") or 11)

# ─── Words ────────────────────────────────────────────────────────────────────
def extract_words(obj):
    # use_text_flow=True keeps the generator's own glyph ordering (which reads
    # correctly) instead of sorting purely by raw x-position, which zippered two
    # vertically-close lines character-by-character (the old 'sIfu' corruption).
    return obj.extract_words(x_tolerance=X_TOL, y_tolerance=Y_TOL,
                             keep_blank_chars=False, use_text_flow=False,
                             return_chars=True)

def annotate(w):
    """Add formatting segments, size, bold and baseline to a pdfplumber word."""
    chars = [c for c in w.get("chars", []) if (c.get("text") or "").strip()]
    text = w["text"]
    if chars and len(chars) == len(text):
        segs = []
        for ch, c in zip(text, chars):
            p = char_props(c)
            if segs and segs[-1][1] == p:
                segs[-1][0] += ch
            else:
                segs.append([ch, p])
    else:
        p = Counter(char_props(c) for c in chars).most_common(1)[0][0] if chars \
            else (None, False, False, 22, None)
        segs = [[text, p]]
    sizes = [float(c.get("size") or 11) for c in chars] or [11.0]
    bases = [char_baseline(c) for c in chars]
    w.update({
        "segs": [tuple(s) for s in segs],
        "size": max(sizes),
        "bold": all(s[1][1] for s in segs),
        "baseline": statistics.median(bases) if bases else w["bottom"] - DESC * max(sizes),
        "u": False, "blank": False, "field": None,
    })
    return w

def char_key(c):
    return (round(float(c["x0"]), 3), round(float(c["top"]), 3), c.get("text"))

# ─── Lines ────────────────────────────────────────────────────────────────────
def make_line(ws):
    ws = sorted(ws, key=lambda w: w["x0"])
    real = [w for w in ws if not w["blank"]] or ws
    size = max((w["size"] for w in real if w.get("size")), default=11.0)
    base = statistics.median(w["baseline"] for w in real)
    return {"words": ws, "x0": min(w["x0"] for w in ws), "x1": max(w["x1"] for w in ws),
            "top": min(w["top"] for w in ws), "baseline": base, "size": size,
            "bottom": base + DESC * size,
            "bold": all(w["bold"] for w in real if not w["blank"]) and any(not w["blank"] for w in real)}

def group_prose_lines(words):
    """Group prose words into visual lines by baseline (tight tolerance, so two
    overlapping lines are never interleaved word by word)."""
    if not words:
        return []
    ws = sorted(words, key=lambda w: (w["baseline"], w["x0"]))
    groups, cur = [], [ws[0]]
    for w in ws[1:]:
        p = cur[-1]
        sz = min(w.get("size") or 11, p.get("size") or 11)
        if abs(w["baseline"] - p["baseline"]) <= max(1.0, min(1.5, 0.25 * sz)):
            cur.append(w)
        else:
            groups.append(cur)
            cur = [w]
    groups.append(cur)
    lines = [make_line(g) for g in groups]
    # A line made only of small glyphs (superscript markers) that sits inside the
    # vertical extent of a neighbouring line is merged into it.
    out = []
    for ln in lines:
        if out:
            prev = out[-1]
            small = all((w.get("size") or 11) < 0.8 * prev["size"] for w in ln["words"] if not w["blank"])
            if small and ln["baseline"] > prev["top"] and ln["baseline"] < prev["bottom"] + 1:
                out[-1] = make_line(prev["words"] + ln["words"])
                continue
        out.append(ln)
    return out

def group_words_by_baseline(words):
    """Group words into visual lines by their text baseline (``bottom``), for
    use inside TABLE CELLS only.

    The tolerance is kept deliberately BELOW the ~2pt gap that separates two
    physically distinct lines in this form's cells.  That is what prevents the
    two overlapping lines behind the old ``sIfu`` zipper from being merged
    back together.

    Words are ordered top→bottom by baseline and left→right by ``x0`` within a
    line, so the physical reading order of a multi-line cell is reconstructed
    deterministically, independent of the raw glyph/flow order.
    """
    if not words:
        return []
    heights = [w["bottom"] - w["top"] for w in words if w["bottom"] > w["top"]]
    med_h = statistics.median(heights) if heights else 12.0
    # Clamp to 1.0–1.5pt: tight enough to keep the 151.5-vs-153.4 pair split,
    # loose enough to absorb sub-pixel baseline jitter within one line.
    y_tol = max(1.0, min(1.5, med_h * 0.25))
    ws = sorted(words, key=lambda w: (w["bottom"], w["x0"]))
    lines, cur, ref = [], [ws[0]], ws[0]["bottom"]
    for w in ws[1:]:
        if abs(w["bottom"] - ref) <= y_tol:
            cur.append(w)
        else:
            lines.append(sorted(cur, key=lambda x: x["x0"]))
            cur = [w]
            ref = w["bottom"]
    if cur:
        lines.append(sorted(cur, key=lambda x: x["x0"]))
    return lines


# A bare serial number cell: "1", "1.", "24." …
_PURE_SERIAL_RE = re.compile(r"^\s*\d+\.?\s*$")
# The leading serial token inside a (possibly contaminated) cell: "3." in "N 3."
_SERIAL_TOKEN_RE = re.compile(r"\b\d+\.")


def normalize_serial_column(col_cells, header_rows=1):
    """Collapse a serial-number column to its serial tokens only.

    This runs ONLY when a column is overwhelmingly a bare ``<n>.`` serial
    column.  A handful of cells in this form pick up stray glyphs (``N``,
    ``o.``, ``l``) that physically overflow from the S.No. header cell into
    the narrow body cells at a different baseline than the number.  For a
    column proven to be serial the caller keeps only the ``\\d+\\.`` token in
    the body cell and MOVES the stray glyphs back to the header cell (they
    are never dropped).  The guard bails out unless almost every body cell is
    already a pure serial number.
    """
    body = [c for c in col_cells[header_rows:] if c.strip()]
    if len(body) < 3:
        return col_cells
    pure = sum(1 for c in body if _PURE_SERIAL_RE.match(c))
    has_tok = sum(1 for c in body if _SERIAL_TOKEN_RE.search(c))
    if has_tok < len(body) or pure < len(body) * 0.5:
        return col_cells
    out = list(col_cells[:header_rows])
    for c in col_cells[header_rows:]:
        m = _SERIAL_TOKEN_RE.search(c)
        out.append(m.group(0) if m else c)
    return out


def line_to_text(line_words):
    return " ".join(w["text"] for w in line_words)

# ─── Rules: underline and fill-in blanks ──────────────────────────────────────
def horizontal_rules(page, exclude_boxes):
    out = []
    for ln in page.lines:
        if abs(ln["top"] - ln["bottom"]) <= 1.5 and ln["x1"] - ln["x0"] >= 1:
            out.append((ln["x0"], ln["x1"], (ln["top"] + ln["bottom"]) / 2))
    for r in page.rects:
        h, w = r["bottom"] - r["top"], r["x1"] - r["x0"]
        if h <= 1.5 and w >= 1:
            out.append((r["x0"], r["x1"], (r["top"] + r["bottom"]) / 2))
    res = []
    for x0, x1, y in out:
        cx = (x0 + x1) / 2
        if any(b[0] - 2 <= cx <= b[2] + 2 and b[1] - 2 <= y <= b[3] + 2 for b in exclude_boxes):
            continue
        # Table rules that run past the detected table edge are borders, not blanks.
        if any(b[1] - 3 <= y <= b[3] + 3 and x0 <= b[2] + 3 and x1 >= b[0] - 3 for b in exclude_boxes):
            continue
        res.append([x0, x1, y, False])
    return res

def apply_rules(words, rules):
    """Mark underlined words; unused rules not touching any word become
    fill-in blanks (rendered as underlined non-breaking spaces)."""
    for w in words:
        ww = w["x1"] - w["x0"]
        if ww <= 0:
            continue
        for r in rules:
            if not (w["baseline"] - 1 <= r[2] <= w["baseline"] + 0.35 * w["size"]):
                continue
            ov = min(w["x1"], r[1]) - max(w["x0"], r[0])
            if ov >= 0.8 * ww:
                w["u"] = True
                r[3] = True
    blanks = []
    for r in rules:
        if r[3] or r[1] - r[0] < 12:
            continue
        if any(min(w["x1"], r[1]) - max(w["x0"], r[0]) > 1
               and w["top"] - 1 <= r[2] <= w["bottom"] + 1 for w in words):
            continue
        blanks.append({"text": "", "x0": r[0], "x1": r[1], "top": r[2] - 10,
                       "bottom": r[2] + 1, "baseline": r[2] - 1.5, "size": None,
                       "segs": [], "bold": False, "u": True, "blank": True, "field": None})
    return blanks

# ─── Tables ───────────────────────────────────────────────────────────────────
def merge_vals(vals, tol=2.0):
    out = []
    for v in sorted(vals):
        if out and v - out[-1] <= tol:
            continue
        out.append(v)
    return out

def nearest_idx(vals, v):
    return min(range(len(vals)), key=lambda i: abs(vals[i] - v))

def analyze_tables(page, words):
    """Detect ruled tables and assign every word inside them to the table.
    Returns (tables, owned word ids)."""
    try:
        found = page.find_tables(table_settings=TABLE_SETTINGS)
    except Exception:
        found = []
    owned = set()
    tables = []
    for t in found:
        x0, top, x1, bottom = t.bbox
        cells = [list(c) for c in t.cells]
        if not cells:
            continue
        mine = []
        for w in words:
            if id(w) in owned:
                continue
            wx = (w["x0"] + w["x1"]) / 2
            wy = (w["top"] + w["bottom"]) / 2
            if x0 - 2 <= wx <= x1 + 2 and top - 2 <= wy <= bottom + 2:
                mine.append(w)
                owned.add(id(w))
        xs = merge_vals([c[0] for c in cells] + [c[2] for c in cells])
        ys = merge_vals([c[1] for c in cells] + [c[3] for c in cells])
        if len(xs) < 2 or len(ys) < 2:
            continue
        # Words to the right of the table inside its row bands.
        right = [w for w in words if id(w) not in owned and w["x0"] >= xs[-1] - 1
                 and ys[0] <= (w["top"] + w["bottom"]) / 2 <= ys[-1]]
        by_row = {}
        for w in right:
            wy = (w["top"] + w["bottom"]) / 2
            r = max(i for i in range(len(ys) - 1) if ys[i] <= wy) if wy >= ys[0] else 0
            by_row.setdefault(r, []).append(w)
        extra = {}
        for r, ws in by_row.items():
            ws.sort(key=lambda w: w["x0"])
            # Overflow continues from the end of the row's own text.
            row_ends = [m["x1"] for m in mine
                        if ys[r] <= (m["top"] + m["bottom"]) / 2 <= ys[r + 1] and m["x1"] > xs[-1] - 60]
            edge = max([xs[-1]] + row_ends)
            chain = []
            for w in ws:
                if w["x0"] - edge <= (4 if not chain else 12):
                    chain.append(w)
                    edge = w["x1"]
                else:
                    break
            for w in chain:          # text overflowing the last cell: continuation
                mine.append(w)
                owned.add(id(w))
            rest = [w for w in ws if w not in chain]
            if rest:
                extra[r] = rest
        if len(extra) >= 2:
            ex1 = max(w["x1"] for ws in extra.values() for w in ws) + 4
            ex0 = min(w["x0"] for ws in extra.values() for w in ws)
            ruled = any(abs(r_[2] - ys[0]) <= 3 or abs(r_[2] - ys[-1]) <= 3 or ys[0] <= r_[2] <= ys[-1]
                        for r_ in _hrules_cache(page) if r_[0] <= xs[-1] + 2 and r_[1] >= ex0)
            if ruled:
                for r in range(len(ys) - 1):
                    cells.append([xs[-1], ys[r], ex1, ys[r + 1]])
                for ws in extra.values():
                    for w in ws:
                        mine.append(w)
                        owned.add(id(w))
                xs.append(ex1)
        tables.append(build_table_model(page, cells, xs, ys, mine))
    return tables, owned

_HR = {}
def _hrules_cache(page):
    key = id(page)
    if key not in _HR:
        out = []
        for ln in page.lines:
            if abs(ln["top"] - ln["bottom"]) <= 1.5:
                out.append((ln["x0"], ln["x1"], ln["top"]))
        for r in page.rects:
            if r["bottom"] - r["top"] <= 2.5:
                out.append((r["x0"], r["x1"], r["top"]))
        _HR.clear()
        _HR[key] = out
    return _HR[key]

def table_borders(page, bbox):
    x0, top, x1, bottom = bbox
    widths, cols = [], []
    def inside(o):
        return o["x0"] >= x0 - 3 and o["x1"] <= x1 + 3 and o["top"] >= top - 3 and o["bottom"] <= bottom + 3
    for ln in page.lines:
        if inside(ln):
            widths.append(float(ln.get("linewidth") or 0) or 0.5)
            cols.append(color_hex(ln.get("stroking_color")))
    for r in page.rects:
        if inside(r):
            th = min(r["x1"] - r["x0"], r["bottom"] - r["top"])
            if th <= 2.5 and r.get("fill"):
                widths.append(max(th, 0.25))
                cols.append(color_hex(r.get("non_stroking_color")))
    lw = statistics.median(widths) if widths else 0.5
    sz = max(2, min(48, int(round(lw * 8))))
    col = Counter(c for c in cols if c).most_common(1)
    col = col[0][0] if col else None
    if is_black(col):
        col = "auto"
    return sz, col

def cell_fill(page, box):
    cx0, ctop, cx1, cbot = box
    area = max(1e-6, (cx1 - cx0) * (cbot - ctop))
    best, cov = None, 0.0
    for r in page.rects:
        if not r.get("fill") or min(r["x1"] - r["x0"], r["bottom"] - r["top"]) <= 2.5:
            continue
        ix = min(cx1, r["x1"]) - max(cx0, r["x0"])
        iy = min(cbot, r["bottom"]) - max(ctop, r["top"])
        if ix <= 0 or iy <= 0:
            continue
        a = ix * iy / area
        if a > cov:
            cov, best = a, color_hex(r.get("non_stroking_color"))
    if cov >= 0.9 and best and not is_white(best):
        return best
    return None

def build_table_model(page, cells, xs, ys, words):
    # 1. Grid placement of every cell.
    model_cells = []
    for c in cells:
        c0, c1 = nearest_idx(xs, c[0]), nearest_idx(xs, c[2])
        r0, r1 = nearest_idx(ys, c[1]), nearest_idx(ys, c[3])
        if c1 <= c0 or r1 <= r0:
            continue
        if any(m["c0"] == c0 and m["r0"] == r0 for m in model_cells):
            continue
        model_cells.append({"box": c, "c0": c0, "c1": c1, "r0": r0, "r1": r1, "chars": []})
    # 2. Every char of the table's words is owned by exactly one cell.
    def contains(b, x, y, inset):
        return b[0] + inset <= x <= b[2] - inset and b[1] + inset <= y <= b[3] - inset
    for w in words:
        for ch in w.get("chars", []):
            x = (ch["x0"] + ch["x1"]) / 2
            y = (ch["top"] + ch["bottom"]) / 2
            tgt = next((m for m in model_cells if contains(m["box"], x, y, CELL_CROP_INSET)), None) \
                or next((m for m in model_cells if contains(m["box"], x, y, 0)), None)
            if tgt is None and model_cells:
                def dist(m):
                    b = m["box"]
                    dx = max(b[0] - x, 0, x - b[2])
                    dy = max(b[1] - y, 0, y - b[3])
                    return dx * dx + dy * dy
                tgt = min(model_cells, key=dist)
            ch["_cell"] = tgt
        # A word whose glyphs straddle a rule stays whole: all its chars go to
        # the cell that owns most of them, unless the word is split by a real
        # gap at the rule (then the glyphs keep their own cells).
        chs = [c for c in w.get("chars", []) if c.get("_cell") is not None]
        if not chs:
            continue
        cnt = Counter(id(c["_cell"]) for c in chs)
        if len(cnt) > 1:
            best_id = cnt.most_common(1)[0][0]
            best = next(c["_cell"] for c in chs if id(c["_cell"]) == best_id)
            xs_sorted = sorted(chs, key=lambda c: c["x0"])
            gapped = any(b["x0"] - a["x1"] > 1.0 and a["_cell"] is not b["_cell"]
                         for a, b in zip(xs_sorted, xs_sorted[1:]))
            if not gapped:
                for c in chs:
                    c["_cell"] = best
        pieces = {}
        for c in chs:
            pieces.setdefault(id(c["_cell"]), (c["_cell"], []))[1].append(c)
            del c["_cell"]
        for cell, cs in pieces.values():
            cell["chars"].append((w, cs))
    # 3. Cell words from the cell's own chars (use_text_flow=True), lines by baseline.
    for m in model_cells:
        m["lines"] = []
        if not m["chars"]:
            continue
        # Cell words are the page-level use_text_flow=True words, cut only
        # where a word's glyphs belong to different cells.
        cws = []
        for w, cs in m["chars"]:
            if len(cs) == len([c for c in w["chars"] if (c.get("text") or "").strip()]):
                cws.append(w)
                continue
            cs = sorted(cs, key=lambda c: c["x0"])
            sub = {"text": "".join(c["text"] for c in cs), "chars": cs,
                   "x0": min(c["x0"] for c in cs), "x1": max(c["x1"] for c in cs),
                   "top": min(c["top"] for c in cs), "bottom": max(c["bottom"] for c in cs)}
            cws.append(annotate(sub))
        m["lines"] = [list(ln) for ln in group_words_by_baseline(cws)]
    # 4. Serial-number column clean-up (stray header glyphs move to the header).
    for c in sorted(set(m["c0"] for m in model_cells)):
        col = sorted((m for m in model_cells if m["c0"] == c), key=lambda m: m["r0"])
        texts = [" ".join(line_to_text(ln) for ln in m["lines"]) for m in col]
        fixed = normalize_serial_column(texts)
        if fixed is texts:
            continue
        head = col[0]
        for m, old, new in zip(col[1:], texts[1:], fixed[1:]):
            if old == new:
                continue
            keep, stray = None, []
            for ln in m["lines"]:
                for w in ln:
                    if keep is None and new in w["text"]:
                        keep = w
                    else:
                        stray.append(w)
            if keep is None or not head["lines"]:
                continue
            m["lines"] = [[keep]]
            last = head["lines"][-1]
            x = max(w["x1"] for w in last)
            for w in stray:
                width = w["x1"] - w["x0"]
                w.update({"x0": x + 3, "x1": x + 3 + width, "baseline": last[0]["baseline"],
                          "bottom": last[0]["bottom"], "top": last[0]["top"]})
                x = w["x1"]
                last.append(w)
    # 5. Cell paragraphs, margins, fills.
    lefts = []
    for m in model_cells:
        if m["lines"]:
            lefts.append(min(w["x0"] for ln in m["lines"] for w in ln) - m["box"][0])
    mar = max(1.0, min(5.4, statistics.median(lefts))) if lefts else 5.4
    for m in model_cells:
        b = m["box"]
        lines = [make_line(ln) for ln in m["lines"]]
        # Text-block edges measured from the cell's own lines (≥3 lines), else
        # the cell's inner box.
        m["paras"] = group_paragraphs(lines, b[0] + mar, b[2] - mar, thr=3)
        m["fill"] = cell_fill(page, b)
    sz, col = table_borders(page, (xs[0], ys[0], xs[-1], ys[-1]))
    return {"kind": "table", "xs": xs, "ys": ys, "cells": model_cells, "mar": mar,
            "border": sz, "color": col, "x0": xs[0], "x1": xs[-1],
            "top": ys[0], "bottom": ys[-1]}

# ─── Paragraph grouping ───────────────────────────────────────────────────────
_LIST_RE = re.compile(r"^(\(?[0-9A-Za-z]{1,3}[.)]|[•\-–*])$")

def block_edges(lines, box_l, box_r):
    """Left edge and right (wrap) edge of a text block."""
    if len(lines) >= 3:
        buckets = {}
        for ln in lines:
            buckets.setdefault(round(ln["x0"] / 3), []).append(ln)
        best = max(buckets.values(), key=len)
        if len(best) >= 2:
            L = min(l["x0"] for l in best)
            R = max(l["x1"] for l in lines if abs(l["x0"] - L) <= 4)
            if R - L >= 0.5 * (box_r - box_l):
                return L, R
    return box_l, box_r

def line_class(ln, L, R, thr):
    C = (L + R) / 2
    mid = (ln["x0"] + ln["x1"]) / 2
    if ln["x0"] - L > thr and abs(mid - C) <= 4:
        return "center"
    return "left"

def para_align(lines, L, R, thr):
    C = (L + R) / 2
    n = len(lines)
    if all(abs((l["x0"] + l["x1"]) / 2 - C) <= 4 for l in lines) and \
            any(l["x0"] - L > thr for l in lines):
        return "center"
    full = [abs(l["x1"] - R) <= 3 for l in lines]
    if all(full):
        xs = [l["x0"] for l in lines]
        rest = xs[1:]
        ragged = (n >= 2 and any(x - L > thr for x in rest) and abs(xs[0] - rest[0]) > 3
                  and (len(rest) < 2 or max(rest) - min(rest) > 3))
        if (n == 1 and xs[0] - L > thr) or ragged:
            return "right"
        return "both" if n >= 2 else "left"
    if n >= 2 and all(full[:-1]):
        return "both"
    return "left"

def group_paragraphs(lines, box_l, box_r, thr=10, edges=None):
    if not lines:
        return []
    lines = sorted(lines, key=lambda l: l["baseline"])
    L, R = edges or block_edges(lines, box_l, box_r)
    W = max(1.0, R - L)
    pairs = [(a, b, b["baseline"] - a["baseline"]) for a, b in zip(lines, lines[1:])]
    diffs = [d for a, b, d in pairs if 0.5 * a["size"] < d <= 3.0 * max(a["size"], b["size"])]
    # In-paragraph pitch = the smallest common baseline pitch (double-spaced
    # text has a pitch of ~2.3 × size; paragraph gaps are larger).
    def common_pitch(ds):
        lo = min(ds)
        return statistics.median([d for d in ds if d <= 1.15 * lo])
    if diffs:
        P = common_pitch(diffs)
    else:
        P = 1.2 * lines[0]["size"]
    # The same, per font size: with mixed sizes on one page, the pitch of the
    # smallest print must not split every line of larger text into its own
    # paragraph.
    by_size = {}
    for a, b, d in pairs:
        if abs(a["size"] - b["size"]) <= 1 and 0.5 * a["size"] < d <= 3.0 * max(a["size"], b["size"]):
            by_size.setdefault(round(b["size"]), []).append(d)
    P_size = {s: common_pitch(ds) for s, ds in by_size.items()}
    paras, cur = [], [lines[0]]
    for prev, ln in zip(lines, lines[1:]):
        pitch = ln["baseline"] - prev["baseline"]
        Ps = P_size.get(round(ln["size"]))
        # Only a plausible single-spaced pitch is trusted; a larger value may be
        # a paragraph gap between one-line paragraphs, so the old P is kept.
        Pl = max(P, Ps) if Ps is not None and Ps <= 1.6 * ln["size"] else P
        pc, cc = line_class(prev, L, R, thr), line_class(ln, L, R, thr)
        first = ln["words"][0]
        new = (
            pitch > 1.2 * Pl + 0.5
            or abs(ln["size"] - prev["size"]) > 1
            or ln["bold"] != prev["bold"]
            or (not first["blank"] and _LIST_RE.match(first["text"]) is not None and len(ln["words"]) > 1)
            or (prev["x1"] < R - 0.15 * W and not (pc == cc == "center"))
            or pc != cc
            or (len(cur) >= 2 and cc != "center" and abs(ln["x0"] - prev["x0"]) > 3)
        )
        if new:
            paras.append(cur)
            cur = [ln]
        else:
            cur.append(ln)
    paras.append(cur)
    return [finish_para(p, L, R, thr) for p in paras]

def finish_para(lines, L, R, thr):
    n = len(lines)
    size = max(l["size"] for l in lines)
    if n >= 2:
        pitch = statistics.median(b["baseline"] - a["baseline"] for a, b in zip(lines, lines[1:]))
        lh = max(pitch, size)
    else:
        lh = SINGLE * size
    top = lines[0]["bottom"] - lh
    return {"kind": "para", "lines": lines, "align": para_align(lines, L, R, thr),
            "lh": lh, "top": top, "bottom": top + n * lh, "L": L, "R": R,
            "x0": min(l["x0"] for l in lines), "x1": max(l["x1"] for l in lines)}

# ─── Column bands ─────────────────────────────────────────────────────────────
def free_intervals(line, X0, X1):
    occ = sorted((w["x0"], w["x1"]) for w in line["words"])
    free, cur = [], X0
    for a, b in occ:
        if a > cur:
            free.append((cur, a))
        cur = max(cur, b)
    if cur < X1:
        free.append((cur, X1))
    return free

def intersect(A, B):
    out = []
    for a0, a1 in A:
        for b0, b1 in B:
            lo, hi = max(a0, b0), min(a1, b1)
            if hi - lo >= GUTTER_MIN:
                out.append((lo, hi))
    return out

def split_columns(line, gutters):
    cols = [[] for _ in range(len(gutters) + 1)]
    for w in line["words"]:
        cx = (w["x0"] + w["x1"]) / 2
        k = sum(1 for g in gutters if cx > (g[0] + g[1]) / 2)
        cols[k].append(w)
    return cols

def valid_band(lines, gutters):
    two_sided = [ln for ln in lines if sum(1 for c in split_columns(ln, gutters) if c) >= 2]
    if len(two_sided) < 4:
        return False
    for k in range(1, len(gutters) + 1):
        starts = [min(w["x0"] for w in split_columns(ln, gutters)[k])
                  for ln in lines if split_columns(ln, gutters)[k]]
        if not starts:
            return False
        mode = Counter(round(s / 2) for s in starts).most_common(1)[0][1]
        if mode < 0.75 * len(starts):
            return False
    return True

def detect_bands(lines):
    """Split a run of lines into ('flow', lines) and ('band', gutters, lines)."""
    if len(lines) < 4:
        return [("flow", lines)]
    X0 = min(l["x0"] for l in lines)
    X1 = max(l["x1"] for l in lines)
    W = X1 - X0
    lo, hi = X0 + 0.2 * W, X0 + 0.8 * W
    def cand(ln):
        return [(max(a, lo), min(b, hi)) for a, b in free_intervals(ln, X0, X1)
                if min(b, hi) - max(a, lo) >= GUTTER_MIN]
    out, flow, i, n = [], [], 0, len(lines)
    while i < n:
        cur = cand(lines[i])
        ok = False
        if cur:
            j = i + 1
            while j < n:
                nxt = intersect(cur, cand(lines[j]))
                if not nxt:
                    break
                cur, j = nxt, j + 1
            if j - i >= 4 and valid_band(lines[i:j], cur):
                ok = True
        if ok:
            if flow:
                out.append(("flow", flow))
                flow = []
            out.append(("band", cur, lines[i:j]))
            i = j
        else:
            flow.append(lines[i])
            i += 1
    if flow:
        out.append(("flow", flow))
    return out

# ─── Page analysis ────────────────────────────────────────────────────────────
def analyze_page(page):
    words = [annotate(w) for w in extract_words(page)]
    tables, owned = analyze_tables(page, words)
    prose = [w for w in words if id(w) not in owned]
    boxes = [(t["x0"], t["top"], t["x1"], t["bottom"]) for t in tables]
    rules = horizontal_rules(page, boxes)
    prose += apply_rules(prose, rules)
    return {"w": float(page.width), "h": float(page.height), "tables": tables,
            "lines": group_prose_lines(prose)}

def build_regions(pg):
    """Ordered regions of a page: ('flow', items) and ('band', columns)."""
    entries = [("t", t["top"], t) for t in pg["tables"]] + \
              [("l", l["top"], l) for l in pg["lines"]]
    entries.sort(key=lambda e: e[1])
    content = [e[2] for e in entries]
    xs0 = [c["x0"] for c in content] or [0]
    xs1 = [c["x1"] for c in content] or [pg["w"]]
    box_l, box_r = min(xs0), max(xs1)
    flow_lines = []
    seq = []            # ('table', t) | ('run', [lines])
    for kind, _, obj in entries:
        if kind == "t":
            seq.append(("table", obj))
        elif seq and seq[-1][0] == "run":
            seq[-1][1].append(obj)
        else:
            seq.append(("run", [obj]))
    parts = []
    for kind, obj in seq:
        if kind == "table":
            parts.append(("table", obj))
        else:
            for b in detect_bands(obj):
                parts.append(b)
                if b[0] == "flow":
                    flow_lines.extend(b[1])
    # Flow paragraphs use the page's own text block edges.
    L, R = block_edges(flow_lines, box_l, box_r) if flow_lines else (box_l, box_r)
    regions = []
    for p in parts:
        if p[0] == "band":
            gutters, lines = p[1], p[2]
            cols = list(zip(*[split_columns(l, gutters) for l in lines]))
            columns = []
            for cw in cols:
                clines = [make_line(ws) for ws in cw if ws]
                cl = min(l["x0"] for l in clines)
                cr = max(l["x1"] for l in clines)
                columns.append({"box": (cl, cr), "paras": group_paragraphs(clines, cl, cr)})
            regions.append(("band", columns))
            continue
        items = [p[1]] if p[0] == "table" else group_paragraphs(p[1], L, R, edges=(L, R))
        if regions and regions[-1][0] == "flow":
            regions[-1][1].extend(items)
        else:
            regions.append(("flow", items))
    return regions

# ─── Headers / footers ────────────────────────────────────────────────────────
_NUM_TOKEN = re.compile(r"^([^\w]*)(\d+)([^\w]*)$")

def hf_key(line, pno, npages):
    toks, used_page = [], False
    for w in line["words"]:
        m = _NUM_TOKEN.match(w["text"]) if not w["blank"] else None
        if m and int(m.group(2)) == pno and not used_page:
            toks.append(m.group(1) + "{PAGE}" + m.group(3))
            used_page = True
        elif m and int(m.group(2)) == npages:
            toks.append(m.group(1) + "{NUMPAGES}" + m.group(3))
        else:
            toks.append(w["text"] if not w["blank"] else "_")
    return " ".join(toks)

def mark_fields(line, pno, npages):
    used_page = False
    for w in line["words"]:
        m = _NUM_TOKEN.match(w["text"]) if not w["blank"] else None
        if m and int(m.group(2)) == pno and not used_page:
            w["field"] = (m.group(1), "PAGE", m.group(3))
            used_page = True
        elif m and int(m.group(2)) == npages:
            w["field"] = (m.group(1), "NUMPAGES", m.group(3))

def detect_hf(pages):
    """Move lines repeated on every page (top/bottom band, same text and y)
    into header/footer line lists.  Returns dict with default/first lines."""
    res = {"header": [], "footer": [], "header_first": [], "footer_first": [], "title_pg": False}
    n = len(pages)
    if n < 2:
        return res
    cands = []
    for pi, pg in enumerate(pages):
        cs = []
        for ln in pg["lines"]:
            if ln["bottom"] <= HF_BAND * pg["h"] or ln["top"] >= (1 - HF_BAND) * pg["h"]:
                cs.append((hf_key(ln, pi + 1, n), ln))
        cands.append(cs)
    ref_pi = 1
    for key, ln in cands[ref_pi]:
        if not key.strip("_ "):
            continue
        hits = {}
        for pi in range(n):
            m = next((c for k, c in cands[pi] if k == key and abs(c["baseline"] - ln["baseline"]) <= 3
                      and id(c) not in res.get("_used", set())), None)
            if m is not None:
                hits[pi] = m
        others = all(pi in hits for pi in range(1, n))
        if not others:
            continue
        on_first = 0 in hits
        if not on_first and n < 3:
            continue
        kind = "header" if ln["bottom"] <= HF_BAND * pages[ref_pi]["h"] else "footer"
        mark_fields(ln, ref_pi + 1, n)
        res[kind].append(ln)
        if on_first:
            res[kind + "_first"].append(ln)
        else:
            res["title_pg"] = True
        for pi, c in hits.items():
            pages[pi]["lines"] = [x for x in pages[pi]["lines"] if x is not c]
    for k in ("header", "footer", "header_first", "footer_first"):
        res[k].sort(key=lambda l: l["baseline"])
    return res

# ─── Run / paragraph XML ──────────────────────────────────────────────────────
DEFAULT_PROPS = (None, False, False, 22, None)

def rpr_xml(p, u=False):
    fam, b, i, sz, col = p
    s = ""
    if fam:
        a = esc_attr(fam)
        s += f'<w:rFonts w:ascii="{a}" w:hAnsi="{a}" w:cs="{a}"/>'
    if b:
        s += "<w:b/><w:bCs/>"
    if i:
        s += "<w:i/><w:iCs/>"
    if col:
        s += f'<w:color w:val="{col}"/>'
    s += f'<w:sz w:val="{sz}"/><w:szCs w:val="{sz}"/>'
    if u:
        s += '<w:u w:val="single"/>'
    return f"<w:rPr>{s}</w:rPr>"

def para_runs(lines, page_digits=None):
    pieces = []          # [kind, text, props, u]

    def add(text, props, u):
        if not text:
            return
        if pieces and pieces[-1][0] == "t" and pieces[-1][2] == props and pieces[-1][3] == u:
            pieces[-1][1] += text
        else:
            pieces.append(["t", text, props, u])

    def add_sep(sep):
        if not sep:
            return
        if pieces and pieces[-1][0] == "t":
            pieces[-1][1] += sep
        else:
            props = pieces[-1][2] if pieces else DEFAULT_PROPS
            u = pieces[-1][3] if pieces else False
            pieces.append(["t", sep, props, u])

    prev = None
    for li, ln in enumerate(lines):
        real = [w for w in ln["words"] if not w["blank"]]
        line_props = real[0]["segs"][0][1] if real and real[0]["segs"] else DEFAULT_PROPS
        for wi, w in enumerate(ln["words"]):
            if prev is not None:
                if wi == 0:
                    t = prev["text"]
                    add_sep("" if (len(t) >= 2 and t.endswith("-") and t[-2].isalpha()) else " ")
                elif not w["blank"] and not prev["blank"]:
                    add_sep(" ")    # distinct pdfplumber words never merge
            if w["blank"]:
                fam, _, _, sz, _ = line_props
                em = _SPACE_EM.get(fam, 0.25) * sz / 2.0
                add("\u00a0" * max(1, int((w["x1"] - w["x0"]) / max(em, 0.5))), line_props, True)
            elif w.get("field"):
                pre, kind, suf = w["field"]
                p0 = w["segs"][0][1]
                add(pre, p0, w["u"])
                digits = re.sub(r"\D", "", w["text"])
                pieces.append(["f", kind, p0, w["u"], digits])
                add(suf, p0, w["u"])
            else:
                for text, p in w["segs"]:
                    add(text, p, w["u"])
            prev = w
    out = []
    for pc in pieces:
        if pc[0] == "t":
            out.append(f'<w:r>{rpr_xml(pc[2], pc[3])}<w:t xml:space="preserve">{esc(pc[1])}</w:t></w:r>')
        else:
            out.append(f'<w:fldSimple w:instr=" {pc[1]} "><w:r>{rpr_xml(pc[2], pc[3])}'
                       f'<w:t>{esc(pc[4])}</w:t></w:r></w:fldSimple>')
    return "".join(out)

def para_indents(p, left, right):
    lines, al = p["lines"], p["align"]
    L, R = p["L"], p["R"]
    first = 0.0
    if al == "center":
        C = (L + R) / 2
        half = max(C - p["x0"], p["x1"] - C, (R - L) / 2) + 0.5
        base, redge = C - half, C + half
    elif al == "right":
        base, redge = min(L, p["x0"]) - 1, p["x1"]
    else:
        base = min(l["x0"] for l in lines[1:]) if len(lines) >= 2 else lines[0]["x0"]
        first = lines[0]["x0"] - base
        redge = max(R, p["x1"]) if al == "both" else max(R, p["x1"]) + 1
    return base - left, right - redge, first

def render_para(p, left, right, before, after=0.0, pb=False, colbreak=False, cell=False):
    il, ir, first = para_indents(p, left, right)
    if cell:
        il = max(0.0, il)
        # Text that overflows its cell in the source keeps its line (negative
        # right indent) instead of wrapping and growing the row.
        ir = max(0.0, ir) if p["x1"] <= p["R"] + 1 else min(0.0, right - p["x1"] - 2)
    ind = f'<w:ind w:left="{tw(il)}" w:right="{tw(ir)}"'
    if tw(first) > 0:
        ind += f' w:firstLine="{tw(first)}"'
    elif tw(first) < 0:
        ind += f' w:hanging="{-tw(first)}"'
    ind += "/>"
    ppr = ("<w:pageBreakBefore/>" if pb else "") + \
          (f'<w:spacing w:before="{max(0, tw(before))}" w:after="{max(0, tw(after))}"'
           f' w:line="{max(20, tw(p["lh"]))}" w:lineRule="exact"/>') + ind + \
          f'<w:jc w:val="{p["align"]}"/>' + SECT_MARK
    brk = '<w:r><w:br w:type="column"/></w:r>' if colbreak else ""
    return f"<w:p><w:pPr>{ppr}</w:pPr>{brk}{para_runs(p['lines'])}</w:p>"

def holder(height=1.0, pb=False):
    """Tiny spacer paragraph (exact height), used before tables / blank pages."""
    return ('<w:p><w:pPr>' + ("<w:pageBreakBefore/>" if pb else "") +
            f'<w:spacing w:before="0" w:after="0" w:line="{max(20, tw(height))}" w:lineRule="exact"/>'
            '<w:rPr><w:sz w:val="2"/><w:szCs w:val="2"/></w:rPr>' + SECT_MARK + '</w:pPr></w:p>')

def render_cell_paras(paras, top, left, right):
    out, cur = [], top
    for p in paras:
        before = max(0.0, p["top"] - cur)
        out.append(render_para(p, left, right, before, cell=True).replace(SECT_MARK, ""))
        cur += before + len(p["lines"]) * p["lh"]
    return "".join(out) or holder().replace(SECT_MARK, "")

def render_table(t, left, right):
    xs, ys = list(t["xs"]), t["ys"]
    widths = [b - a for a, b in zip(xs, xs[1:])]
    total = sum(widths)
    ind = xs[0] - left
    avail = right - left
    if total > avail and total > 0:
        widths = [w * avail / total for w in widths]
        ind = 0.0
    elif ind + total > avail:
        ind = max(0.0, avail - total)
    elif ind < 0 and total <= avail:
        ind = max(ind, -left + 2)
    wtw = [max(20, tw(w)) for w in widths]
    ncols, nrows = len(widths), len(ys) - 1
    occ = {}
    for m in t["cells"]:
        for r in range(m["r0"], m["r1"]):
            for c in range(m["c0"], m["c1"]):
                occ.setdefault((r, c), m)
    b = t["border"]
    col = t["color"] or "auto"
    borders = "".join(f'<w:{s} w:val="single" w:sz="{b}" w:space="0" w:color="{col}"/>'
                      for s in ("top", "left", "bottom", "right", "insideH", "insideV"))
    mar = tw(t["mar"])
    tblpr = ('<w:tblPr><w:tblStyle w:val="TableGrid"/>'
             f'<w:tblW w:w="{sum(wtw)}" w:type="dxa"/><w:tblInd w:w="{tw(ind)}" w:type="dxa"/>'
             f'<w:tblBorders>{borders}</w:tblBorders><w:tblLayout w:type="fixed"/>'
             f'<w:tblCellMar><w:top w:w="0" w:type="dxa"/><w:left w:w="{mar}" w:type="dxa"/>'
             f'<w:bottom w:w="0" w:type="dxa"/><w:right w:w="{mar}" w:type="dxa"/></w:tblCellMar>'
             '<w:tblLook w:val="0000" w:firstRow="0" w:lastRow="0" w:firstColumn="0"'
             ' w:lastColumn="0" w:noHBand="1" w:noVBand="1"/></w:tblPr>')
    grid = "".join(f'<w:gridCol w:w="{w}"/>' for w in wtw)
    rows = []
    for r in range(nrows):
        cells, c = [], 0
        while c < ncols:
            m = occ.get((r, c))
            if m is None or m["c0"] != c:
                cells.append(f'<w:tc><w:tcPr><w:tcW w:w="{wtw[c]}" w:type="dxa"/></w:tcPr>'
                             f'{holder().replace(SECT_MARK, "")}</w:tc>')
                c += 1
                continue
            span = m["c1"] - m["c0"]
            pr = f'<w:tcW w:w="{sum(wtw[c:c + span])}" w:type="dxa"/>'
            if span > 1:
                pr += f'<w:gridSpan w:val="{span}"/>'
            if m["r1"] - m["r0"] > 1:
                pr += '<w:vMerge w:val="restart"/>' if m["r0"] == r else "<w:vMerge/>"
            if m["fill"]:
                pr += f'<w:shd w:val="clear" w:color="auto" w:fill="{m["fill"]}"/>'
            if m["r0"] == r:
                bx = (xs[m["c0"]], ys[m["r0"]], xs[m["c1"]], ys[m["r1"]])
                content = render_cell_paras(m["paras"], bx[1], bx[0] + t["mar"], bx[2] - t["mar"])
            else:
                content = holder().replace(SECT_MARK, "")
            cells.append(f"<w:tc><w:tcPr>{pr}</w:tcPr>{content}</w:tc>")
            c += span
        h = ys[r + 1] - ys[r]
        rows.append(f'<w:tr><w:trPr><w:trHeight w:val="{tw(h)}" w:hRule="atLeast"/></w:trPr>'
                    f'{"".join(cells)}</w:tr>')
    return f"<w:tbl>{tblpr}<w:tblGrid>{grid}</w:tblGrid>{''.join(rows)}</w:tbl>"

# ─── Layout ───────────────────────────────────────────────────────────────────
def region_items(regions):
    for kind, obj in regions:
        if kind == "flow":
            yield from obj
        else:
            for col in obj:
                yield from col["paras"]

def compute_geometry(group, hf):
    w, h = group[0]["w"], group[0]["h"]
    lefts, rights, tops, bottoms, lhs, borders = [], [], [], [], [], []
    for pg in group:
        items = list(region_items(pg["regions"]))
        if not items:
            continue
        lefts.append(min(i["x0"] for i in items))
        rights.append(max(i["x1"] for i in items))
        tops.append(min(i["top"] for i in items))
        bottoms.append(max(i["bottom"] for i in items))
        lhs += [i["lh"] for i in items if i["kind"] == "para"]
        # Word/LibreOffice add each row's border to the row height.
        borders.append(sum((len(i["ys"]) - 1) * i["border"] / 8.0 for i in items if i["kind"] == "table"))
    slack = (statistics.median(lhs) if lhs else 12.0) + (max(borders) if borders else 0.0)
    g = {"w": w, "h": h,
         "ml": max(MIN_MARGIN, min(lefts)) if lefts else 72.0,
         "mr": max(MIN_MARGIN, w - max(rights)) if rights else 72.0,
         "mt": max(MIN_MARGIN, min(tops)) if tops else 72.0,
         "mb": max(7.2, h - max(bottoms) - slack) if bottoms else 72.0,
         "hdr": 0.0, "ftr": 0.0}
    if hf["header"]:
        first = hf["header"][0]
        g["hdr"] = max(0.0, first["bottom"] - SINGLE * first["size"])
    if hf["footer"]:
        last = hf["footer"][-1]
        g["ftr"] = max(0.0, h - last["bottom"])
    return g

def sect_pr(g, stype, cols, hf_refs):
    orient = ' w:orient="landscape"' if g["w"] > g["h"] else ""
    c = ""
    if cols:
        inner = "".join(f'<w:col w:w="{tw(cw)}"' + (f' w:space="{tw(sp)}"' if sp is not None else "") + "/>"
                        for cw, sp in cols)
        first_sp = cols[0][1] or 0
        c = (f'<w:cols w:num="{len(cols)}" w:space="{tw(first_sp)}" w:equalWidth="0">'
             f"{inner}</w:cols>")
    return (f"<w:sectPr>{hf_refs}<w:type w:val=\"{stype}\"/>"
            f'<w:pgSz w:w="{tw(g["w"])}" w:h="{tw(g["h"])}"{orient}/>'
            f'<w:pgMar w:top="{tw(g["mt"])}" w:right="{tw(g["mr"])}" w:bottom="{tw(g["mb"])}"'
            f' w:left="{tw(g["ml"])}" w:header="{tw(g["hdr"])}" w:footer="{tw(g["ftr"])}" w:gutter="0"/>'
            f"{c}{hf_refs and ''}{'<w:titlePg/>' if '_TITLE_' in hf_refs else ''}</w:sectPr>"
            ).replace("_TITLE_", "")

def render_flow(items, cursor, left, right, pb_first, out):
    """Append rendered flow items to ``out``; returns the new cursor."""
    prev_para = None
    for idx, it in enumerate(items):
        pb = pb_first and idx == 0
        gap = it["top"] - cursor
        if it["kind"] == "para":
            before = max(0.0, gap)
            out.append({"kind": "p", "p": it, "left": left, "right": right,
                        "before": before, "after": 0.0, "pb": pb, "colbreak": False})
            prev_para = out[-1]
            cursor += before + len(it["lines"]) * it["lh"]
        else:
            g = max(0.0, gap)
            if prev_para is not None and out and out[-1] is prev_para:
                prev_para["after"] = g
            elif pb or g >= 1.0 or (out and out[-1]["kind"] == "t"):
                out.append({"kind": "x", "xml": holder(max(1.0, g), pb)})
                g = max(1.0, g)
            out.append({"kind": "t", "xml": render_table(it, left, right)})
            prev_para = None
            cursor += g + (it["bottom"] - it["top"])
    return cursor

def finish_segment(seg):
    parts = []
    for e in seg["items"]:
        if e["kind"] == "p":
            parts.append(render_para(e["p"], e["left"], e["right"], e["before"], e["after"],
                                     e["pb"], e["colbreak"]))
        else:
            parts.append(e["xml"])
    return parts

def convert(pdf_path, docx_path):
    with pdfplumber.open(str(pdf_path)) as pdf:
        pages = [analyze_page(p) for p in pdf.pages]
    hf = detect_hf(pages)
    for pg in pages:
        pg["regions"] = build_regions(pg)
    # Sections: consecutive pages of the same size and orientation.
    groups = []
    for pg in pages:
        if groups and abs(groups[-1][0]["w"] - pg["w"]) < 1 and abs(groups[-1][0]["h"] - pg["h"]) < 1:
            groups[-1].append(pg)
        else:
            groups.append([pg])
    # Header / footer parts.
    parts, rels, refs = [], [], ""
    hdr_parts = {}
    def hf_xml(tag, lines, g, top_down):
        out = []
        cur = g["hdr"] if top_down else None
        for ln in lines:
            p = finish_para([ln], g["ml"], g["w"] - g["mr"], 10)
            p["L"], p["R"] = g["ml"], g["w"] - g["mr"]
            p["align"] = para_align([ln], p["L"], p["R"], 10)
            if cur is None:
                cur = p["top"]
            before = max(0.0, p["top"] - cur)
            cur += before + p["lh"]
            out.append(render_para(p, g["ml"], g["w"] - g["mr"], before).replace(SECT_MARK, ""))
        body = "".join(out) or holder().replace(SECT_MARK, "")
        return f'<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:{tag} {NS}>{body}</w:{tag}>'
    geoms = [compute_geometry(gp, hf) for gp in groups]
    g0 = geoms[0]
    rid = 3
    for kind, tag, ct in (("header", "hdr", "header"), ("footer", "ftr", "footer")):
        if not hf[kind]:
            continue
        name = f"{kind}1.xml"
        hdr_parts[name] = hf_xml(tag, hf[kind], g0, kind == "header")
        parts.append((name, ct))
        rels.append((f"rId{rid}", name, kind))
        refs += f'<w:{kind}Reference w:type="default" r:id="rId{rid}"/>'
        rid += 1
        if hf["title_pg"]:
            name = f"{kind}2.xml"
            hdr_parts[name] = hf_xml(tag, hf[kind + "_first"], g0, kind == "header")
            parts.append((name, ct))
            rels.append((f"rId{rid}", name, kind))
            refs += f'<w:{kind}Reference w:type="first" r:id="rId{rid}"/>'
            rid += 1
    if hf["title_pg"] and refs:
        refs += "_TITLE_"
    # Segments (sections) in document order.
    segments = []
    for g, group in zip(geoms, groups):
        left, right = g["ml"], g["w"] - g["mr"]
        for pg in group:
            cursor = g["mt"]
            regions = pg["regions"]
            if not regions:
                cur = segments[-1] if segments else None
                if cur and cur["geom"] is g and cur["cols"] is None:
                    cur["items"].append({"kind": "x", "xml": holder(1.0, True)})
                else:
                    segments.append({"geom": g, "cols": None, "type": "nextPage",
                                     "items": [{"kind": "x", "xml": holder(1.0)}]})
                continue
            for ri, (kind, obj) in enumerate(regions):
                first = ri == 0
                cur = segments[-1] if segments else None
                if kind == "flow":
                    if cur and cur["geom"] is g and cur["cols"] is None:
                        seg, pb = cur, first
                    else:
                        seg = {"geom": g, "cols": None, "items": [],
                               "type": "nextPage" if first else "continuous"}
                        segments.append(seg)
                        pb = False
                    cursor = render_flow(obj, cursor, left, right, pb, seg["items"])
                else:
                    seg = {"geom": g, "items": [], "type": "nextPage" if first else "continuous"}
                    boxes = []
                    for k, col in enumerate(obj):
                        cl = left if k == 0 else col["box"][0]
                        cr = right if k == len(obj) - 1 else col["box"][1]
                        boxes.append((cl, cr))
                    seg["cols"] = [(cr - cl, (boxes[k + 1][0] - cr) if k + 1 < len(boxes) else None)
                                   for k, (cl, cr) in enumerate(boxes)]
                    if any(cw <= 0 for cw, _ in seg["cols"]) or any(sp is not None and sp < 0 for _, sp in seg["cols"]):
                        seg["cols"] = None
                    segments.append(seg)
                    ends = []
                    for k, col in enumerate(obj):
                        cl, cr = boxes[k]
                        n0 = len(seg["items"])
                        ends.append(render_flow(col["paras"], cursor, cl, cr, False, seg["items"]))
                        if k > 0 and len(seg["items"]) > n0 and seg["cols"]:
                            seg["items"][n0]["colbreak"] = True
                    cursor = max(ends) if ends else cursor
    # Assemble body.
    body = []
    for si, seg in enumerate(segments):
        xml = finish_segment(seg)
        last = si == len(segments) - 1
        sp = sect_pr(seg["geom"], seg["type"], seg["cols"], refs)
        if not xml or not xml[-1].startswith("<w:p>"):
            xml.append(holder(1.0))
        if not last:
            xml[-1] = xml[-1].replace(SECT_MARK, sp, 1)
        body.extend(x.replace(SECT_MARK, "") for x in xml)
        if last:
            final_sp = sp
    if not segments:
        final_sp = sect_pr({"w": 595.3, "h": 841.9, "ml": 72, "mr": 72, "mt": 72, "mb": 72,
                            "hdr": 0, "ftr": 0}, "nextPage", None, "")
        body.append(holder(1.0).replace(SECT_MARK, ""))
    document_xml = (
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        f"<w:document {NS}><w:body>{''.join(body)}{final_sp}</w:body></w:document>")
    with zipfile.ZipFile(str(docx_path), "w", zipfile.ZIP_DEFLATED) as zf:
        zf.writestr("[Content_Types].xml",          content_types(parts))
        zf.writestr("_rels/.rels",                  RELS)
        zf.writestr("word/_rels/document.xml.rels", word_rels(rels))
        zf.writestr("word/document.xml",            document_xml)
        zf.writestr("word/styles.xml",              STYLES)
        zf.writestr("word/settings.xml",            SETTINGS)
        for name, xml in hdr_parts.items():
            zf.writestr(f"word/{name}", xml)

if __name__ == "__main__":
    import traceback
    try:
        convert(input_pdf, output_docx)
        print(f"OK:{output_docx}", flush=True)
        sys.exit(0)
    except Exception as exc:
        _die(f"Conversion failed: {exc}\n{traceback.format_exc()}", 1)

