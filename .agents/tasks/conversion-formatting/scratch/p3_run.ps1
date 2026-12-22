param([string]$only = "")
$root = 'c:/xampp/htdocs/word-pdf-tool'
$base = "$root/.agents/tasks/conversion-formatting/scratch"
$out = "$base/p3"
New-Item -ItemType Directory -Force "$out/docx","$out/rt","$out/png" | Out-Null
$soffice = 'C:\Program Files\LibreOffice\program\soffice.exe'
$prof = "file:///$base/lo_profile_p3"
$inputs = @()
$inputs += Get-ChildItem "$root/tests/Fixtures/conversion/pdf/*.pdf" | % FullName
$inputs += 'C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf'
$inputs += 'C:/Users/DELL/Downloads/Annexure_VI_Filled_Draft_Cherub_Sharma.pdf'
$log = "$out/run.log"
"" | Out-File $log -Encoding utf8
foreach ($f in $inputs) {
  $stem = [IO.Path]::GetFileNameWithoutExtension($f)
  if ($only -and ($stem -notlike "*$only*")) { continue }
  $docx = "$out/docx/$stem.docx"
  "=== $stem" | Out-File $log -Append -Encoding utf8
  & python "$root/scripts/pdf_to_docx.py" $f $docx 2>&1 | Out-String | Out-File $log -Append -Encoding utf8
  Remove-Item "$out/rt/$stem.pdf" -ErrorAction SilentlyContinue
  & $soffice "-env:UserInstallation=$prof" --headless --norestore --nofirststartwizard --convert-to pdf --outdir "$out/rt" $docx 2>&1 | Out-Null
  & python "$base/p3_verify.py" $f $docx "$out/rt/$stem.pdf" "$out/png" 2>&1 | Out-String | Out-File $log -Append -Encoding utf8
}
"ALLDONE" | Out-File $log -Append -Encoding utf8
