Set-Location 'c:/xampp/htdocs/word-pdf-tool'
& 'C:/xampp/php/php.exe' artisan test *> 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/p3_full.log'
"EXIT $LASTEXITCODE" | Out-File -Append 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/p3_full.log'
