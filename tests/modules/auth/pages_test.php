<?php

declare(strict_types=1);

/*
 * Pages of the auth module over HTTP (D16, D28). The test server sends emails to its log (MAIL_URL=log://)
 * and looks breached passwords up in tests/fixtures/auth/pwned: "password" is breached, the long sentences are not.
 */

$db = static fn(): PDO => db_connect(test_http_server()['db']);

/** Every test starts with no users, no links and no rate limit counters (all requests come from 127.0.0.1). */
$clean = static function () use ($db): void {
    $db()->exec('DELETE FROM users; DELETE FROM auth_tokens; DELETE FROM rate_limits;');
};

/** Inserts a user and returns its id. */
$user = static function (string $email, string $password, ?int $disabledAt = null) use ($db): int {
    $pdo = $db();
    db_run(
        'INSERT INTO users (email, password_hash, disabled_at, created_at, updated_at) VALUES (?, ?, ?, 1, 1)',
        [$email, auth_password_hash($password), $disabledAt],
        $pdo,
    );
    return db_last_id($pdo);
};

/** The session cookie a response sets, or null. */
$cookieOf = static function (array $response): ?string {
    return preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $response['headers']['set-cookie'] ?? '', $m) === 1 ? $m[1] : null;
};

/**
 * GET of a page with a form: the session (cookie, new or kept) and its CSRF token.
 *
 * @return array{cookie: string, csrf: string, response: array{status: int, headers: array<string, string>, body: string}}
 */
$open = static function (string $path, ?string $cookie = null) use ($cookieOf): array {
    $response = test_http('GET', $path, $cookie === null ? [] : ['Cookie' => "__Host-sid=$cookie"]);
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $response['body'], $csrf);
    return ['cookie' => $cookieOf($response) ?? $cookie ?? '', 'csrf' => $csrf[1] ?? '', 'response' => $response];
};

/** POST of a form with the session's cookie and CSRF token. */
$post = static function (string $path, array $fields, array $session): array {
    return test_http(
        'POST',
        $path,
        ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => '__Host-sid=' . $session['cookie']],
        http_build_query(['_csrf' => $session['csrf'], ...$fields]),
    );
};

/** Logs in through the page and returns the new session cookie. */
$login = static function (string $email, string $password) use ($open, $post, $cookieOf): string {
    $response = $post('/auth/login', ['email' => $email, 'password' => $password], $open('/auth/login'));
    test_assert_same(303, $response['status'], 'login');
    return $cookieOf($response) ?? '';
};

/** true if the cookie belongs to a logged-in session: the logout page shows its button only then. */
$loggedIn = static function (string $cookie): bool {
    return test_http('GET', '/auth/logout', ['Cookie' => "__Host-sid=$cookie"])['status'] === 200;
};

/**
 * The last email the server "sent" to $to (log://): subject and text.
 *
 * @return array{subject: string, text: string}|null
 */
$mailTo = static function (string $to): ?array {
    $mails = array_filter(
        test_http_log_entries(),
        static fn(array $e): bool => $e['msg'] === 'Mail not sent (MAIL_URL=log://)' && strcasecmp($e['to'] ?? '', $to) === 0,
    );
    $last = array_last($mails);
    return $last === null ? null : ['subject' => $last['subject'], 'text' => $last['text']];
};

/** The token of the link in an email. */
$tokenOf = static function (array $mail): string {
    preg_match('#/auth/password\?token=([A-Za-z0-9_-]{43})#', $mail['text'], $m);
    return $m[1] ?? '';
};

/** Asks for a link on $path (register or password-reset) and returns the response. */
$askLink = static function (string $path, string $email) use ($open, $post): array {
    return $post($path, ['email' => $email], $open($path));
};

/** The security events $event the test server logged so far (log_security), oldest first. */
$events = static function (string $event): array {
    return array_values(array_filter(test_http_log_entries(), static fn(array $e): bool => ($e['event'] ?? null) === $event));
};

/** Gives the user $email a second factor: 'email', or 'totp' with a new key, which is returned. */
$factor = static function (string $email, string $factor) use ($db): string {
    $secret = $factor === 'totp' ? auth_totp_secret() : '';
    db_run('UPDATE users SET second_factor = ?, totp_secret = ? WHERE email = ?', [$factor, $secret ?: null, $email], $db());
    return $secret;
};

/** A 6-digit code that is not $code. */
$wrongCode = static fn(string $code): string => $code === '000000' ? '111111' : '000000';

$form = ['Content-Type' => 'application/x-www-form-urlencoded'];

return [
    'the auth pages answer with the layout, title and description' => static function (): void {
        foreach (['/auth/login' => 'Log in', '/auth/register' => 'Create an account', '/auth/password-reset' => 'Reset your password'] as $path => $title) {
            $response = test_http('GET', $path);
            test_assert_same(200, $response['status'], $path);
            test_assert_contains('<title>' . e(view_title($title)) . '</title>', $response['body']);
            test_assert_contains('<meta name="description"', $response['body']);
            test_assert_contains('name="_csrf"', $response['body'], 'forms carry the CSRF token');
        }
    },

    'unknown paths under /auth are 404' => static function (): void {
        test_assert_same(404, test_http('GET', '/auth')['status']);
        test_assert_same(404, test_http('GET', '/auth/')['status']);
        test_assert_same(404, test_http('GET', '/auth/admin')['status']);
        test_assert_same(404, test_http('GET', '/auth/login/x')['status']);
    },

    'a POST without the CSRF token never reaches the login page' => static function () use ($form): void {
        test_assert_same(403, test_http('POST', '/auth/login', $form, 'email=a%40b.c&password=x')['status']);
    },

    'login with the right password: new session, redirect' => static function () use ($clean, $user, $open, $post, $cookieOf, $loggedIn): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $session = $open('/auth/login');
        $response = $post('/auth/login', ['email' => 'ADA@example.com', 'password' => 'a quiet morning by the river'], $session);
        test_assert_same(303, $response['status']);
        test_assert_same(auth_home(), $response['headers']['location'] ?? null);
        $cookie = $cookieOf($response);
        test_assert_true($cookie !== null && $cookie !== $session['cookie'], 'a new session token (session fixation)');
        test_assert_true($loggedIn($cookie));
        test_assert_true(!$loggedIn($session['cookie']), 'the old token is gone');
    },

    'login follows ?next= only to local paths' => static function () use ($clean, $user, $open, $post): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $credentials = ['email' => 'ada@example.com', 'password' => 'a quiet morning by the river'];
        $session = $open('/auth/login?next=/about');
        test_assert_contains('name="next" value="/about"', $session['response']['body']);
        test_assert_same('/about', $post('/auth/login', [...$credentials, 'next' => '/about'], $session)['headers']['location'] ?? null);
        test_assert_same(auth_home(), $post('/auth/login', [...$credentials, 'next' => '//evil.example'], $open('/auth/login'))['headers']['location'] ?? null);
    },

    'a wrong password and an unknown email get the same answer' => static function () use ($clean, $user, $open, $post): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $wrong = $post('/auth/login', ['email' => 'ada@example.com', 'password' => 'nope'], $open('/auth/login'));
        $unknown = $post('/auth/login', ['email' => 'bob@example.com', 'password' => 'nope'], $open('/auth/login'));
        test_assert_same(422, $wrong['status']);
        test_assert_same(422, $unknown['status']);
        test_assert_contains('Incorrect email or password.', $wrong['body']);
        test_assert_contains('Incorrect email or password.', $unknown['body']);
        test_assert_contains('value="ada@example.com"', $wrong['body'], 'the email is kept');
    },

    'a disabled account cannot log in' => static function () use ($clean, $user, $open, $post): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river', 1);
        $response = $post('/auth/login', ['email' => 'ada@example.com', 'password' => 'a quiet morning by the river'], $open('/auth/login'));
        test_assert_same(422, $response['status']);
    },

    'after 5 failures per account and IP the login answers 429' => static function () use ($clean, $user, $open, $post): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $session = $open('/auth/login');
        foreach (range(1, AUTH_LOGIN_LIMITS['account_ip'][0]) as $i) {
            test_assert_same(422, $post('/auth/login', ['email' => 'ada@example.com', 'password' => "wrong $i"], $session)['status']);
        }
        $blocked = $post('/auth/login', ['email' => 'ada@example.com', 'password' => 'a quiet morning by the river'], $session);
        test_assert_same(429, $blocked['status'], 'even the right password waits');
        test_assert_true((int) ($blocked['headers']['retry-after'] ?? 0) > 0);
        test_assert_same(422, $post('/auth/login', ['email' => 'bob@example.com', 'password' => 'x'], $session)['status'], 'other accounts go on');
    },

    'logout needs POST and ends the session' => static function () use ($clean, $user, $login, $open, $post, $loggedIn): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $cookie = $login('ada@example.com', 'a quiet morning by the river');
        $page = $open('/auth/logout', $cookie);
        test_assert_same(200, $page['response']['status']);
        test_assert_contains('<button>Log out</button>', $page['response']['body']);
        $response = $post('/auth/logout', [], $page);
        test_assert_same(303, $response['status']);
        test_assert_same('/', $response['headers']['location'] ?? null);
        test_assert_true(!$loggedIn($cookie));
    },

    'login successes and failures are security events, failures without the email' => static function () use ($clean, $user, $open, $post, $events): void {
        $clean();
        $id = $user('ada@example.com', 'a quiet morning by the river');
        $failed = count($events('auth.login.failed'));
        $post('/auth/login', ['email' => 'ada@example.com', 'password' => 'nope'], $open('/auth/login'));
        $entries = $events('auth.login.failed');
        test_assert_same($failed + 1, count($entries));
        test_assert_same('warn', array_last($entries)['level']);
        test_assert_same(log_account('ada@example.com'), array_last($entries)['account']);
        test_assert_same('/auth/login', array_last($entries)['path']);
        test_assert_true(!str_contains(json_encode(array_last($entries)), 'ada@example.com'), 'no email in the log');
        $post('/auth/login', ['email' => 'ada@example.com', 'password' => 'a quiet morning by the river'], $open('/auth/login'));
        test_assert_same($id, array_last($events('auth.login.succeeded'))['user']);
    },

    'logout clears the browser cache and storage, and is logged' => static function () use ($clean, $user, $login, $open, $post, $events): void {
        $clean();
        $id = $user('ada@example.com', 'a quiet morning by the river');
        $before = count($events('auth.logout'));
        $response = $post('/auth/logout', [], $open('/auth/logout', $login('ada@example.com', 'a quiet morning by the river')));
        test_assert_same('"cache", "storage"', $response['headers']['clear-site-data'] ?? null);
        test_assert_same($before + 1, count($events('auth.logout')));
        test_assert_same($id, array_last($events('auth.logout'))['user']);
    },

    'pages of a logged-in session are not stored by caches' => static function () use ($clean, $user, $login, $open): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $page = $open('/auth/logout', $login('ada@example.com', 'a quiet morning by the river'));
        test_assert_contains('no-store', $page['response']['headers']['cache-control'] ?? '');
    },

    'with a code by email the login goes on at /auth/verify, and the emailed code logs in' => static function () use ($clean, $user, $factor, $wrongCode, $open, $post, $mailTo, $cookieOf, $loggedIn): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $factor('ada@example.com', 'email');
        $session = $open('/auth/login?next=/about');
        $response = $post('/auth/login', ['email' => 'ada@example.com', 'password' => 'a quiet morning by the river', 'next' => '/about'], $session);
        test_assert_same('/auth/verify', $response['headers']['location'] ?? null);
        test_assert_true(!$loggedIn($session['cookie']), 'not yet');
        $mail = $mailTo('ada@example.com');
        test_assert_same('Your login code', $mail['subject'] ?? null);
        preg_match('/\b(\d{6})\b/', $mail['text'], $code);
        $page = $open('/auth/verify', $session['cookie']);
        test_assert_same(200, $page['response']['status']);
        test_assert_contains('autocomplete="one-time-code"', $page['response']['body']);
        test_assert_contains('Send a new code', $page['response']['body']);
        test_assert_same(422, $post('/auth/verify', ['code' => $wrongCode($code[1])], $page)['status']);
        $done = $post('/auth/verify', ['code' => " {$code[1]} "], $page);
        test_assert_same('/about', $done['headers']['location'] ?? null);
        $cookie = $cookieOf($done);
        test_assert_true($cookie !== null && $cookie !== $session['cookie'], 'a new session token');
        test_assert_true($loggedIn($cookie));
    },

    'with an authenticator app the login asks for its code' => static function () use ($clean, $user, $factor, $open, $post, $cookieOf, $loggedIn): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $secret = $factor('ada@example.com', 'totp');
        $session = $open('/auth/login');
        test_assert_same('/auth/verify', $post('/auth/login', ['email' => 'ada@example.com', 'password' => 'a quiet morning by the river'], $session)['headers']['location'] ?? null);
        $page = $open('/auth/verify', $session['cookie']);
        test_assert_contains('authenticator app', $page['response']['body']);
        test_assert_true(!str_contains($page['response']['body'], 'Send a new code'));
        $done = $post('/auth/verify', ['code' => auth_totp_code($secret, intdiv(time(), 30))], $page);
        test_assert_same(auth_home(), $done['headers']['location'] ?? null);
        test_assert_true($loggedIn((string) $cookieOf($done)));
    },

    'without a pending login /auth/verify sends back to the login' => static function (): void {
        $response = test_http('GET', '/auth/verify');
        test_assert_same(303, $response['status']);
        test_assert_same('/auth/login', $response['headers']['location'] ?? null);
    },

    'wrong codes send back to the login after AUTH_CHALLENGE_ATTEMPTS' => static function () use ($clean, $user, $factor, $wrongCode, $open, $post): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $secret = $factor('ada@example.com', 'totp');
        $session = $open('/auth/login');
        $post('/auth/login', ['email' => 'ada@example.com', 'password' => 'a quiet morning by the river'], $session);
        $page = $open('/auth/verify', $session['cookie']);
        $wrong = $wrongCode(auth_totp_code($secret, intdiv(time(), 30)));
        for ($i = 1; $i < AUTH_CHALLENGE_ATTEMPTS; $i++) {
            test_assert_same(422, $post('/auth/verify', ['code' => $wrong], $page)['status']);
        }
        test_assert_same('/auth/login', $post('/auth/verify', ['code' => $wrong], $page)['headers']['location'] ?? null);
    },

    'a password reset does not skip the authenticator app, but counts as the email code' => static function () use ($clean, $user, $factor, $askLink, $mailTo, $tokenOf, $open, $post, $cookieOf, $loggedIn): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $factor('ada@example.com', 'totp');
        $askLink('/auth/password-reset', 'ada@example.com');
        $page = $open('/auth/password?token=' . $tokenOf($mailTo('ada@example.com')));
        $response = $post('/auth/password', ['token' => $tokenOf($mailTo('ada@example.com')), 'password' => 'another long secret phrase', 'password_confirm' => 'another long secret phrase'], $page);
        test_assert_same('/auth/verify', $response['headers']['location'] ?? null);
        test_assert_true(!$loggedIn($page['cookie']), 'the code is still needed');

        $clean();
        $user('bob@example.com', 'a quiet morning by the river');
        $factor('bob@example.com', 'email');
        $askLink('/auth/password-reset', 'bob@example.com');
        $token = $tokenOf($mailTo('bob@example.com'));
        $response = $post('/auth/password', ['token' => $token, 'password' => 'another long secret phrase', 'password_confirm' => 'another long secret phrase'], $open("/auth/password?token=$token"));
        test_assert_same(auth_home(), $response['headers']['location'] ?? null);
        test_assert_true($loggedIn((string) $cookieOf($response)));
    },

    'confirm it is you: the password again, then back where the user was' => static function () use ($clean, $user, $login, $open, $post, $cookieOf): void {
        test_assert_same('/auth/login', test_http('GET', '/auth/confirm')['headers']['location'] ?? null, 'only for a logged-in user');
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $page = $open('/auth/confirm?next=/dashboard/profile', $login('ada@example.com', 'a quiet morning by the river'));
        test_assert_contains('name="next" value="/dashboard/profile"', $page['response']['body']);
        test_assert_same(422, $post('/auth/confirm', ['password' => 'wrong', 'next' => '/dashboard/profile'], $page)['status']);
        $response = $post('/auth/confirm', ['password' => 'a quiet morning by the river', 'next' => '/dashboard/profile'], $page);
        test_assert_same('/dashboard/profile', $response['headers']['location'] ?? null);
        $again = $open('/auth/confirm', (string) $cookieOf($response));
        test_assert_same(auth_home(), $post('/auth/confirm', ['password' => 'a quiet morning by the river', 'next' => '//evil.example'], $again)['headers']['location'] ?? null, 'local paths only');
    },

    'an anonymous visitor is sent away from the logout page' => static function (): void {
        test_assert_same(303, test_http('GET', '/auth/logout')['status']);
    },

    'registration: the email gets a link, the link sets the password and logs in' => static function () use ($clean, $askLink, $mailTo, $tokenOf, $open, $post, $cookieOf, $loggedIn, $db): void {
        $clean();
        $response = $askLink('/auth/register', 'new@example.com');
        test_assert_same(303, $response['status']);
        test_assert_same('/auth/register', $response['headers']['location'] ?? null);

        $mail = $mailTo('new@example.com');
        test_assert_same('Finish creating your account', $mail['subject'] ?? null);
        test_assert_contains(test_http_server()['url'] . '/auth/password?token=', $mail['text'], 'absolute URL from APP_URL');
        test_assert_same(0, db_value('SELECT count(*) FROM users', [], $db()), 'no account until the password is chosen');

        $page = $open('/auth/password?token=' . $tokenOf($mail));
        test_assert_same(200, $page['response']['status']);
        test_assert_contains('value="new@example.com" readonly', $page['response']['body']);

        $fields = ['token' => $tokenOf($mail), 'password' => 'a quiet morning by the river', 'password_confirm' => 'a quiet morning by the river'];
        $saved = $post('/auth/password', $fields, $page);
        test_assert_same(303, $saved['status']);
        test_assert_true($loggedIn($cookieOf($saved) ?? ''));
        test_assert_same('user', db_value('SELECT role FROM users WHERE email = ?', ['new@example.com'], $db()), 'a basic user');
        test_assert_same(400, test_http('GET', '/auth/password?token=' . $tokenOf($mail))['status'], 'the link works once');
    },

    'the new password must pass the checks' => static function () use ($clean, $askLink, $mailTo, $tokenOf, $open, $post): void {
        $clean();
        $askLink('/auth/register', 'new@example.com');
        $token = $tokenOf($mailTo('new@example.com'));
        $page = $open('/auth/password?token=' . $token);
        $breached = $post('/auth/password', ['token' => $token, 'password' => 'password', 'password_confirm' => 'password'], $page);
        test_assert_same(422, $breached['status']);
        test_assert_contains('appeared in a data breach', $breached['body']);
        test_assert_contains('aria-invalid="true" aria-describedby="password-error"', $breached['body']);
        $mismatch = $post('/auth/password', ['token' => $token, 'password' => 'a quiet morning by the river', 'password_confirm' => 'other'], $page);
        test_assert_contains('do not match', $mismatch['body']);
        test_assert_same(200, test_http('GET', '/auth/password?token=' . $token)['status'], 'the link still works');
    },

    'registering an existing email and resetting an unknown one reveal nothing' => static function () use ($clean, $user, $askLink, $mailTo): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $existing = $askLink('/auth/register', 'ada@example.com');
        $new = $askLink('/auth/register', 'new@example.com');
        test_assert_same([$new['status'], $new['headers']['location']], [$existing['status'], $existing['headers']['location']]);
        test_assert_same('Set a new password', $mailTo('ada@example.com')['subject'] ?? null, 'the owner is told, not the visitor');

        $unknown = $askLink('/auth/password-reset', 'nobody@example.com');
        $known = $askLink('/auth/password-reset', 'ada@example.com');
        test_assert_same([$known['status'], $known['headers']['location']], [$unknown['status'], $unknown['headers']['location']]);
        test_assert_same('Finish creating your account', $mailTo('nobody@example.com')['subject'] ?? null);
    },

    'a password reset ends every other session of the user' => static function () use ($clean, $user, $login, $askLink, $mailTo, $tokenOf, $open, $post, $loggedIn): void {
        $clean();
        $user('ada@example.com', 'a quiet morning by the river');
        $elsewhere = $login('ada@example.com', 'a quiet morning by the river');
        $askLink('/auth/password-reset', 'ada@example.com');
        $token = $tokenOf($mailTo('ada@example.com'));
        $fields = ['token' => $token, 'password' => 'another long secret phrase', 'password_confirm' => 'another long secret phrase'];
        test_assert_same(303, $post('/auth/password', $fields, $open('/auth/password?token=' . $token))['status']);
        test_assert_true(!$loggedIn($elsewhere), 'the old session is gone');
        $login('ada@example.com', 'another long secret phrase');
    },

    'a disabled account gets no link' => static function () use ($clean, $user, $askLink, $mailTo): void {
        $clean();
        $user('off@example.com', 'a quiet morning by the river', 1);
        test_assert_same(303, $askLink('/auth/password-reset', 'off@example.com')['status']);
        test_assert_same(null, $mailTo('off@example.com'));
    },

    'an invalid link answers 400' => static function (): void {
        test_assert_same(400, test_http('GET', '/auth/password')['status']);
        $response = test_http('GET', '/auth/password?token=' . sess_new_token());
        test_assert_same(400, $response['status']);
        test_assert_contains('href="/auth/password-reset"', $response['body']);
    },

    'an invalid email is refused next to the field' => static function () use ($clean, $askLink): void {
        $clean();
        $response = $askLink('/auth/register', 'not-an-email');
        test_assert_same(422, $response['status']);
        test_assert_contains('<small id="email-error">Enter a valid email address.</small>', $response['body']);
    },

    'at most 3 links per email per hour' => static function () use ($clean, $askLink): void {
        $clean();
        foreach (range(1, AUTH_LINK_LIMITS['email'][0]) as $i) {
            test_assert_same(303, $askLink('/auth/password-reset', 'ada@example.com')['status']);
        }
        test_assert_same(429, $askLink('/auth/register', 'ADA@example.com')['status'], 'both pages, any case');
        test_assert_same(303, $askLink('/auth/register', 'bob@example.com')['status']);
    },
];
