Set-Location -LiteralPath 'c:\xampp\htdocs\word-pdf-tool'
& python 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/zipper_check.py' 2>&1 | Out-File -FilePath 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/zipper_check.log' -Encoding utf8
"EXIT:$LASTEXITCODE" | Out-File -FilePath 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/zipper_check.log' -Append -Encoding utf8
