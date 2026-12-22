$s = "c:\xampp\htdocs\word-pdf-tool\.agents\tasks\conversion-formatting\scratch"
$w = "c:\xampp\htdocs\word-pdf-tool\tests\Fixtures\conversion\word"
$so = "C:\Program Files\LibreOffice\program\soffice.exe"
$log = "$s\check_07.log"
"start" | Out-File $log
foreach ($n in "05_header_footer_page_numbers", "06_page_breaks_blank_page", "07_margins_page_sizes") {
  & $so "-env:UserInstallation=file:///c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/lo_profile" --headless --convert-to pdf --outdir "$s\out" "$w\$n.docx" 2>$null | Out-Null
  & python "c:\xampp\htdocs\word-pdf-tool\.agents\tasks\conversion-formatting\render\compare_pdf.py" "$s\out\$n.pdf" *>> $log
}
