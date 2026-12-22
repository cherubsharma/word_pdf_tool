# Environment findings (conversion-formatting)

- OS/shell: Windows, PowerShell. Inline `python -c` / `php -r` break; use script files. Scripts need `powershell -NoProfile -ExecutionPolicy Bypass -File x.ps1`. Terminal output is often garbled; redirect to a file and read it.
- PHP: C:/xampp/php/php.exe
- soffice: `C:\Program Files\LibreOffice\program\soffice.exe`, product version 26.8.0.3. Not on PATH. Prints a harmless "Could not find platform independent libraries <prefix>" on stderr (PowerShell shows it as NativeCommandError; ignore).
- Python: only 3.15.0b3 at `C:\Users\DELL\AppData\Local\Programs\Python\Python315\python.exe` (`python` on PATH, `py` launcher present). Do NOT import lxml, python-docx, pdf2docx or other C-extension deps (lxml crashes 0xC0000005). Global Python not changed.
- pdfplumber: imports fine (0.11.10); opens the 31-page primary PDF.
- pdfplumber `page.to_image(resolution=60).save(...)` works (probe.png written, exit 0). This is the main way to render PDF pages to PNG, all pages.
- pdftoppm: NOT available. ImageMagick (magick) and Ghostscript (gs): not on PATH.
- LibreOffice PNG rendering: works headless (`--convert-to png`), tested on a .txt (Writer) and a PDF (Draw). It only renders the first page, so for multi-page checks convert DOCX to PDF with soffice, then render pages with pdfplumber. DOCX to PNG not tested directly (no DOCX fixture yet), expected to behave like the .txt case.
- Use an isolated profile: `-env:UserInstallation=file:///c:/.../scratch/lo_profile` to avoid clashing with other soffice instances.
- Real PDFs present:
  - C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf (31 pages, confirmed; primary)
  - C:/Users/DELL/Downloads/Annexure_VI_Filled_Draft_Cherub_Sharma.pdf (exists)
- Not done: no git changes, no commits, no migrate/seed, no DB access, no app code edits.
- Folders: `.agents/tasks/conversion-formatting/{fixtures,render,scratch}`. Scratch holds probe scripts, `lo_profile/`, `out/` and a copy `a.pdf`/`t.txt`.
