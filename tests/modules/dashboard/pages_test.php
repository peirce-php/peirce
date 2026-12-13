<?php

declare(strict_types=1);

/*
 * Pages of the dashboard module over HTTP (D30).
 */

/** A logged-in session cookie for a fresh user. */
$login = static function (): string {
    $pdo = db_connect(test_http_server()['db']);
    $pdo->exec('DELETE FROM users; DELETE FROM rate_limits;');
    db_run(
        'INSERT INTO users (email, password_hash, role, created_at, updated_at) VALUES (?, ?, ?, 1, 1)',
        ['ada@example.com', auth_password_hash('a quiet morning by the river'), 'user'],
        $pdo,
    );
    $page = test_http('GET', '/auth/login');
    preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $page['headers']['set-cookie'] ?? '', $cookie);
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $page['body'], $csrf);
    $response = test_http(
        'POST',
        '/auth/login',
        ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => '__Host-sid=' . ($cookie[1] ?? '')],
        http_build_query(['_csrf' => $csrf[1] ?? '', 'email' => 'ada@example.com', 'password' => 'a quiet morning by the river']),
    );
    preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $response['headers']['set-cookie'] ?? '', $loggedIn);
    return $loggedIn[1] ?? '';
};

return [
    'an anonymous visitor is sent to the login, with the way back' => static function (): void {
        $response = test_http('GET', '/dashboard');
        test_assert_same(303, $response['status']);
        test_assert_same('/auth/login?next=%2Fdashboard', $response['headers']['location'] ?? null);
        test_assert_contains('name="next" value="/dashboard"', test_http('GET', '/auth/login?next=%2Fdashboard')['body']);
    },

    'a logged-in user gets the dashboard layout' => static function () use ($login): void {
        $response = test_http('GET', '/dashboard', ['Cookie' => '__Host-sid=' . $login()]);
        test_assert_same(200, $response['status']);
        $body = $response['body'];
        test_assert_contains('<title>Dashboard · Peirce</title>', $body);
        test_assert_contains('<meta name="description" content="Your reserved area.">', $body);
        test_assert_contains('<aside>', $body);
        test_assert_contains('<a href="/dashboard" aria-current="page">Overview</a>', $body);
        test_assert_contains('Hello, ada@example.com', $body, 'the account links are always there');
        test_assert_contains('action="/auth/logout"', $body);
        test_assert_contains('No sections yet', $body, 'only auth and dashboard in PEIRCE_MODULES');
    },

    'the CSRF header for htmx is on <html> from the first dashboard page' => static function () use ($login): void {
        // After the login the session has no CSRF token yet: the layout creates it before the <head>.
        $body = test_http('GET', '/dashboard', ['Cookie' => '__Host-sid=' . $login()])['body'];
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $body, $csrf);
        test_assert_contains('X-CSRF-Token&quot;:&quot;' . ($csrf[1] ?? 'missing'), $body);
    },

    'a partial htmx request gets only the fragment' => static function () use ($login): void {
        $response = test_http('GET', '/dashboard', [
            'Cookie' => '__Host-sid=' . $login(),
            'HX-Request' => 'true',
            'HX-Request-Type' => 'partial',
        ]);
        test_assert_same(200, $response['status']);
        test_assert_true(!str_contains($response['body'], '<aside>'), 'no layout');
        test_assert_contains('<h1>Dashboard</h1>', $response['body']);
    },

    'unknown paths under /dashboard are 404' => static function () use ($login): void {
        test_assert_same(404, test_http('GET', '/dashboard/')['status']);
        test_assert_same(404, test_http('GET', '/dashboard/x', ['Cookie' => '__Host-sid=' . $login()])['status']);
    },
];
