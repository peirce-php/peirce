<?php

declare(strict_types=1);

/**
 * Opens a session by visiting the styleguide (its form prints the CSRF field).
 *
 * @return array{cookie: string, token: string, page: string}
 */
$openSession = static function (): array {
    $response = test_http('GET', '/styleguide');
    preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $response['headers']['set-cookie'] ?? '', $cookie);
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $response['body'], $token);
    return ['cookie' => $cookie[1] ?? '', 'token' => $token[1] ?? '', 'page' => $response['body']];
};
$form = ['Content-Type' => 'application/x-www-form-urlencoded'];

return [
    'the home page answers 200 with the layout' => static function (): void {
        $response = test_http('GET', '/');
        test_assert_same(200, $response['status']);
        test_assert_contains('<!DOCTYPE html>', $response['body']);
        test_assert_contains('<h1>Hello, World!</h1>', $response['body']);
    },

    'every page has its title and meta description' => static function (): void {
        $home = test_http('GET', '/')['body'];
        test_assert_contains('<title>Home · Peirce</title>', $home);
        test_assert_contains('<meta name="description" content="A minimal PHP framework', $home);
        test_assert_contains('<title>Page not found · Peirce</title>', test_http('GET', '/missing')['body']);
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
        test_assert_contains("base-uri 'none'", $csp);
        test_assert_true(!str_contains($csp, 'unsafe-inline') && !str_contains($csp, 'unsafe-eval'), 'no unsafe-*');
        test_assert_true(!isset($headers['server']) && !isset($headers['x-powered-by']), 'no Server or X-Powered-By');
    },

    'assets have a long cache' => static function (): void {
        $response = test_http('GET', '/js/htmx.min.js');
        test_assert_same(200, $response['status']);
        test_assert_same('public, max-age=31536000, immutable', $response['headers']['cache-control'] ?? null);
    },

    'the head loads htmx with defer and every asset with a versioned URL' => static function (): void {
        $body = test_http('GET', '/')['body'];
        test_assert_true(preg_match('#<script src="/js/htmx\.min\.js\?v=\d+" defer></script>#', $body) === 1, 'htmx deferred and versioned');
        test_assert_true(preg_match('#<link rel="stylesheet" href="/css/style\.css\?v=\d+">#', $body) === 1, 'CSS versioned');
        test_assert_true(preg_match('#<link rel="icon" href="/favicon\.svg\?v=\d+" type="image/svg\+xml">#', $body) === 1, 'favicon');
    },

    'favicon and robots.txt are served' => static function (): void {
        $favicon = test_http('GET', '/favicon.svg');
        test_assert_same(200, $favicon['status']);
        test_assert_contains('image/svg+xml', $favicon['headers']['content-type'] ?? '');
        $robots = test_http('GET', '/robots.txt');
        test_assert_same(200, $robots['status']);
        test_assert_contains('text/plain', $robots['headers']['content-type'] ?? '');
        test_assert_contains('Disallow: /dashboard', $robots['body']);
    },

    'an exception gives a 500 with a generic page, a clean buffer and details only in the log' => static function (): void {
        // A page that reads the database: a blog post, whose comments table disappears for one request.
        $pdo = db_connect(test_http_server()['db']);
        db_run(
            "INSERT INTO posts (slug, title, summary, body, status, published_at, created_at, updated_at)
             VALUES ('error-test', 'Error test', 'S', 'B', 'published', 1, 1, 1)",
            [],
            $pdo,
        );
        $pdo->exec('ALTER TABLE comments RENAME TO comments_away');
        try {
            $response = test_http('GET', '/blog/error-test');
        } finally {
            $pdo->exec('ALTER TABLE comments_away RENAME TO comments');
            db_run("DELETE FROM posts WHERE slug = 'error-test'", [], $pdo);
        }
        test_assert_same(500, $response['status']);
        test_assert_contains('Something went wrong', $response['body']);
        test_assert_same(1, substr_count($response['body'], '<!DOCTYPE html>'), 'a single document');
        test_assert_true(!str_contains($response['body'], 'no such table'), 'no details for the user');
        $errors = array_filter(test_http_log_entries(), static fn(array $e): bool => str_contains($e['msg'], 'no such table: comments'));
        test_assert_same(['error', PDOException::class], [array_first($errors)['level'] ?? null, array_first($errors)['exception'] ?? null]);
    },

    'every request ends up in the stream log' => static function (): void {
        test_http('GET', '/log-check?token=q7-not-for-the-log');
        $entries = array_filter(test_http_log_entries(), static fn(array $e): bool => ($e['path'] ?? '') === '/log-check');
        test_assert_same(1, count($entries), 'one line for the request');
        $entry = array_first($entries);
        test_assert_same(['info', 'Request completed', 404, 'GET'], [$entry['level'], $entry['msg'], $entry['status'], $entry['method']]);
        test_assert_true(!str_contains(test_http_log(), 'q7-not-for-the-log'), 'the query string does not end up in the log');
    },
    'a page without forms creates no session' => static function (): void {
        $response = test_http('GET', '/');
        test_assert_true(!isset($response['headers']['set-cookie']), 'no cookie');
        test_assert_true(!str_contains($response['body'], 'hx-headers'), 'no htmx token');
        test_assert_true(!str_contains($response['headers']['cache-control'] ?? '', 'no-store'), 'public pages can be cached');
    },

    'a page with a form opens a session with a hardened cookie' => static function (): void {
        $response = test_http('GET', '/styleguide');
        test_assert_true(
            preg_match('/^__Host-sid=[A-Za-z0-9_-]{43}; Path=\/; Secure; HttpOnly; SameSite=Lax$/', $response['headers']['set-cookie'] ?? '') === 1,
            $response['headers']['set-cookie'] ?? 'no cookie',
        );
        test_assert_same('no-store', $response['headers']['cache-control'] ?? null, 'a response with a session is never cached');
    },

    'the form field and the htmx header carry the same token' => static function () use ($openSession): void {
        $session = $openSession();
        test_assert_true($session['token'] !== '', 'token in the form');
        test_assert_contains("<html lang=\"en\" hx-headers:inherited='{&quot;X-CSRF-Token&quot;:&quot;{$session['token']}&quot;}'>", $session['page']);
    },

    'the session is stored hashed in the database' => static function () use ($openSession): void {
        $session = $openSession();
        $stored = db_value('SELECT data FROM sessions WHERE id = ?', [hash('sha256', $session['cookie'])], db_connect(test_http_server()['db']));
        test_assert_same(['_csrf' => $session['token']], json_decode((string) $stored, true));
    },

    'the session is kept across requests' => static function () use ($openSession): void {
        $session = $openSession();
        $again = test_http('GET', '/styleguide', ['Cookie' => '__Host-sid=' . $session['cookie']]);
        test_assert_true(!isset($again['headers']['set-cookie']), 'cookie not resent');
        test_assert_contains('value="' . $session['token'] . '"', $again['body']);
    },

    'POST without a token is rejected with 403 before the page runs' => static function () use ($form): void {
        $response = test_http('POST', '/styleguide', $form, 'name=x');
        test_assert_same(403, $response['status']);
        test_assert_contains('Forbidden', $response['body']);
        test_assert_true(!str_contains($response['body'], '<h1>Styleguide</h1>'), 'the page did not run');
    },

    'POST with the session cookie but a wrong token is rejected' => static function () use ($openSession, $form): void {
        $session = $openSession();
        $response = test_http('POST', '/styleguide', [...$form, 'Cookie' => '__Host-sid=' . $session['cookie']], '_csrf=' . str_repeat('0', 64));
        test_assert_same(403, $response['status']);
    },

    'POST with the token from another session is rejected' => static function () use ($openSession, $form): void {
        $mine = $openSession();
        $theirs = $openSession();
        $response = test_http('POST', '/styleguide', [...$form, 'Cookie' => '__Host-sid=' . $mine['cookie']], '_csrf=' . $theirs['token']);
        test_assert_same(403, $response['status']);
    },

    'POST with the right form token reaches the page' => static function () use ($openSession, $form): void {
        $session = $openSession();
        $response = test_http('POST', '/styleguide', [...$form, 'Cookie' => '__Host-sid=' . $session['cookie']], '_csrf=' . $session['token'] . '&name=x');
        test_assert_same(200, $response['status']);
        test_assert_contains('<h1>Styleguide</h1>', $response['body']);
    },

    'an htmx request with the X-CSRF-Token header reaches the page' => static function () use ($openSession): void {
        $session = $openSession();
        $response = test_http('POST', '/htmx', [
            'Cookie' => '__Host-sid=' . $session['cookie'],
            'X-CSRF-Token' => $session['token'],
            'HX-Request' => 'true',
            'HX-Request-Type' => 'partial',
        ]);
        test_assert_same(200, $response['status']);
        test_assert_same("<p>Hello</p>\n", $response['body']);
    },

    'a cross-site request is rejected even with the right token' => static function () use ($openSession, $form): void {
        $session = $openSession();
        $response = test_http('POST', '/styleguide', [...$form, 'Cookie' => '__Host-sid=' . $session['cookie'], 'Sec-Fetch-Site' => 'cross-site'], '_csrf=' . $session['token']);
        test_assert_same(403, $response['status']);
        $denied = array_filter(test_http_log_entries(), static fn(array $e): bool => ($e['event'] ?? null) === 'csrf.denied');
        test_assert_same('cross-site', array_last($denied)['sec_fetch_site'] ?? null, 'the rejection is a security event');
    },

    'an expired cookie is cleared' => static function () use ($openSession): void {
        $session = $openSession();
        db_run('UPDATE sessions SET expires_at = 0 WHERE id = ?', [hash('sha256', $session['cookie'])], db_connect(test_http_server()['db']));
        $response = test_http('GET', '/', ['Cookie' => '__Host-sid=' . $session['cookie']]);
        test_assert_same('__Host-sid=; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=0', $response['headers']['set-cookie'] ?? null);
    },

    'a module answers only to its exact name as first segment' => static function (): void {
        test_assert_same(200, test_http('GET', '/auth/login')['status']);
        test_assert_same(404, test_http('GET', '/AUTH/login')['status'], 'case-sensitive');
        test_assert_same(404, test_http('GET', '/authx/login')['status']);
        test_assert_same(404, test_http('GET', '/modules/auth/login')['status']);
        test_assert_same(404, test_http('GET', '/lib/login')['status'], 'not a module');
    },

    'in production the styleguide and the htmx demo do not exist, home and about do' => static function (): void {
        // The test server runs in development: here public/index.php runs in a process with APP_ENV=production.
        $status = static function (string $path): array {
            $result = test_php(
                // From the CLI http_response_code() is false until a page sets it: the implicit status is 200.
                'register_shutdown_function(static function (): void { fwrite(STDERR, "status=" . (http_response_code() ?: 200)); });'
                . ' $_SERVER["REQUEST_URI"] = ' . var_export($path, true) . '; $_SERVER["REQUEST_METHOD"] = "GET";'
                . ' require "public/index.php";',
                ['APP_ENV' => 'production', 'DB_PATH' => test_http_server()['db']],
            );
            preg_match('/status=(\d+)/', $result['stderr'], $m);
            return ['status' => (int) ($m[1] ?? 0), 'body' => $result['stdout']];
        };
        test_assert_same(404, $status('/styleguide')['status']);
        test_assert_same(404, $status('/htmx')['status']);
        $home = $status('/');
        test_assert_same(200, $home['status']);
        test_assert_true(!str_contains($home['body'], 'href="/styleguide"'), 'no link to the styleguide');
        test_assert_same(200, $status('/about')['status']);
    },

    'in development the layout links the styleguide, which has the htmx demo' => static function (): void {
        test_assert_contains('href="/styleguide"', test_http('GET', '/')['body']);
        test_assert_contains('hx-get="/htmx"', test_http('GET', '/styleguide')['body']);
    },
];
