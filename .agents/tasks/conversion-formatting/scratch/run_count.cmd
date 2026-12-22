@echo off
set S=c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch
C:\xampp\php\php.exe %S%/count_pages.php %S%/a1 c:/xampp/htdocs/word-pdf-tool/tests/Fixtures/conversion/pdf C:/Users/DELL/Downloads > %S%/count.log 2> %S%/count.err
