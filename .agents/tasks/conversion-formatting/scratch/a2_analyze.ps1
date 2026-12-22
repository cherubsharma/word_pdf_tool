$s = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch'
& python "$s/docx_stats.py" "$s/a2/docx" > "$s/a2/stats.log" 2>&1
& python "$s/a2_analyze.py" > "$s/a2/analyze.log" 2>&1
"DONE" | Out-File "$s/a2/analyze.log" -Append
