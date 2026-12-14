<?php

declare(strict_types=1);

/*
 * Pages of the dashboard module over HTTP (D30).
 */

/** A logged-in session cookie for a fresh user. */
$login = static function (string $role = 'user'): string {
    $pdo = db_connect(test_http_server()['db']);
    $pdo->exec('DELETE FROM users; DELETE FROM rate_limits; DELETE FROM sessions;');
    db_run(
        'INSERT INTO users (email, password_hash, role, created_at, updated_at) VALUES (?, ?, ?, 1, 1)',
        ['ada@example.com', auth_password_hash('a quiet morning by the river'), $role],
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

/** POST of the profile form with the session's cookie and CSRF token. */
$profileForm = static function (string $cookie, array $fields): array {
    $page = test_http('GET', '/dashboard/profile', ['Cookie' => "__Host-sid=$cookie"]);
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $page['body'], $csrf);
    return test_http(
        'POST',
        '/dashboard/profile',
        ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => "__Host-sid=$cookie"],
        http_build_query(['_csrf' => $csrf[1] ?? '', ...$fields]),
    );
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
        test_assert_contains('<title>' . e(view_title('Dashboard')) . '</title>', $body);
        test_assert_contains('<meta name="description" content="Your reserved area.">', $body);
        test_assert_contains('<aside>', $body);
        test_assert_contains('<a href="/dashboard" aria-current="page">Overview</a>', $body);
        test_assert_contains('Hello, ada@example.com', $body, 'the account links are always there');
        test_assert_contains('action="/auth/logout"', $body);
        test_assert_contains('<a href="/dashboard/profile">Profile</a>', $body, 'the profile is for everyone');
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

    'every logged-in user sees the profile' => static function () use ($login): void {
        $response = test_http('GET', '/dashboard/profile', ['Cookie' => '__Host-sid=' . $login()]);
        test_assert_same(200, $response['status']);
        test_assert_contains('<title>' . e(view_title('Profile')) . '</title>', $response['body']);
        test_assert_contains('<dd>ada@example.com</dd>', $response['body']);
        test_assert_contains('<dd>user</dd>', $response['body']);
        test_assert_contains('<a href="/dashboard/profile" aria-current="page">Profile</a>', $response['body']);
        test_assert_same(303, test_http('GET', '/dashboard/profile')['status'], 'not for anonymous visitors');
    },

    'changing the password needs the current one' => static function () use ($login, $profileForm): void {
        $cookie = $login();
        $response = $profileForm($cookie, ['current_password' => 'wrong', 'password' => 'another long secret phrase', 'password_confirm' => 'another long secret phrase']);
        test_assert_same(422, $response['status']);
        test_assert_contains('<small id="current_password-error">This is not your current password.</small>', $response['body']);
        test_assert_true(auth_attempt('ada@example.com', 'a quiet morning by the river', time(), db_connect(test_http_server()['db'])) !== null, 'unchanged');
    },

    'the new password passes the same checks as everywhere' => static function () use ($login, $profileForm): void {
        $response = $profileForm($login(), ['current_password' => 'a quiet morning by the river', 'password' => 'password', 'password_confirm' => 'password']);
        test_assert_same(422, $response['status']);
        test_assert_contains('appeared in a data breach', $response['body']);
    },

    'a changed password ends the other sessions and keeps this one' => static function () use ($login, $profileForm): void {
        $elsewhere = $login();
        // A second session of the same user, logged in without recreating the account.
        $page = test_http('GET', '/auth/login');
        preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $page['headers']['set-cookie'] ?? '', $c);
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $page['body'], $t);
        $second = test_http('POST', '/auth/login', ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => '__Host-sid=' . $c[1]],
            http_build_query(['_csrf' => $t[1], 'email' => 'ada@example.com', 'password' => 'a quiet morning by the river']));
        preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $second['headers']['set-cookie'] ?? '', $here);

        $response = $profileForm($here[1], ['current_password' => 'a quiet morning by the river', 'password' => 'another long secret phrase', 'password_confirm' => 'another long secret phrase']);
        test_assert_same(303, $response['status']);
        test_assert_same('/dashboard/profile', $response['headers']['location'] ?? null);
        preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $response['headers']['set-cookie'] ?? '', $new);
        test_assert_same(200, test_http('GET', '/dashboard/profile', ['Cookie' => '__Host-sid=' . ($new[1] ?? '')])['status'], 'this session goes on, with a new token');
        test_assert_same(303, test_http('GET', '/dashboard', ['Cookie' => "__Host-sid=$elsewhere"])['status'], 'the other session is gone');
        test_assert_true(auth_attempt('ada@example.com', 'another long secret phrase', time(), db_connect(test_http_server()['db'])) !== null);
    },

    'without a recent login the profile asks to confirm it is you first' => static function () use ($login, $profileForm): void {
        $cookie = $login();
        db_run("UPDATE sessions SET data = json_set(data, '$._auth_at', 0) WHERE id = ?", [sess_key($cookie)], db_connect(test_http_server()['db']));
        $page = test_http('GET', '/dashboard/profile', ['Cookie' => "__Host-sid=$cookie"]);
        test_assert_contains('<a href="/auth/confirm?next=%2Fdashboard%2Fprofile">confirm it is you</a>', $page['body']);
        test_assert_true(!str_contains($page['body'], 'name="current_password"'), 'no forms');
        test_assert_contains('This session', $page['body'], 'the sessions are still listed');
        $response = $profileForm($cookie, ['action' => 'factor-off']);
        test_assert_same('/auth/confirm?next=%2Fdashboard%2Fprofile', $response['headers']['location'] ?? null);
    },

    'an authenticator app is turned on with a QR code and a first code, then recovery codes are shown once' => static function () use ($login, $profileForm): void {
        $cookie = $login();
        $headers = ['Cookie' => "__Host-sid=$cookie"];
        test_assert_contains('Use an authenticator app', test_http('GET', '/dashboard/profile', $headers)['body']);
        test_assert_same(303, $profileForm($cookie, ['action' => 'totp-setup'])['status']);
        $page = test_http('GET', '/dashboard/profile', $headers)['body'];
        test_assert_contains('<svg xmlns="http://www.w3.org/2000/svg"', $page);
        preg_match('/Key: <code>([A-Z2-7 ]+)<\/code>/', $page, $key);
        $secret = str_replace(' ', '', $key[1] ?? '');
        test_assert_same(32, strlen($secret));
        $wrong = auth_totp_code($secret, intdiv(time(), 30)) === '000000' ? '111111' : '000000';
        test_assert_same(422, $profileForm($cookie, ['action' => 'totp-confirm', 'code' => $wrong])['status']);
        test_assert_same(303, $profileForm($cookie, ['action' => 'totp-confirm', 'code' => auth_totp_code($secret, intdiv(time(), 30))])['status']);
        $page = test_http('GET', '/dashboard/profile', $headers)['body'];
        test_assert_contains('<dd>Authenticator app</dd>', $page);
        test_assert_same(AUTH_RECOVERY_CODES, preg_match_all('/<li><code>([a-z2-7]{4}-){5}[a-z2-7]{4}<\/code><\/li>/', $page));
        test_assert_true(!str_contains(test_http('GET', '/dashboard/profile', $headers)['body'], '<li><code>'), 'only once');
        test_assert_same(303, $profileForm($cookie, ['action' => 'factor-off'])['status']);
        test_assert_same(null, db_value("SELECT totp_secret FROM users WHERE email = 'ada@example.com'", [], db_connect(test_http_server()['db'])));
    },

    'the code by email is turned on and off' => static function () use ($login, $profileForm): void {
        $cookie = $login();
        test_assert_same(303, $profileForm($cookie, ['action' => 'email-on'])['status']);
        $pdo = db_connect(test_http_server()['db']);
        test_assert_same('email', db_value("SELECT second_factor FROM users WHERE email = 'ada@example.com'", [], $pdo));
        test_assert_contains('Turn off two-step verification', test_http('GET', '/dashboard/profile', ['Cookie' => "__Host-sid=$cookie"])['body']);
        $profileForm($cookie, ['action' => 'factor-off']);
        test_assert_same(null, db_value("SELECT second_factor FROM users WHERE email = 'ada@example.com'", [], $pdo));
    },

    'the profile lists the sessions and logs out the chosen ones, never this one' => static function () use ($login, $profileForm): void {
        $elsewhere = $login();
        $page = test_http('GET', '/auth/login');
        preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $page['headers']['set-cookie'] ?? '', $c);
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $page['body'], $t);
        $second = test_http('POST', '/auth/login', ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => '__Host-sid=' . $c[1], 'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64) Firefox/140.0'],
            http_build_query(['_csrf' => $t[1], 'email' => 'ada@example.com', 'password' => 'a quiet morning by the river']));
        preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $second['headers']['set-cookie'] ?? '', $here);
        $body = test_http('GET', '/dashboard/profile', ['Cookie' => "__Host-sid={$here[1]}"])['body'];
        test_assert_contains('<td>Firefox on Linux</td>', $body);
        test_assert_contains('<td>127.0.0.1</td>', $body);
        test_assert_same(1, substr_count($body, 'name="sessions[]"'), 'a checkbox for the other session only');
        test_assert_contains('value="' . sess_key($elsewhere) . '"', $body);

        test_assert_same(422, $profileForm($here[1], ['action' => 'sessions-end', 'sessions' => [sess_key($here[1])]])['status'], 'not this one');
        test_assert_same(303, $profileForm($here[1], ['action' => 'sessions-end', 'sessions' => [sess_key($elsewhere)]])['status']);
        test_assert_same(303, test_http('GET', '/dashboard', ['Cookie' => "__Host-sid=$elsewhere"])['status'], 'logged out');
        test_assert_same(200, test_http('GET', '/dashboard', ['Cookie' => "__Host-sid={$here[1]}"])['status'], 'this one goes on');
    },
];
