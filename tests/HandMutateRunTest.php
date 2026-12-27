<?php

declare(strict_types=1);

namespace UAMS_Search\Tests;

use PHPUnit\Framework\TestCase;

use function UAMS_Search\HandMutation\finishedPattern;
use function UAMS_Search\HandMutation\runSuite;

require_once __DIR__.'/../scripts/hand-mutate.php';

/** How the hand-mutation runner (scripts/hand-mutate.php) reads the exit code, the failing test and the end of a run it starts. */
final class HandMutateRunTest extends TestCase
{
    public function test_a_run_reports_the_exit_code_the_failing_test_and_a_timeout(): void
    {
        $passed = runSuite('php -r "exit(0);"', 30);
        self::assertSame(0, $passed['code']);
        self::assertFalse($passed['timed_out']);

        $failed = runSuite('php -r "echo \"There was 1 failure:\n\n1) Foo\\Bar::test_it\nboom\n\"; exit(1);"', 30);
        self::assertSame(1, $failed['code']);
        self::assertSame('Foo\\Bar::test_it', $failed['killer']);

        $fatal = runSuite('php -r "echo \"PHP Fatal error: Uncaught RuntimeException: hand-mutation control\n\"; exit(255);"', 30);
        self::assertSame(255, $fatal['code']);
        self::assertSame('PHP Fatal error: Uncaught RuntimeException: hand-mutation control', $fatal['killer']);

        $stopped = runSuite('php -r "sleep(20);"', 1);
        self::assertTrue($stopped['timed_out']);
        self::assertNotSame(0, $stopped['code']);
        self::assertLessThan(10, $stopped['seconds']);
    }

    public function test_a_run_that_exits_with_status_zero_before_reporting_is_not_a_pass(): void
    {
        // A mutant such as `defined('ABSPATH') && exit` ends the suite with status 0 and no report.
        $silent = runSuite('php -r "exit(0);"', 30, '/^OK[ ,]/m');
        self::assertSame(125, $silent['code']);
        self::assertSame('The suite stopped before it reported a result.', $silent['killer']);

        $reported = runSuite('php -r "echo \"OK (3 tests, 5 assertions)\";"', 30, '/^OK[ ,]/m');
        self::assertSame(0, $reported['code']);

        self::assertMatchesRegularExpression(finishedPattern('php vendor/bin/pest --bail'), '  Tests:    4 failed, 7 passed (68 assertions)
');
        self::assertMatchesRegularExpression(finishedPattern('php tests/Integration/vendor/bin/phpunit --x'), 'OK, but incomplete, skipped, or risky tests!
');
        self::assertDoesNotMatchRegularExpression(finishedPattern('php tests/Integration/vendor/bin/phpunit --x'), 'FAILURES!
Tests: 3, Assertions: 4, Failures: 1.
');
        self::assertSame('', finishedPattern('php -r "exit(0);"'));
    }
}
