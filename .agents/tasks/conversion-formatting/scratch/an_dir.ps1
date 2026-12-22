param([string]$dir, [string]$res = '50')
$s = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch'
& python "$s/an_dir.py" $dir $res > "$dir/an.log" 2>&1
