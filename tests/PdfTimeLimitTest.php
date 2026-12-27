<?php

declare(strict_types=1);

namespace UAMS_Search\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use UAMS_Search\Pdf;

/** `Pdf::process()` stops a command at its time limit. Each case waits a whole second, so they have a class of their own. */
final class PdfTimeLimitTest extends TestCase
{
    public function test_timeout_actually_stops_child(): void
    {
        $start = microtime(true);
        try {
            Pdf::process([PHP_BINARY, '-r', 'usleep(3000000); echo "too late";'], 1);
            self::fail('Child was not stopped');
        } catch (RuntimeException $runtimeException) {
            self::assertStringContainsString('timed out', $runtimeException->getMessage());
        }

        self::assertLessThan(2.5, microtime(true) - $start);
    }

    public function test_a_command_that_ignores_the_gentle_signals_is_still_stopped_at_the_limit(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The command is a shell script that ignores signals, which Windows does not have.');
        }

        $start = microtime(true);
        try {
            // The shell ignores the signals a lower or higher number than 9 would send, so only a kill ends it
            Pdf::process(['/bin/sh', '-c', 'trap "" 8 10 15; sleep 4'], 1);
            self::fail('The command must be stopped.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('PDF extraction timed out', $runtimeException->getMessage());
        }

        self::assertLessThan(2.5, microtime(true) - $start);
    }
}
