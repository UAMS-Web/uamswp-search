<?php
// Runs each case against the old and the new includes folder, stopping a case that runs past 40 seconds.
foreach (['old' => $argv[1], 'new' => $argv[2]] as $name => $includes) {
    foreach (['silent', 'stderr-first', 'stderr-over', 'stdout-16m'] as $case) {
        $log = tmpfile();
        $start = microtime(true);
        $proc = proc_open([PHP_BINARY, __DIR__.'/probe.php', $includes, $case], [1 => $log, 2 => $log], $pipes);
        $end = 'ended';
        while (proc_get_status($proc)['running']) {
            if (microtime(true) - $start > 40) {
                proc_terminate($proc, 9);
                $end = 'STILL RUNNING, stopped by the probe';
                break;
            }
            usleep(20000);
        }
        $seconds = microtime(true) - $start;
        rewind($log);
        printf("PROBE %-7s %s %-12s %6.2fs %s: %s\n", PHP_OS_FAMILY, $name, $case, $seconds, $end, trim(substr((string) stream_get_contents($log), 0, 200)));
    }
}
