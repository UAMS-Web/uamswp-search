<?php

declare(strict_types=1);

namespace UAMS_Search\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use UAMS_Search\Pdf;

/** What `Pdf::process()` returns, refuses and reports for a command that ends or prints too much. Its time limit is in `PdfTimeLimitTest`. */
final class PdfProcessTest extends TestCase
{
    public function test_poppler_extracts_real_pdf(): void
    {
        $bin = Pdf::binary('pdftotext');
        if (! $bin) {
            self::markTestSkipped('Poppler is not installed');
        }

        $text = Pdf::process([$bin, '-enc', 'UTF-8', __DIR__.'/../fixtures/text.pdf', '-'], 5);
        self::assertStringContainsString('Cardiology PDF sentinel', $text);
    }

    public function test_bundled_php_parser_extracts_real_pdf(): void
    {
        $text = Pdf::process([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting='.(E_ALL & ~E_DEPRECATED), __DIR__.'/../scripts/pdf-worker.php', __DIR__.'/../fixtures/text.pdf'], 5);
        self::assertStringContainsString('Cardiology PDF sentinel', $text);
        self::assertStringNotContainsString('Deprecated', $text);
    }

    public function test_image_only_pdf_has_no_text(): void
    {
        $text = Pdf::process([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'error_reporting='.(E_ALL & ~E_DEPRECATED), __DIR__.'/../scripts/pdf-worker.php', __DIR__.'/../fixtures/scanned.pdf'], 5);
        self::assertSame('', trim($text));
    }

    public function test_memory_failure_does_not_kill_parent(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('PDF extractor failed');
        Pdf::process([PHP_BINARY, '-d', 'memory_limit=16M', '-d', 'display_errors=stderr', '-r', '$s = str_repeat("x", 64 * 1024 * 1024);'], 5);
    }

    public function test_a_clean_exit_returns_what_the_command_printed(): void
    {
        self::assertSame('hello', Pdf::process([PHP_BINARY, '-r', 'echo "hello";'], 5));
    }

    public function test_a_command_that_cannot_start_is_reported(): void
    {
        // proc_open warns when the program is missing; the warning is part of what is pinned here
        $warning = '';
        set_error_handler(static function (int $no, string $msg) use (&$warning): bool {
            $warning = $msg;

            return true;
        });
        try {
            Pdf::process(['/no/such/uams-search-program'], 5);
            self::fail('A program that cannot start must raise.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('Could not start PDF extractor', $runtimeException->getMessage());
        } finally {
            restore_error_handler();
        }

        self::assertNotSame('', $warning);
    }

    public function test_the_command_gets_no_input_and_sees_the_end_of_it(): void
    {
        // A program that reads its input to the end only finishes when the pipe to it is closed
        self::assertSame('done', Pdf::process([PHP_BINARY, '-r', 'stream_get_contents(STDIN); echo "done";'], 5));
    }

    public function test_a_failure_reports_the_first_500_characters_of_the_error_output(): void
    {
        try {
            Pdf::process([PHP_BINARY, '-r', 'fwrite(STDERR, "A".str_repeat("b", 599)); exit(1);'], 5);
            self::fail('A non-zero exit must raise.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('PDF extractor failed: A'.str_repeat('b', 499), $runtimeException->getMessage());
        }
    }

    public function test_too_much_error_output_stops_the_command(): void
    {
        $this->expectExceptionMessage('PDF extraction output limit exceeded');
        Pdf::process([PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("x", 70000)); usleep(3000000);'], 10);
    }

    public function test_error_output_from_several_writes_adds_up_to_the_limit(): void
    {
        try {
            Pdf::process([PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("x", 40000)); usleep(300000); fwrite(STDERR, str_repeat("x", 40000)); usleep(3000000);'], 4);
            self::fail('80000 bytes of error output is over the limit.');
        } catch (RuntimeException $runtimeException) {
            self::assertSame('PDF extraction output limit exceeded', $runtimeException->getMessage());
        }
    }

    public function test_error_output_is_limited_to_65536_bytes_exactly(): void
    {
        self::assertSame('ok', Pdf::process([PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("x", 65536)); echo "ok";'], 5));

        $this->expectExceptionMessage('PDF extraction output limit exceeded');
        Pdf::process([PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("x", 65537)); echo "ok";'], 5);
    }

    public function test_output_is_limited_to_16_mebibytes_exactly(): void
    {
        $limit = 16 * 1024 * 1024;
        self::assertSame($limit, \strlen(Pdf::process([PHP_BINARY, '-r', 'echo str_repeat("x", 16 * 1024 * 1024);'], 20)));

        $this->expectExceptionMessage('PDF extraction output limit exceeded');
        Pdf::process([PHP_BINARY, '-r', 'echo str_repeat("x", 16 * 1024 * 1024 + 1);'], 20);
    }

    public function test_error_output_written_before_any_text_does_not_hold_the_command_up(): void
    {
        // More than a Windows pipe holds, written while nothing has reached standard output: reading one pipe and then the other waited here on both sides (#407)
        self::assertSame('done', Pdf::process([PHP_BINARY, '-r', 'fwrite(STDERR, str_repeat("x", 60000)); echo "done";'], 5));
    }
}
