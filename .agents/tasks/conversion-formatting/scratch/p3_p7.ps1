$s = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch'
"start" | Out-File "$s/p3_p7_marker.txt"
& python "$s/p3_p7.py" *> "$s/p3_p7.log"
"end $LASTEXITCODE" | Out-File "$s/p3_p7_marker.txt" -Append
