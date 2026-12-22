param([string]$filter = "", [string]$out = "c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/test-output.txt")
Set-Location -LiteralPath 'c:\xampp\htdocs\word-pdf-tool'
$running = @(Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -like '*artisan*test*' })
if ($running.Count -gt 0) {
  "ABORT: another artisan test run is active: $($running.ProcessId -join ',')" | Out-File -FilePath $out -Encoding utf8
  exit 1
}
"START $(Get-Date -Format o) filter=[$filter]" | Out-File -FilePath $out -Encoding utf8
if ($filter -ne "") {
  & C:/xampp/php/php.exe artisan test "--filter=$filter" 2>&1 | Out-File -FilePath $out -Append -Encoding utf8
} else {
  & C:/xampp/php/php.exe artisan test 2>&1 | Out-File -FilePath $out -Append -Encoding utf8
}
"EXIT:$LASTEXITCODE $(Get-Date -Format o)" | Out-File -FilePath $out -Append -Encoding utf8
