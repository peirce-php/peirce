# Tests

Every part of the framework has its tests, written in the same change as the code (D16).
No PHPUnit: the runner is `lib/test.php`, procedural like the rest of the framework.

## Writing a test

Tests live in `tests/` and mirror the structure of the code (`lib/db.php` → `tests/lib/db_test.php`).
Each file ends in `_test.php` and **returns an array** of `description => static fn(): void`:

```php
<?php

declare(strict_types=1);

return [
    'slug turns spaces into dashes' => static function (): void {
        test_assert_same('hello-world', blog_slug('Hello world'));
    },

    'slug rejects an empty string' => static function (): void {
        test_assert_throws(InvalidArgumentException::class, static fn() => blog_slug(''));
    },
];
```

Code before the `return` prepares data shared by the cases of the file (passed with `use`).
Each case must be independent of the others. Each file runs in its own process, at the same time as other files:
a file must not depend on another one, nor on the order in which they run.

## Outcomes

| Outcome | When                                                           |
|---------|----------------------------------------------------------------|
| `pass`  | the case ends without exceptions                               |
| `fail`  | an assertion fails (`AssertionError`)                          |
| `error` | the case throws any other exception, or the file fails to load |

While the files run, `peirce test` prints a line for each one as it ends (`ok` or `FAIL`, how many tests, how long).
At the end, for each case that does not pass, the report shows file, description, message and the line of the test,
followed by the last lines the file's process printed (its logs), then the summary with the total time.
Run them with [`peirce test`](cli.md#peirce-test-path).

## Assertions

They all take an optional `$message`, prepended to the failure detail.
Native `assert()` is not used: it depends on `zend.assertions`, which cannot be enabled at runtime.

### `test_assert_same(mixed $expected, mixed $actual, string $message = ''): void`

Fails if `$actual !== $expected`. The comparison is strict: `1` and `'1'` are different.

### `test_assert_true(bool $condition, string $message = ''): void`

Fails if the condition is `false`.

### `test_assert_contains(string $needle, string $haystack, string $message = ''): void`

Fails if `$haystack` does not contain `$needle`.

### `test_assert_throws(string $class, callable $fn, string $message = ''): Throwable`

Runs `$fn` and fails unless it throws an exception of class `$class` (or a subclass).
Returns the exception, so its message can be checked:

```php
$e = test_assert_throws(DomainException::class, static fn() => auth_require(null));
test_assert_contains('access denied', $e->getMessage());
```

## In CI

`.github/workflows/ci.yml` runs `peirce test` on every push and pull request, on GitHub's Ubuntu runners: it installs
FrankenPHP (the server's version, verified by its build attestation) and Tailwind (pinned, verified by its SHA-256) and builds the CSS first, since the test server needs
it. A test that needs a tool the runners may lack checks for it, and says so in a comment (see the nftables test in
`tests/lib/server_test.php`). See [Production](production.md#deploying-from-ci) for the deploy job.

## HTTP integration tests

Pages and modules are tested with real HTTP requests. On the first call to `test_http()` the runner starts FrankenPHP
with the same `Caddyfile.dev` used in development, on `http://127.0.0.1` and a free port, without the admin API,
with database, log and Caddy's data in a temporary directory that is deleted when the run ends.
This way the headers added by Caddy (CSP, cache, compression) are tested too.

The server runs in development (`APP_ENV=development`, so the styleguide is there), gets `APP_URL` set to its own address, `MAIL_URL=log://` (emails end up in its log, which
`test_http_log_entries()` reads), plus the `test_env` variables of the modules' manifests (`module.php`, D38): auth
sets `AUTH_PWNED_URL` to `tests/fixtures/auth/pwned/`, a few Pwned Passwords ranges as files, so no test depends on
the network. The server needs `public/css/style.css`, which every page links: without it, it refuses to start and says
how to build it.

```php
return [
    'the dashboard redirects to login when not logged in' => static function (): void {
        $response = test_http('GET', '/dashboard');
        test_assert_same(303, $response['status']);
        test_assert_same('/auth/login', $response['headers']['location']);
    },
];
```

### `test_http(string $method, string $path, array $headers = [], string $body = ''): array`

Makes a request and returns `['status' => int, 'headers' => array, 'body' => string]`.
Redirects are not followed. Header names are lowercase; repeated headers are joined
with `", "` (`Set-Cookie` with a newline).

### `test_http_server(): array`

Starts the server if it is not running yet and returns `['url', 'db', 'log']`. Use `db` to prepare data:

```php
db_connect(test_http_server()['db'])->exec("INSERT INTO posts (title) VALUES ('First')");
```

### `test_http_log(): string` and `test_http_log_entries(): array`

The test server's log, as text or as decoded JSON lines. Field order in the JSON is not fixed:
compare fields, not text.

## Separate processes

### `test_php(string $code, array $env = []): array`

Runs PHP code in a separate process, with the project root as working directory, and returns
`['code', 'stdout', 'stderr']`. Use it for anything that touches process state: memoization, handlers, exit code.

```php
$run = test_php('require "bootstrap.php"; echo db_connection()->query("PRAGMA journal_mode")->fetchColumn();', ['DB_PATH' => $tmp]);
test_assert_same('wal', $run['stdout']);
```

## Runner functions

Used by `peirce test`; only needed to extend the runner.

| Function | What it does |
|----------|--------------|
| `test_files(array $paths): array` | sorted list of files: `*_test.php` inside directories, given files as they are |
| `test_load(string $file): array` | loads a test file and checks its shape |
| `test_run_case(Closure $case): array` | runs one case: `['status', 'message', 'where']` |
| `test_run(array $files): array` | runs every case of the given files, in this process |
| `test_run_parallel(array $files, string $peirce, int $jobs, ?Closure $done = null): array` | runs each file in its own process (`$peirce test --results <json> <file>`), `$jobs` at a time; calls `$done($file, $results, $seconds)` as each one ends; results in the order of `$files`, the first failing one of a file with `output` (the last 20 lines its process printed) |
| `test_file_results(string $file, string $json, string $log): array` | the results a file's process wrote, or one error if it ended without them |
| `test_report(array $results, string $root = '', ?float $seconds = null): string` | text report with paths relative to `$root`, and the total time if given |
| `test_exit_code(array $results): int` | `0` if every test passes and there is at least one, otherwise `1` |
