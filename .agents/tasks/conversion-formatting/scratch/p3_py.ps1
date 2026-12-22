param([string]$script, [string]$log)
$s = 'c:/xampp/htdocs/word-pdf-tool/.agents/tasks/conversion-formatting/scratch'
& python "$s/$script" $args *> "$s/$log"
