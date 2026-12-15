<?php

declare(strict_types=1);

/*
 * Test runner and assertions (D16). Loaded only by the CLI (`peirce test`), never by the HTTP bootstrap.
 *
 * A test file returns an array of `description => static fn(): void`.
 * A failed assertion throws AssertionError (outcome "fail"); any other exception is an "error".
 *
 * A result row, as returned by test_run():
 * array{file: string, name: string, status: 'pass'|'fail'|'error', message: string, where: string}
 */

/** Fails unless $actual is identical (===) to $expected. */
function test_assert_same(mixed $expected, mixed $actual, string $message = ''): void
{
    if ($expected !== $actual) {
        throw new AssertionError(test_failure_message(
            $message,
            'expected ' . test_export($expected) . ', got ' . test_export($actual),
        ));
    }
}

/** Fails unless $condition is true. */
function test_assert_true(bool $condition, string $message = ''): void
{
    if (!$condition) {
        throw new AssertionError(test_failure_message($message, 'condition is false'));
    }
}

/** Fails unless $haystack contains $needle. */
function test_assert_contains(string $needle, string $haystack, string $message = ''): void
{
    if (!str_contains($haystack, $needle)) {
        throw new AssertionError(test_failure_message(
            $message,
            test_export($needle) . ' not found in ' . test_export($haystack),
        ));
    }
}

/**
 * Fails unless $fn throws an exception of class $class (or a subclass).
 * Returns the exception, so its message can be checked.
 *
 * @template T of Throwable
 * @param class-string<T> $class
 * @return T
 */
function test_assert_throws(string $class, callable $fn, string $message = ''): Throwable
{
    try {
        $fn();
    } catch (Throwable $thrown) {
        if ($thrown instanceof $class) {
            return $thrown;
        }
        throw new AssertionError(test_failure_message(
            $message,
            "expected $class, got " . $thrown::class . ': ' . $thrown->getMessage(),
        ));
    }
    throw new AssertionError(test_failure_message($message, "expected $class, nothing was thrown"));
}

function test_failure_message(string $message, string $detail): string
{
    return $message === '' ? $detail : "$message: $detail";
}

/** Compact, readable representation of a value, on a single line. */
function test_export(mixed $value): string
{
    return var_export($value, true)
        |> (static fn(string $s): string => preg_replace('/\s+/', ' ', $s));
}

/**
 * Test files to run, in alphabetical order.
 * Directories are searched recursively for `*_test.php`; a file given explicitly is used as is.
 *
 * @param list<string> $paths
 * @return list<string>
 */
function test_files(array $paths): array
{
    $files = [];
    foreach ($paths as $path) {
        if (is_file($path)) {
            $files[] = $path;
            continue;
        }
        if (!is_dir($path)) {
            throw new InvalidArgumentException("Test path does not exist: $path");
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (str_ends_with($file->getFilename(), '_test.php')) {
                $files[] = $file->getPathname();
            }
        }
    }
    $files = array_values(array_unique($files));
    sort($files);
    return $files;
}

/**
 * Loads a test file and checks its shape.
 *
 * @return array<string, Closure>
 */
function test_load(string $file): array
{
    $cases = require $file;
    if (!is_array($cases)) {
        throw new UnexpectedValueException("$file must return an array of description => closure");
    }
    foreach ($cases as $name => $case) {
        if (!is_string($name) || !$case instanceof Closure) {
            throw new UnexpectedValueException("$file: every entry must be description => closure");
        }
    }
    return $cases;
}

/**
 * Runs a single test case. The exception is not hidden: it becomes the outcome of the test.
 *
 * @return array{status: 'pass'|'fail'|'error', message: string, where: string}
 */
function test_run_case(Closure $case): array
{
    try {
        $case();
        return ['status' => 'pass', 'message' => '', 'where' => ''];
    } catch (AssertionError $failure) {
        return ['status' => 'fail', 'message' => $failure->getMessage(), 'where' => test_where($failure)];
    } catch (Throwable $error) {
        return [
            'status' => 'error',
            'message' => $error::class . ': ' . $error->getMessage(),
            'where' => $error->getFile() . ':' . $error->getLine(),
        ];
    }
}

/**
 * Where the assertion failed in the test: the first stack frame outside this library.
 */
function test_where(Throwable $failure): string
{
    $frames = [['file' => $failure->getFile(), 'line' => $failure->getLine()], ...$failure->getTrace()];
    foreach ($frames as $frame) {
        if (isset($frame['file']) && $frame['file'] !== __FILE__) {
            return $frame['file'] . ':' . $frame['line'];
        }
    }
    return $failure->getFile() . ':' . $failure->getLine();
}

/**
 * Runs every test case of the given files.
 * A file that fails to load produces a single "error" result.
 *
 * @param list<string> $files
 * @return list<array{file: string, name: string, status: 'pass'|'fail'|'error', message: string, where: string}>
 */
function test_run(array $files): array
{
    $results = [];
    foreach ($files as $file) {
        $loaded = test_run_case(static function () use ($file, &$cases): void {
            $cases = test_load($file);
        });
        if ($loaded['status'] !== 'pass') {
            $results[] = ['file' => $file, 'name' => '(loading the file)', ...$loaded, 'status' => 'error'];
            continue;
        }
        foreach ($cases as $name => $case) {
            $results[] = ['file' => $file, 'name' => $name, ...test_run_case($case)];
        }
    }
    return $results;
}

/**
 * Runs each file in its own process (`$peirce test --results`), $jobs at a time: a file's logs and state stay in its
 * process, and the files do not wait for one another. $done is called as each file ends, with its results and the
 * seconds it took. The results come back in the order of $files. What a file's process printed (its logs) is kept,
 * as `output` of its first result that does not pass, only when something fails.
 *
 * @param list<string> $files
 * @param ?Closure(string, list<array<string, string>>, float): void $done
 * @return list<array{file: string, name: string, status: 'pass'|'fail'|'error', message: string, where: string, output?: string}>
 */
function test_run_parallel(array $files, string $peirce, int $jobs, ?Closure $done = null): array
{
    $dir = sys_get_temp_dir() . '/peirce-test-run-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    try {
        $queue = $files;
        $running = [];
        $results = [];
        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < max(1, $jobs)) {
                $i = (int) array_key_first($queue);
                $file = $queue[$i];
                unset($queue[$i]);
                $process = proc_open(
                    [PHP_BINARY, 'php-cli', $peirce, 'test', '--results', "$dir/$i.json", $file], // PHP_BINARY is frankenphp
                    [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$dir/$i.log", 'a'], 2 => ['file', "$dir/$i.log", 'a']],
                    $pipes,
                );
                $running[$i] = ['process' => $process, 'file' => $file, 'start' => microtime(true)];
            }
            foreach ($running as $i => $run) {
                if (proc_get_status($run['process'])['running']) {
                    continue;
                }
                proc_close($run['process']);
                unset($running[$i]);
                $results[$i] = test_file_results($run['file'], "$dir/$i.json", "$dir/$i.log");
                if ($done !== null) {
                    $done($run['file'], $results[$i], microtime(true) - $run['start']);
                }
            }
            if ($running !== []) {
                usleep(20_000);
            }
        }
        ksort($results);
        return array_merge(...array_values($results));
    } finally {
        test_remove_dir($dir);
    }
}

/** Lines of a file's output kept in the report when it fails. */
const TEST_OUTPUT_LINES = 20;

/**
 * The results a file's process wrote to $json, with the end of its output ($log) on the first one that does not pass;
 * a single error if the process ended without writing them.
 *
 * @return list<array{file: string, name: string, status: 'pass'|'fail'|'error', message: string, where: string, output?: string}>
 */
function test_file_results(string $file, string $json, string $log): array
{
    $output = is_file($log)
        ? implode("\n", array_slice(explode("\n", rtrim((string) file_get_contents($log))), -TEST_OUTPUT_LINES))
        : '';
    if (!is_file($json)) {
        return [['file' => $file, 'name' => '(the test process)', 'status' => 'error', 'message' => 'The process ended without results', 'where' => '', 'output' => $output]];
    }
    $results = json_decode((string) file_get_contents($json), true, flags: JSON_THROW_ON_ERROR);
    $failed = array_find_key($results, static fn(array $r): bool => $r['status'] !== 'pass');
    if ($failed !== null && $output !== '') {
        $results[$failed]['output'] = $output;
    }
    return $results;
}

/**
 * Text report: details of the failures and a final summary.
 *
 * @param list<array{file: string, name: string, status: 'pass'|'fail'|'error', message: string, where: string}> $results
 */
function test_report(array $results, string $root = '', ?float $seconds = null): string
{
    $relative = static fn(string $path): string =>
        $root !== '' && str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;

    $counts = ['pass' => 0, 'fail' => 0, 'error' => 0];
    $lines = [];
    foreach ($results as $result) {
        $counts[$result['status']]++;
        if ($result['status'] === 'pass') {
            continue;
        }
        $lines[] = strtoupper($result['status']) . '  ' . $relative($result['file']) . ' › ' . $result['name'];
        $lines[] = '      ' . $result['message'];
        if ($result['where'] !== '') {
            $lines[] = '      at ' . $relative($result['where']);
        }
        if (($result['output'] ?? '') !== '') {
            $lines[] = '      output of the file (last lines):';
            foreach (explode("\n", $result['output']) as $line) {
                $lines[] = '        ' . $line;
            }
        }
        $lines[] = '';
    }
    $lines[] = sprintf(
        '%d tests: %d passed, %d failed, %d errors',
        count($results),
        $counts['pass'],
        $counts['fail'],
        $counts['error'],
    ) . ($seconds === null ? '' : sprintf(' in %.1f s', $seconds));
    return implode(PHP_EOL, $lines) . PHP_EOL;
}

/**
 * Overall outcome for the CLI: 0 if every test passes (and there is at least one), 1 otherwise.
 *
 * @param list<array{file: string, name: string, status: 'pass'|'fail'|'error', message: string, where: string}> $results
 */
function test_exit_code(array $results): int
{
    if ($results === []) {
        return 1;
    }
    return array_all($results, static fn(array $r): bool => $r['status'] === 'pass') ? 0 : 1;
}

/*
 * HTTP integration tests (D16): FrankenPHP with Caddyfile.dev, on a free port of 127.0.0.1,
 * with a temporary, fully migrated database. The server starts on the first request and stops when the run ends.
 */

/**
 * The test server, started once per process.
 *
 * @return array{url: string, db: string, log: string}
 */
function test_http_server(): array
{
    static $server = null;
    if ($server !== null) {
        return $server;
    }

    $root = config_root();
    if (!is_file($root . '/public/css/style.css')) {
        // Every page links it (view_asset()): without it each request would be a 500, and each test a puzzling failure.
        throw new RuntimeException('public/css/style.css is missing: build it with `tailwindcss -i input.css -o public/css/style.css --minify`');
    }
    $port = test_free_port();
    // Everything in a temporary directory: database, log and Caddy's data (otherwise Caddy would write
    // its config autosave and storage to ~/.config and ~/.local/share, the ones used in development).
    $dir = sys_get_temp_dir() . '/peirce-test-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $db = $dir . '/test.sqlite';
    $log = $dir . '/server.log';
    // The modules' own test variables (module.php, D38) come before the core ones, which they cannot override.
    $moduleEnv = array_merge(...array_map(static fn(string $m): array => config_module($root, $m)['test_env'], PEIRCE_MODULES));
    $env = [
        ...getenv(),
        ...$moduleEnv,
        'PEIRCE_ADDRESS' => "http://127.0.0.1:$port",
        'PEIRCE_ADMIN' => 'off',
        'DB_PATH' => $db,
        'APP_URL' => "http://127.0.0.1:$port",
        // Development, like Caddyfile.dev: the tests use the styleguide and the htmx demo. Production is tested with test_php().
        'APP_ENV' => 'development',
        // Emails go to the log, where tests read them.
        'MAIL_URL' => 'log://',
        'MAIL_FROM' => 'noreply@peirce.test',
        'XDG_CONFIG_HOME' => $dir,
        'XDG_DATA_HOME' => $dir,
    ];
    migrate_run(db_connect($db), migrate_files(migrate_sources($root, PEIRCE_MODULES)));
    $process = proc_open(
        [PHP_BINARY, 'run', '--config', $root . '/Caddyfile.dev'], // PHP_BINARY is frankenphp
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
        $pipes,
        $root,
        $env,
    );
    register_shutdown_function(static function () use ($process, $dir): void {
        proc_terminate($process);
        proc_close($process);
        test_remove_dir($dir);
    });

    $deadline = microtime(true) + 15;
    while (!test_port_open($port)) {
        if (microtime(true) > $deadline || !proc_get_status($process)['running']) {
            throw new RuntimeException("The test server did not start:\n" . file_get_contents($log));
        }
        usleep(50_000);
    }
    return $server = ['url' => "http://127.0.0.1:$port", 'db' => $db, 'log' => $log];
}

/** Deletes a directory and its contents. Only for the tests' temporary directories. */
function test_remove_dir(string $dir): void
{
    if (!str_starts_with($dir, sys_get_temp_dir() . '/peirce-test-')) {
        throw new InvalidArgumentException("Not a temporary test directory: $dir");
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
}

/** A free TCP port on 127.0.0.1, chosen by the operating system. */
function test_free_port(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    return $port;
}

function test_port_open(int $port): bool
{
    $connection = @fsockopen('127.0.0.1', $port, timeout: 0.2);
    if ($connection === false) {
        return false;
    }
    fclose($connection);
    return true;
}

/**
 * HTTP request to the test server. Redirects are not followed; header names are lowercase
 * and repeated headers are joined into a single value.
 *
 * @param array<string, string> $headers
 * @return array{status: int, headers: array<string, string>, body: string}
 */
function test_http(string $method, string $path, array $headers = [], string $body = ''): array
{
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => array_map(static fn(string $name, string $value): string => "$name: $value", array_keys($headers), $headers),
        'content' => $body,
        'ignore_errors' => true,
        'follow_location' => 0,
        'timeout' => 10,
    ]]);
    $responseBody = file_get_contents(test_http_server()['url'] . $path, false, $context);
    $raw = http_get_last_response_headers() ?? [];

    $status = (int) (explode(' ', $raw[0] ?? '', 3)[1] ?? 0);
    $responseHeaders = [];
    foreach (array_slice($raw, 1) as $line) {
        [$name, $value] = explode(':', $line, 2) + [1 => ''];
        $name = strtolower(trim($name));
        // Repeated headers are joined with ", " (RFC 9110); Set-Cookie with "\n", since its values contain commas.
        $separator = $name === 'set-cookie' ? "\n" : ', ';
        $responseHeaders[$name] = isset($responseHeaders[$name]) ? $responseHeaders[$name] . $separator . trim($value) : trim($value);
    }
    return ['status' => $status, 'headers' => $responseHeaders, 'body' => (string) $responseBody];
}

/** Logs written so far by the test server (FrankenPHP's stdout and stderr). */
function test_http_log(): string
{
    return (string) file_get_contents(test_http_server()['log']);
}

/**
 * Log lines of the test server, decoded from JSON. Field order in the JSON is not fixed:
 * tests compare fields, not text.
 *
 * @return list<array<string, mixed>>
 */
function test_http_log_entries(): array
{
    $lines = array_filter(explode("\n", test_http_log()), static fn(string $l): bool => str_starts_with($l, '{'));
    return array_values(array_map(static fn(string $l): array => json_decode($l, true, flags: JSON_THROW_ON_ERROR), $lines));
}

/**
 * Runs PHP code in a separate process, with the project root as working directory.
 * Use it for anything that touches process state (memoization, handlers, exit code).
 * It uses a temporary file rather than `php-cli -r`, which does not call the exception handler.
 *
 * @param array<string, string> $env additional environment variables
 * @return array{code: int, stdout: string, stderr: string}
 */
function test_php(string $code, array $env = []): array
{
    $script = tempnam(sys_get_temp_dir(), 'peirce-test-php-');
    file_put_contents($script, "<?php\n\ndeclare(strict_types=1);\n\n" . $code);
    try {
        $process = proc_open(
            [PHP_BINARY, 'php-cli', $script], // PHP_BINARY is frankenphp
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            config_root(),
            [...getenv(), ...$env],
        );
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    } finally {
        unlink($script);
    }
}
