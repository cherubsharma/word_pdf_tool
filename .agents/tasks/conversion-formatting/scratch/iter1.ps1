$base = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch'
Set-Location -LiteralPath 'c:\xampp\htdocs\word-pdf-tool'
"iter1 start $(Get-Date -Format o)" | Out-File "$base/iter1.log" -Encoding utf8
& python "$base/zipper_check.py" 2>&1 | Out-File "$base/zipper_check.log" -Encoding utf8
"zipper done $(Get-Date -Format o)" | Out-File "$base/iter1.log" -Append -Encoding utf8
& powershell -NoProfile -ExecutionPolicy Bypass -File "$base/p3_run.ps1"
"p3 done $(Get-Date -Format o)" | Out-File "$base/iter1.log" -Append -Encoding utf8
& powershell -NoProfile -ExecutionPolicy Bypass -File "$base/run_tests.ps1" -filter 'FormattingTest|PdfToWordConversionTest' -out "$base/new-tests.txt"
"tests done $(Get-Date -Format o)" | Out-File "$base/iter1.log" -Append -Encoding utf8
