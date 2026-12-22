$r = "c:\xampp\htdocs\word-pdf-tool\.agents\tasks\conversion-formatting\render"
$f = "c:\xampp\htdocs\word-pdf-tool\tests\Fixtures\conversion\pdf"
$log = "c:\xampp\htdocs\word-pdf-tool\.agents\tasks\conversion-formatting\scratch\check_helpers.log"
& python "$r\compare_pdf.py" "$f\11_pdf_header_footer.pdf" *> $log
& python "$r\compare_pdf.py" "$f\10_pdf_multicolumn.pdf" --brief *>> $log
& python "$r\render_pages.py" --count "$f\11_pdf_header_footer.pdf" *>> $log
& python "$r\render_pages.py" "$f\11_pdf_header_footer.pdf" "c:\xampp\htdocs\word-pdf-tool\.agents\tasks\conversion-formatting\scratch\render_test" *>> $log
Get-ChildItem "c:\xampp\htdocs\word-pdf-tool\.agents\tasks\conversion-formatting\scratch\render_test" | Select-Object Name,Length | Out-String *>> $log
