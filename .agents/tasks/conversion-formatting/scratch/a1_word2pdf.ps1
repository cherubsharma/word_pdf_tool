$ErrorActionPreference = 'Continue'
$root = 'c:/xampp/htdocs/word-pdf-tool'
$base = "$root/.agents/tasks/conversion-formatting/scratch"
$out = "$base/a1"
New-Item -ItemType Directory -Force $out | Out-Null
$soffice = 'C:\Program Files\LibreOffice\program\soffice.exe'
$prof = "file:///$base/lo_profile_a1"
Get-ChildItem "$root/tests/Fixtures/conversion/word/*.docx" | ForEach-Object {
  $sw = [Diagnostics.Stopwatch]::StartNew()
  & $soffice "-env:UserInstallation=$prof" --headless --norestore --nofirststartwizard --convert-to pdf --outdir "$out" $_.FullName 2>&1 | Out-Null
  "$($_.Name) done in $($sw.Elapsed.TotalSeconds)s"
}
