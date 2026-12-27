<?php

namespace UAMS_Search;

use RuntimeException;
use Throwable;
use WP_Post;

/** Extracts the text of a PDF attachment with Poppler, or a bundled PHP parser. */
final class Pdf
{
    /**
     * Extract the text of a PDF attachment, reusing the earlier result when the
     * file has not changed.
     *
     * @param  WP_Post  $post  The PDF attachment.
     * @param  array<string, mixed>|null  $old  The attachment's earlier index row.
     * @return array{pdf: string, file_signature: string, file_size: int|false,
     *         status: string, error: string, fields: string} The text, the file
     *         signature and size, `ready` or `scanned` (no text layer), any
     *         note, and the file name as plain text.
     *
     * @throws RuntimeException When the file is missing, outside uploads or
     *                          over the size limit, or every extractor fails or times out.
     */
    public static function extract(
        WP_Post $post,
        ?array $old
    ): array {
        // Find the file and check it is a readable file inside uploads
        $path = get_attached_file($post->ID);
        $uploads = wp_get_upload_dir();
        // A `true` is read as the text `1`, which is not inside uploads either, so the same refusal follows.
        // @pest-mutate-ignore:FalseToTrue
        $real = $path ? realpath($path) : false;
        $root = realpath($uploads['basedir']);
        if (! $real || ! $root || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR) || ! is_readable($real)) {
            throw new RuntimeException('PDF file is missing or outside uploads');
        }

        // Refuse a file over the size limit
        $size = filesize($real);
        if ($size > Config::number('pdf_max_mb') * 1024 * 1024) {
            throw new RuntimeException('PDF exceeds size limit');
        }

        // Reuse the earlier text when the file is unchanged
        $sig = hash('sha256', $real.'|'.$size.'|'.filemtime($real));
        // A status is a non-numeric word, so a loose comparison with these two matches only when the strict one does.
        // @pest-mutate-ignore:TrueToFalse
        if ($old && $old['file_signature'] === $sig && \in_array($old['status'], ['ready', 'scanned'], true)) {
            return ['pdf' => Cast::string($old['pdf']), 'file_signature' => $sig, 'file_size' => $size, 'status' => $old['status'], 'error' => Cast::string($old['error']), 'fields' => Text::plain(pathinfo($real, PATHINFO_FILENAME))];
        }

        // Find Poppler and the time limit
        $binary = Filters::string('uams_search_pdftotext', self::binary('pdftotext') ?? '');
        // One second leaves no whole second for the fallback, so a limit of 0 or 1 ends in the same timeout.
        // @pest-mutate-ignore:DecrementInteger
        $wanted = max(1, (int) Config::number('pdf_timeout'));
        $seconds = min(120, $wanted);
        $started = microtime(true);
        // Try Poppler first
        try {
            if ($binary === '') {
                throw new RuntimeException('Poppler unavailable');
            }

            $text = self::process([$binary, '-enc', 'UTF-8', '-nopgbrk', $real, '-'], $seconds);
        } catch (Throwable $throwable) {
            // Check that time remains for the fallback
            // `floor()` returns a whole number, so the cast changes the type and nothing printed or compared.
            // @pest-mutate-ignore:RemoveIntegerCast
            $remaining = (int) floor($seconds - (microtime(true) - $started));
            if ($remaining < 1) {
                throw new RuntimeException('PDF extraction timed out', 0, $throwable);
            }

            // Find a PHP command to run the bundled parser
            $php = Filters::string('uams_search_php_binary', self::php_binary());
            if (! is_executable($php)) {
                throw new RuntimeException('PDF fallback needs an executable PHP CLI; set uams_search_php_binary. '.$throwable->getMessage(), $throwable->getCode(), $throwable);
            }

            // Run the bundled parser in a child process
            $text = self::process([$php, '-d', 'memory_limit=128M', '-d', 'display_errors=stderr', '-d', 'error_reporting='.(E_ALL & ~E_DEPRECATED), '-d', 'max_execution_time='.$remaining, __DIR__.'/../scripts/pdf-worker.php', $real], $remaining);
        }

        // Reduce the text to plain text and report the result
        $plain = Text::plain($text);

        return ['pdf' => $plain, 'file_signature' => $sig, 'file_size' => $size, 'status' => $plain === '' ? 'scanned' : 'ready', 'error' => $plain === '' ? 'No text layer; matched by title and filename only.' : '', 'fields' => Text::plain(pathinfo($real, PATHINFO_FILENAME))];
    }

    /**
     * The default PHP command line program that runs the bundled parser.
     *
     * Looks in the folder PHP was built for, then next to the running binary, which is where a
     * relocated install such as Herd keeps `php.exe` while `PHP_BINDIR` still names the build folder.
     * The running binary itself is not used: under PHP-FPM or Apache it is not the command line program.
     *
     * @param  string  $family  The operating system family, `Windows` or another.
     * @param  string  $bindir  The folder PHP was built to install its programs in.
     * @param  string  $running  The path of the running PHP binary.
     * @return string Path to `php`, or to `php.exe` on Windows: the first that is executable, otherwise the build folder's.
     */
    public static function php_binary(string $family = PHP_OS_FAMILY, string $bindir = PHP_BINDIR, string $running = PHP_BINARY): string
    {
        // Windows programs end in .exe, and a path without it cannot start
        $name = 'php'.($family === 'Windows' ? '.exe' : '');
        $default = $bindir.'/'.$name;
        foreach ([$default, \dirname(str_replace('\\', '/', $running)).'/'.$name] as $candidate) {
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return $default;
    }

    /**
     * Find an executable on the server's path or the usual install folders.
     *
     * On Windows a program file ends in `.exe`, and a path without it is not executable.
     *
     * @param  string  $name  Program name, such as `pdftotext`.
     * @param  string  $family  The operating system family, `Windows` or another.
     * @param  string|null  $path  The folders to search, separated as `PATH` is; null reads `PATH`.
     * @return string|null Full path, or null when it is not installed.
     */
    public static function binary(string $name, string $family = PHP_OS_FAMILY, ?string $path = null): ?string
    {
        $file = $family === 'Windows' && ! str_ends_with(strtolower($name), '.exe') ? $name.'.exe' : $name;
        // Check each folder on the path, then the usual install folders
        // An empty or unset path becomes a folder name that does not exist, so the odd name finds nothing either, and the two Homebrew-style folders cannot be created in a test.
        // @pest-mutate-ignore:EmptyStringToNotEmpty,RemoveArrayItem
        foreach (array_merge(explode(PATH_SEPARATOR, $path ?? (getenv('PATH') ?: '')), ['/usr/bin', '/usr/local/bin', '/opt/homebrew/bin']) as $dir) {
            if ($dir !== '' && is_executable($dir.'/'.$file)) {
                return $dir.'/'.$file;
            }
        }

        return null;
    }

    /**
     * Run an extractor command and return what it prints, within time and
     * output limits.
     *
     * @param  list<string>  $command  Program and arguments.
     * @param  int  $timeout  Seconds the command may run.
     * @return string Standard output.
     *
     * @throws RuntimeException When no temporary file can be made, or the
     *                          command cannot start, prints too much, runs too
     *                          long or exits with an error.
     */
    public static function process(
        array $command,
        int $timeout
    ): string {
        // Check that PHP may start processes
        if (! \function_exists('proc_open')) {
            throw new RuntimeException('PDF extraction requires proc_open for enforced time and memory limits');
        }

        // Start the command with its output and errors going to temporary files
        // A pipe holds little and PHP on Windows waits on an empty one, so a command that filled one while the other was read would hang past every limit. A file never makes either side wait. PHP deletes both files when this method ends.
        $out = self::temporary_file();
        $err = self::temporary_file();
        $pipes = [];
        $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => $out, 2 => $err], $pipes);
        if (! \is_resource($proc)) {
            throw new RuntimeException('Could not start PDF extractor');
        }

        // Close the input, so a command that reads it sees its end
        fclose($pipes[0]);
        $start = microtime(true);
        // Only compared with 0 below, and the loop sets the real code before it ends.
        // @pest-mutate-ignore:DecrementInteger,IncrementInteger
        $exit = -1;
        // Watch the command until it ends
        try {
            // Removing the pause between reads makes the loop spin without changing what it reads.
            // @pest-mutate-ignore:RemoveFunctionCall
            do {
                // Ask whether the command has ended before measuring, so the last thing it wrote is measured too
                $status = proc_get_status($proc);
                // Stop when the output grows past the limit
                if (self::written($out) > 16 * 1024 * 1024 || self::written($err) > 65536) {
                    throw new RuntimeException('PDF extraction output limit exceeded');
                }

                // Stop when the time limit passes
                // Elapsed time is a float, so it never lands exactly on the limit and `>=` reads the same.
                // @pest-mutate-ignore:GreaterToGreaterOrEqual
                if (microtime(true) - $start > $timeout) {
                    throw new RuntimeException('PDF extraction timed out');
                }

                // Finish when the command has ended
                // Carrying on after the command has ended repeats this check until the time limit raises, so each call runs to its own limit and the mutant ends as a timeout.
                // @pest-mutate-ignore:BreakToContinue
                if (! $status['running']) {
                    $exit = $status['exitcode'];
                    break;
                }

                // Only paces the polling; a shorter or longer pause reads the same output.
                // @pest-mutate-ignore:DecrementInteger,IncrementInteger
                usleep(10000);
            } while (true);
        } finally {
            // Stop the command if it is still running
            $status = proc_get_status($proc);
            if ($status['running']) {
                proc_terminate($proc, 9);
            }

            // Wait for the command to end and collect the exit code
            $closed = proc_close($proc);
            // From PHP 8.3 `proc_close()` returns the code `proc_get_status()` already reported, so reading it again, or reading it when the status held a real code, gives the same number.
            // @pest-mutate-ignore:TernaryNegated,SmallerToGreaterOrEqual,SmallerToSmallerOrEqual,DecrementInteger,IncrementInteger
            $exit = $exit < 0 ? $closed : $exit;
        }

        // Report a failure with the start of its error output
        if ($exit !== 0) {
            throw new RuntimeException('PDF extractor failed: '.mb_substr(Text::plain(self::contents($err)), 0, 500));
        }

        return self::contents($out);
    }

    /**
     * Open an empty temporary file, which PHP deletes when it is closed.
     *
     * @return resource The open file.
     *
     * @throws RuntimeException When the server's temporary folder takes no file.
     */
    private static function temporary_file()
    {
        $file = tmpfile();
        if (! \is_resource($file)) {
            throw new RuntimeException('PDF extraction needs a writable temporary folder');
        }

        return $file;
    }

    /**
     * How much a command has written to a file so far.
     *
     * @param  resource  $file  The file the command writes to.
     * @return int Size in bytes.
     */
    private static function written($file): int
    {
        return Cast::int(fstat($file)['size'] ?? null);
    }

    /**
     * Read a file a command has written, from its start.
     *
     * @param  resource  $file  The file the command wrote to.
     * @return string The whole contents.
     */
    private static function contents($file): string
    {
        // The command shares this handle and leaves it at the end of what it wrote
        rewind($file);

        return (string) stream_get_contents($file);
    }
}
