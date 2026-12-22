$here = Split-Path -Parent $MyInvocation.MyCommand.Path
Get-Process soffice* -ErrorAction SilentlyContinue | Out-File "$here\v.log" -Encoding utf8
& python "$here\verify_fixtures.py" *>> "$here\v.log"
