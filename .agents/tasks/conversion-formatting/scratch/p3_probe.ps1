$s = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch'
$f = 'c:/xampp/htdocs/word-pdf-tool/tests/Fixtures/conversion/pdf'
python "$s/p3_probe.py" 'C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf' '1,2,11' > "$s/p3_aff.log" 2>&1
python "$s/p3_probe.py" 'C:/Users/DELL/Downloads/Annexure_VI_Filled_Draft_Cherub_Sharma.pdf' > "$s/p3_ann.log" 2>&1
python "$s/p3_probe.py" "$f/08_pdf_paragraphs.pdf" '1' > "$s/p3_08.log" 2>&1
python "$s/p3_probe.py" "$f/09_pdf_complex_tables.pdf" > "$s/p3_09.log" 2>&1
python "$s/p3_probe.py" "$f/10_pdf_multicolumn.pdf" '1' > "$s/p3_10.log" 2>&1
python "$s/p3_probe.py" "$f/11_pdf_header_footer.pdf" > "$s/p3_11.log" 2>&1
python "$s/p3_probe.py" "$f/12_pdf_mixed_fonts.pdf" > "$s/p3_12.log" 2>&1
"DONE" > "$s/p3_probe.done"
