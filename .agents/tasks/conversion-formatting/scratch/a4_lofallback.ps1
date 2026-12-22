$root = 'c:/xampp/htdocs/word-pdf-tool'
$base = "$root/.agents/tasks/conversion-formatting/scratch"
$out = "$base/a4"
New-Item -ItemType Directory -Force "$out/docx","$out/rt" | Out-Null
$soffice = 'C:\Program Files\LibreOffice\program\soffice.exe'
$prof = "file:///$base/lo_profile_a1"
$inputs = @("$root/tests/Fixtures/conversion/pdf/08_pdf_paragraphs.pdf","$root/tests/Fixtures/conversion/pdf/10_pdf_multicolumn.pdf","$root/tests/Fixtures/conversion/pdf/11_pdf_header_footer.pdf","$root/tests/Fixtures/conversion/pdf/09_pdf_complex_tables.pdf","C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf")
foreach ($f in $inputs) {
  & $soffice "-env:UserInstallation=$prof" --headless --norestore --nofirststartwizard --infilter="writer_pdf_import" --convert-to "docx:MS Word 2007 XML" --outdir "$out/docx" $f 2>&1 | Out-Null
}
Get-ChildItem "$out/docx/*.docx" | % {
  & $soffice "-env:UserInstallation=$prof" --headless --norestore --nofirststartwizard --convert-to pdf --outdir "$out/rt" $_.FullName 2>&1 | Out-Null
}
python "$base/docx_stats.py" "$out/docx" > "$out/stats.log" 2>&1
python "$base/an_dir.py" "$out/rt" 50 > "$out/an.log" 2>&1
"ALLDONE" | Out-File "$out/done.txt"
