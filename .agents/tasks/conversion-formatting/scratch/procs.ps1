$o = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch/procs.txt'
Get-CimInstance Win32_Process | Where-Object { $_.Name -in @('php.exe','soffice.exe','soffice.bin','python.exe','cmd.exe') } |
  Select-Object ProcessId,ParentProcessId,Name,CreationDate,CommandLine | Format-List | Out-File -FilePath $o -Encoding utf8
Get-ChildItem 'c:/xampp/htdocs/word-pdf-tool/storage/app/temp_conversions' -Recurse | Select-Object FullName,LastWriteTime | Out-File -FilePath $o -Append -Encoding utf8
"DONE $(Get-Date -Format o)" | Out-File -FilePath $o -Append -Encoding utf8
