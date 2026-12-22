$s = "C:\Program Files\LibreOffice\program\soffice.exe"
$d = "c:\xampp\htdocs\word-pdf-tool\.agents\tasks\conversion-formatting\scratch"
"hello world" | Set-Content "$d\t.txt"
Copy-Item "C:\Users\DELL\Downloads\Annexure_VI_Filled_Draft_Cherub_Sharma.pdf" "$d\a.pdf"
& $s --headless "-env:UserInstallation=file:///$($d.Replace('\','/'))/lo_profile" --convert-to png --outdir "$d\out" "$d\t.txt" 2>&1 | Out-String
& $s --headless "-env:UserInstallation=file:///$($d.Replace('\','/'))/lo_profile" --convert-to png --outdir "$d\out" "$d\a.pdf" 2>&1 | Out-String
Get-ChildItem "$d\out" | Select Name,Length | Out-String
$p = Get-Command pdftoppm -ErrorAction SilentlyContinue; "pdftoppm: $p"
