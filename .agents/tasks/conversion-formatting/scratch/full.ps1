$b = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting'
Set-Location -LiteralPath 'c:\xampp\htdocs\word-pdf-tool'
# Wait until no other artisan test run is active (temp_conversions assertions must not overlap).
while (@(Get-CimInstance Win32_Process -Filter "Name='php.exe'" | Where-Object { $_.CommandLine -like '*artisan*test*' }).Count -gt 0) {
  Start-Sleep -Seconds 5
}
& powershell -NoProfile -ExecutionPolicy Bypass -File "$b/scratch/run_tests.ps1" -out "$b/test-output.txt"
"START $(Get-Date -Format o) --testsuite=Feature" | Out-File "$b/scratch/feature-only.txt" -Encoding utf8
& C:/xampp/php/php.exe artisan test --testsuite=Feature 2>&1 | Out-File "$b/scratch/feature-only.txt" -Append -Encoding utf8
"EXIT:$LASTEXITCODE $(Get-Date -Format o)" | Out-File "$b/scratch/feature-only.txt" -Append -Encoding utf8
"full done $(Get-Date -Format o)" | Out-File "$b/scratch/full.log" -Encoding utf8
