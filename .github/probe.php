<?php
// Usage: php probe.php <includes folder> <case>. Runs one command through Pdf::process() and says how it ended.
require $argv[1].'/autoload.php';
$cases = [
    'silent' => ['usleep(3000000); echo "late";', 1],
    'stderr-first' => ['fwrite(STDERR, str_repeat("x", 60000)); echo "done";', 5],
    'stderr-over' => ['fwrite(STDERR, str_repeat("x", 70000)); usleep(3000000);', 10],
    'stdout-16m' => ['echo str_repeat("x", 16 * 1024 * 1024); usleep(300000);', 20],
];
[$code, $limit] = $cases[$argv[2]];
try {
    echo strlen(UAMS_Search\Pdf::process([PHP_BINARY, '-r', $code], $limit)), ' bytes returned';
} catch (Throwable $e) {
    echo $e->getMessage();
}
