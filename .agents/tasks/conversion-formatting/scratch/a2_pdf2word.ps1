$root = 'c:/xampp/htdocs/word-pdf-tool'
$base = "$root/.agents/tasks/conversion-formatting/scratch"
$out = "$base/a2"
New-Item -ItemType Directory -Force "$out/docx","$out/rt" | Out-Null
$soffice = 'C:\Program Files\LibreOffice\program\soffice.exe'
$prof = "file:///$base/lo_profile_a1"
$inputs = @()
$inputs += Get-ChildItem "$root/tests/Fixtures/conversion/pdf/*.pdf" | % FullName
$inputs += 'C:/Users/DELL/Downloads/draftofincomeaffidavitinmaintenancecase.pdf'
$inputs += 'C:/Users/DELL/Downloads/Annexure_VI_Filled_Draft_Cherub_Sharma.pdf'
$log = "$out/run.log"
"" | Out-File $log
foreach ($f in $inputs) {
  $stem = [IO.Path]::GetFileNameWithoutExtension($f)
  $docx = "$out/docx/$stem.docx"
  $sw = [Diagnostics.Stopwatch]::StartNew()
  & python "$root/scripts/pdf_to_docx.py" $f $docx 2>&1 | Out-String | Out-File $log -Append
  "$stem py $($sw.Elapsed.TotalSeconds)s" | Out-File $log -Append
  & $soffice "-env:UserInstallation=$prof" --headless --norestore --nofirststartwizard --convert-to pdf --outdir "$out/rt" $docx 2>&1 | Out-Null
  "$stem rt done $($sw.Elapsed.TotalSeconds)s" | Out-File $log -Append
}
"ALLDONE" | Out-File $log -Append
