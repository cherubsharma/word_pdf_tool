$b = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch'
$name = "$b/stamp_" + (Get-Date -Format 'HHmmss') + ".txt"
"now $(Get-Date -Format o)" | Out-File $name -Encoding utf8
Get-ChildItem $b -File | Sort-Object LastWriteTime -Descending | Select-Object -First 15 Name,Length,LastWriteTime | Format-Table -AutoSize | Out-String -Width 200 | Out-File $name -Append -Encoding utf8
Get-ChildItem "$b/p3" -File | Select-Object Name,Length,LastWriteTime | Format-Table -AutoSize | Out-String -Width 200 | Out-File $name -Append -Encoding utf8
Get-CimInstance Win32_Process | Where-Object { $_.Name -in @('php.exe','python.exe','soffice.bin','powershell.exe') } | Select-Object ProcessId,Name,CreationDate,CommandLine | Format-List | Out-String -Width 300 | Out-File $name -Append -Encoding utf8
