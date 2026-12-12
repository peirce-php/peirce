<?php

declare(strict_types=1);

// The test server uses a temporary database (DB_PATH): this creates the table read by /about.
$seed = static function (): void {
    db_connect(test_http_server()['db'])->exec(
        "CREATE TABLE IF NOT EXISTS example_table (id INTEGER PRIMARY KEY, name TEXT NOT NULL);
         DELETE FROM example_table;
         INSERT INTO example_table (id, name) VALUES (1, 'Ada'), (2, '<script>alert(1)</script>');",
    );
};
$seed();

return [
    'the home page answers 200 with the layout' => static function (): void {
        $response = test_http('GET', '/');
        test_assert_same(200, $response['status']);
        test_assert_contains('<!DOCTYPE html>', $response['body']);
        test_assert_contains('<h1>Hello, World!</h1>', $response['body']);
    },

    'routing ignores the query string' => static function (): void {
        test_assert_same(200, test_http('GET', '/about?ref=test')['status']);
        test_assert_same(200, test_http('GET', '/?x=1')['status']);
    },

    'an unknown path answers 404 with the layout' => static function (): void {
        $response = test_http('GET', '/does-not-exist');
        test_assert_same(404, $response['status']);
        test_assert_contains('<!DOCTYPE html>', $response['body']);
    },

    'core pages answer only to their exact path' => static function (): void {
        test_assert_same(404, test_http('GET', '/about/altro')['status']);
        test_assert_same(404, test_http('GET', '/about/')['status']);
    },

    'HX-Request-Type: partial gets only the fragment' => static function (): void {
        $response = test_http('GET', '/htmx', ['HX-Request' => 'true', 'HX-Request-Type' => 'partial']);
        test_assert_same(200, $response['status']);
        test_assert_same("<p>Hello</p>\n", $response['body']);
    },

    'HX-Request-Type: full (boosted links) gets the page with the layout' => static function (): void {
        $response = test_http('GET', '/about', ['HX-Request' => 'true', 'HX-Request-Type' => 'full', 'HX-Boosted' => 'true']);
        test_assert_contains('<!DOCTYPE html>', $response['body']);
    },

    'the response varies on HX-Request-Type' => static function (): void {
        test_assert_contains('HX-Request-Type', test_http('GET', '/')['headers']['vary'] ?? '');
    },

    'security headers and CSP from the Caddyfile' => static function (): void {
        $headers = test_http('GET', '/')['headers'];
        test_assert_same('nosniff', $headers['x-content-type-options'] ?? null);
        test_assert_same('DENY', $headers['x-frame-options'] ?? null);
        test_assert_same('strict-origin-when-cross-origin', $headers['referrer-policy'] ?? null);
        test_assert_same('same-origin', $headers['cross-origin-opener-policy'] ?? null);
        $csp = $headers['content-security-policy'] ?? '';
        test_assert_contains("default-src 'self'", $csp);
        test_assert_contains("script-src 'self'", $csp);
        test_assert_contains("frame-ancestors 'none'", $csp);
        test_assert_true(!str_contains($csp, 'unsafe-inline') && !str_contains($csp, 'unsafe-eval'), 'no unsafe-*');
        test_assert_true(!isset($headers['server']) && !isset($headers['x-powered-by']), 'no Server or X-Powered-By');
    },

    'assets have a long cache' => static function (): void {
        $response = test_http('GET', '/js/htmx.min.js');
        test_assert_same(200, $response['status']);
        test_assert_same('public, max-age=31536000, immutable', $response['headers']['cache-control'] ?? null);
    },

    '/about reads the database and escapes the output' => static function (): void {
        $body = test_http('GET', '/about')['body'];
        test_assert_contains('<p>1 - Ada</p>', $body);
        test_assert_contains('&lt;script&gt;alert(1)&lt;/script&gt;', $body);
        test_assert_true(!str_contains($body, '<script>alert(1)'), 'no unescaped HTML');
    },

    'an exception gives a 500 with a generic page, a clean buffer and details only in the log' => static function () use ($seed): void {
        db_connect(test_http_server()['db'])->exec('DROP TABLE example_table');
        try {
            $response = test_http('GET', '/about');
        } finally {
            $seed();
        }
        test_assert_same(500, $response['status']);
        test_assert_contains('Something went wrong', $response['body']);
        test_assert_same(1, substr_count($response['body'], '<!DOCTYPE html>'), 'a single document');
        test_assert_true(!str_contains($response['body'], 'example_table'), 'no details for the user');
        $errors = array_filter(test_http_log_entries(), static fn(array $e): bool => str_contains($e['msg'], 'no such table: example_table'));
        test_assert_same(['error', PDOException::class], [array_first($errors)['level'] ?? null, array_first($errors)['exception'] ?? null]);
    },

    'every request ends up in the stream log' => static function (): void {
        test_http('GET', '/log-check?token=secret');
        $entries = array_filter(test_http_log_entries(), static fn(array $e): bool => ($e['path'] ?? '') === '/log-check');
        test_assert_same(1, count($entries), 'one line for the request');
        $entry = array_first($entries);
        test_assert_same(['info', 'Request completed', 404, 'GET'], [$entry['level'], $entry['msg'], $entry['status'], $entry['method']]);
        test_assert_true(!str_contains(test_http_log(), 'secret'), 'the query string does not end up in the log');
    },
];
