<?php

declare(strict_types=1);

/** An empty session on a fresh, migrated in-memory database. */
$session = static function (): array {
    $pdo = db_connect(':memory:');
    migrate_run($pdo, migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)));
    return sess_load(null, 1_800_000_000, $pdo);
};

/** Runs $code after the bootstrap in a separate process and appends the final HTTP status to stderr. */
$run = static fn(string $code): array => test_php(
    'require "bootstrap.php";'
    . ' register_shutdown_function(static function (): void { fwrite(STDERR, "status=" . http_response_code()); });'
    . $code,
);

/** A fresh, migrated in-memory database. */
$db = static function (): PDO {
    $pdo = db_connect(':memory:');
    migrate_run($pdo, migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)));
    return $pdo;
};

/** Inserts a user and returns its id. */
$user = static function (PDO $pdo, string $email, string $hash, ?int $disabledAt = null): int {
    db_run(
        'INSERT INTO users (email, password_hash, disabled_at, created_at, updated_at) VALUES (?, ?, ?, 1, 1)',
        [$email, $hash, $disabledAt],
        $pdo,
    );
    return db_last_id($pdo);
};

/** Ranges of a few known passwords (tests/fixtures/auth/pwned): "password" is breached, the two long sentences are not. */
$pwned = 'file://' . config_root() . '/tests/fixtures/auth/pwned/{prefix}.txt';
$now = 1_800_000_000;

$policy = [
    'admin' => ['posts.edit', 'posts.delete', 'users.manage'],
    'editor' => ['posts.edit'],
];

return [
    'auth_password_hash uses Argon2id with the framework parameters' => static function (): void {
        $hash = auth_password_hash('correct horse battery staple');
        test_assert_true(str_starts_with($hash, '$argon2id$v=19$m=65536,t=4,p=1$'), $hash);
        test_assert_true(auth_password_hash('correct horse battery staple') !== $hash, 'salted');
    },

    'auth_password_verify accepts the right password only' => static function (): void {
        $hash = auth_password_hash('correct horse battery staple');
        test_assert_true(auth_password_verify('correct horse battery staple', $hash));
        test_assert_true(!auth_password_verify('Correct horse battery staple', $hash));
        test_assert_true(!auth_password_verify('', $hash));
    },

    'auth_password_verify is false for a missing user' => static function (): void {
        test_assert_same(false, auth_password_verify('anything', null));
        test_assert_same(false, auth_password_verify('', null));
    },

    'the dummy hash has the same parameters as real hashes (same verify time)' => static function (): void {
        test_assert_same(password_get_info(auth_password_hash('x')), password_get_info(AUTH_DUMMY_HASH));
        test_assert_true(!auth_password_needs_rehash(AUTH_DUMMY_HASH), 'update AUTH_DUMMY_HASH with AUTH_ARGON2_OPTIONS');
    },

    'auth_password_needs_rehash flags hashes made otherwise' => static function (): void {
        test_assert_true(!auth_password_needs_rehash(auth_password_hash('x')));
        test_assert_true(auth_password_needs_rehash(password_hash('x', PASSWORD_BCRYPT)));
        test_assert_true(auth_password_needs_rehash(password_hash('x', PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1])));
    },

    'an anonymous session has no user' => static function () use ($session): void {
        test_assert_same(null, auth_user_id($session()));
    },

    'auth_login regenerates the session and stores the user id' => static function () use ($session): void {
        $state = $session();
        $state['token'] = sess_new_token();
        $old = $state['token'];
        csrf_token($state);
        auth_login($state, 42, 1_800_000_000, []);
        test_assert_same(42, auth_user_id($state));
        test_assert_same(null, $state['token'], 'a new token is issued at save');
        test_assert_same([$old], $state['stale'], 'the old token is deleted at save');
        test_assert_same(null, sess_get($state, '_csrf'), 'the CSRF token is dropped');
    },

    'auth_user_id ignores a value that is not an id' => static function () use ($session): void {
        $state = $session();
        sess_set($state, AUTH_SESSION_KEY, '42');
        test_assert_same(null, auth_user_id($state));
    },

    'auth_logout empties the session' => static function () use ($session): void {
        $state = $session();
        auth_login($state, 42, 1_800_000_000, []);
        sess_set($state, 'cart', [1, 2]);
        auth_logout($state);
        test_assert_same(null, auth_user_id($state));
        test_assert_same([], $state['data']);
    },

    'auth_require returns the id of the logged-in user' => static function () use ($session): void {
        $state = $session();
        auth_login($state, 42, 1_800_000_000, []);
        test_assert_same(42, auth_require($state));
    },

    'auth_require redirects an anonymous visitor and stops the page' => static function () use ($run): void {
        $result = $run(
            ' $session = sess_load(null, time(), db_connect(":memory:"));'
            . ' auth_require($session);'
            . ' echo "page ran";',
        );
        test_assert_same(0, $result['code'], $result['stderr']);
        test_assert_same('', $result['stdout']);
        test_assert_contains('status=303', $result['stderr']);
    },

    'auth_can denies by default' => static function () use ($policy): void {
        test_assert_true(auth_can($policy, 'admin', 'users.manage'));
        test_assert_true(auth_can($policy, 'editor', 'posts.edit'));
        test_assert_true(!auth_can($policy, 'editor', 'posts.delete'), 'permission not granted to the role');
        test_assert_true(!auth_can($policy, 'guest', 'posts.edit'), 'unknown role');
        test_assert_true(!auth_can($policy, null, 'posts.edit'), 'no role');
        test_assert_true(!auth_can($policy, 'admin', 'posts.publish'), 'unknown permission');
        test_assert_true(!auth_can([], 'admin', 'posts.edit'), 'empty policy');
    },

    'auth_deny discards the page and sends 403 with the layout' => static function () use ($run): void {
        $result = $run(' ob_start(); echo "secret data"; auth_deny(); echo "page ran";');
        test_assert_same(0, $result['code'], $result['stderr']);
        test_assert_contains('status=403', $result['stderr']);
        test_assert_contains('<!DOCTYPE html>', $result['stdout']);
        test_assert_contains('<h1>Forbidden</h1>', $result['stdout']);
        test_assert_true(!str_contains($result['stdout'], 'secret data'), 'earlier output discarded');
        test_assert_true(!str_contains($result['stdout'], 'page ran'), 'the page stops');
    },

    'auth_deny sends only the fragment to a partial htmx request' => static function () use ($run): void {
        $result = $run(
            ' $_SERVER["HTTP_HX_REQUEST"] = "true"; $_SERVER["HTTP_HX_REQUEST_TYPE"] = "partial";'
            . ' auth_deny();',
        );
        test_assert_contains('status=403', $result['stderr']);
        test_assert_contains('<h1>Forbidden</h1>', $result['stdout']);
        test_assert_true(!str_contains($result['stdout'], '<!DOCTYPE html>'), 'no layout');
    },
    'auth_attempt returns the id for the right password only' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'Ada@Example.com', auth_password_hash('a quiet morning by the river'));
        test_assert_same($id, auth_attempt('ada@example.com', 'a quiet morning by the river', $now, $pdo), 'email is case-insensitive');
        test_assert_same(null, auth_attempt('ada@example.com', 'wrong', $now, $pdo));
        test_assert_same(null, auth_attempt('nobody@example.com', 'a quiet morning by the river', $now, $pdo));
    },

    'auth_attempt refuses a disabled account, even with the right password' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $user($pdo, 'ada@example.com', auth_password_hash('a quiet morning by the river'), $now);
        test_assert_same(null, auth_attempt('ada@example.com', 'a quiet morning by the river', $now, $pdo));
    },

    'auth_attempt replaces a hash made with old parameters' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'ada@example.com', password_hash('a quiet morning by the river', PASSWORD_BCRYPT));
        test_assert_same($id, auth_attempt('ada@example.com', 'a quiet morning by the river', $now, $pdo));
        $row = db_one('SELECT password_hash, updated_at FROM users WHERE id = ?', [$id], $pdo);
        test_assert_true(str_starts_with($row['password_hash'], '$argon2id$'), $row['password_hash']);
        test_assert_same($now, $row['updated_at']);
    },

    'auth_password_errors checks length, confirmation and email' => static function () use ($pwned): void {
        test_assert_same(['password' => 'This field is required.'], auth_password_errors('', '', 'ada@example.com', $pwned));
        test_assert_same(['password' => 'Use at least 8 characters.'], auth_password_errors('short', 'short', 'ada@example.com', $pwned));
        $long = str_repeat('é', AUTH_PASSWORD_MAX_LENGTH + 1);
        test_assert_same(['password' => 'Use at most 128 characters.'], auth_password_errors($long, $long, 'ada@example.com', $pwned));
        test_assert_same(
            ['password_confirm' => 'The two passwords do not match.'],
            auth_password_errors('a quiet morning by the river', 'a quiet morning by the sea', 'ada@example.com', $pwned),
        );
        test_assert_same(
            ['password' => 'Do not use your email address or the name of this site as your password.'],
            auth_password_errors('Ada@example.com', 'Ada@example.com', 'ada@example.com', $pwned),
        );
    },

    'passwords cannot be the words of this site: email, its local part, site, project, domain, with digits around' => static function (): void {
        $words = static fn(string $password, string $env = ''): string => test_php(
            'require "bootstrap.php"; echo json_encode(auth_password_is_context_word(' . var_export($password, true) . ', "ada.lovelace@example.com"));',
            $env === '' ? [] : ['APP_DOMAIN' => $env],
        )['stdout'];
        foreach (['ada.lovelace@example.com', 'Ada Lovelace', 'adalovelace1815', '2026' . PEIRCE_APP . '!', strtoupper(view_site_name())] as $password) {
            test_assert_same('true', $words($password), $password);
        }
        test_assert_same('true', $words('Shop.example!', 'shop.example.org'), 'the domain without its last part');
        test_assert_same('false', $words('a quiet morning by the river'));
        test_assert_same('false', $words('ada'), 'too short to be checked (the length rule refuses it anyway)');
        test_assert_same('false', $words('lovelace and the analytical engine'), 'a word inside a sentence is fine');
    },

    'auth_password_errors refuses breached passwords and accepts the others' => static function () use ($pwned): void {
        test_assert_contains('data breach', auth_password_errors('password', 'password', 'ada@example.com', $pwned)['password'] ?? '');
        test_assert_same([], auth_password_errors('a quiet morning by the river', 'a quiet morning by the river', 'ada@example.com', $pwned));
    },

    'auth_password_pwned ignores padding lines (count 0)' => static function () use ($pwned): void {
        test_assert_true(auth_password_pwned('password', $pwned));
        test_assert_true(auth_password_pwned('correct horse battery staple', $pwned));
        test_assert_true(!auth_password_pwned('a quiet morning by the river', $pwned), 'its suffix is there with count 0');
        test_assert_true(!auth_password_pwned('another long secret phrase', $pwned));
    },

    'auth_password_pwned never sends the prefix in clear text' => static function (): void {
        $e = test_assert_throws(InvalidArgumentException::class, static fn() => auth_password_pwned('x', 'http://api.pwnedpasswords.com/range/{prefix}'));
        test_assert_contains('https://', $e->getMessage());
    },

    'a failed lookup throws: no password is accepted unchecked' => static function (): void {
        test_assert_throws(ErrorException::class, static fn() => auth_password_pwned('x', 'file:///nonexistent/{prefix}.txt'));
    },

    'auth_token_create stores only the hash of the token' => static function () use ($db, $now): void {
        $pdo = $db();
        $token = auth_token_create('ada@example.com', $now, $pdo);
        test_assert_true(sess_token_valid($token), $token);
        test_assert_same(
            [['id' => hash('sha256', $token), 'email' => 'ada@example.com', 'expires_at' => $now + AUTH_TOKEN_LIFETIME]],
            db_all('SELECT id, email, expires_at FROM auth_tokens', [], $pdo),
        );
    },

    'auth_token_email accepts only valid, unexpired tokens' => static function () use ($db, $now): void {
        $pdo = $db();
        $token = auth_token_create('ada@example.com', $now, $pdo);
        test_assert_same('ada@example.com', auth_token_email($token, $now + AUTH_TOKEN_LIFETIME - 1, $pdo));
        test_assert_same(null, auth_token_email($token, $now + AUTH_TOKEN_LIFETIME, $pdo), 'expired');
        test_assert_same(null, auth_token_email(sess_new_token(), $now, $pdo), 'unknown');
        test_assert_same(null, auth_token_email('', $now, $pdo), 'empty');
        test_assert_same(null, auth_token_email(hash('sha256', $token), $now, $pdo), 'the stored hash is not a token');
    },

    'auth_token_email refuses the token of a disabled account' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $user($pdo, 'ada@example.com', auth_password_hash('x'), $now);
        test_assert_same(null, auth_token_email(auth_token_create('ada@example.com', $now, $pdo), $now, $pdo));
    },

    'auth_token_create deletes expired tokens' => static function () use ($db, $now): void {
        $pdo = $db();
        auth_token_create('ada@example.com', $now, $pdo);
        auth_token_create('bob@example.com', $now + AUTH_TOKEN_LIFETIME, $pdo);
        test_assert_same(['bob@example.com'], array_column(db_all('SELECT email FROM auth_tokens', [], $pdo), 'email'));
    },

    'auth_set_password creates a basic user and uses up the tokens' => static function () use ($db, $now): void {
        $pdo = $db();
        $token = auth_token_create('ada@example.com', $now, $pdo);
        auth_token_create('ada@example.com', $now, $pdo);
        $id = auth_set_password('ada@example.com', 'a quiet morning by the river', $now, $pdo);
        $row = db_one('SELECT email, role, disabled_at, created_at FROM users WHERE id = ?', [$id], $pdo);
        test_assert_same(['email' => 'ada@example.com', 'role' => 'user', 'disabled_at' => null, 'created_at' => $now], $row);
        test_assert_same($id, auth_attempt('ada@example.com', 'a quiet morning by the river', $now, $pdo));
        test_assert_same(null, auth_token_email($token, $now, $pdo), 'single use');
        test_assert_same(0, db_value('SELECT count(*) FROM auth_tokens', [], $pdo));
    },

    'auth_set_password on an existing account ends its sessions only' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'ada@example.com', auth_password_hash('old password here'));
        $other = $user($pdo, 'bob@example.com', auth_password_hash('old password here'));
        foreach ([[$id, 'a'], [$id, 'b'], [$other, 'c']] as [$userId, $name]) {
            $state = sess_load(null, $now, $pdo);
            sess_set($state, AUTH_SESSION_KEY, $userId);
            sess_set($state, 'name', $name);
            sess_save($state, $now, $pdo);
        }
        test_assert_same($id, auth_set_password('ADA@example.com', 'a quiet morning by the river', $now, $pdo));
        test_assert_same(2, db_value('SELECT count(*) FROM users', [], $pdo), 'no new account');
        test_assert_same($id, auth_attempt('ada@example.com', 'a quiet morning by the river', $now, $pdo));
        test_assert_same(
            ['c'],
            array_column(db_all("SELECT json_extract(data, '$.name') AS name FROM sessions", [], $pdo), 'name'),
        );
    },

    'auth_login records when, from which device and IP: the profile lists it, auth_reauthenticated reads it' => static function () use ($session, $now): void {
        $state = $session();
        sess_set($state, '_challenge', ['user' => 42]);
        auth_login($state, 42, $now, ['HTTP_USER_AGENT' => 'Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'REMOTE_ADDR' => '203.0.113.9']);
        test_assert_same($now, sess_get($state, '_auth_at'));
        test_assert_same('Firefox on Linux', sess_get($state, '_device'));
        test_assert_same('203.0.113.9', sess_get($state, '_ip'));
        test_assert_same(null, sess_get($state, '_challenge'), 'a pending challenge is over');
        test_assert_true(auth_reauthenticated($state, $now + AUTH_REAUTH_WINDOW - 1));
        test_assert_true(!auth_reauthenticated($state, $now + AUTH_REAUTH_WINDOW), 'only for a while');
        auth_login($state, 42, $now, ['REMOTE_ADDR' => 'not an ip']);
        test_assert_same(null, sess_get($state, '_ip'));
        test_assert_true(!auth_reauthenticated($session(), $now), 'an anonymous session never is');
    },

    'auth_home is the dashboard when the project has it, else the home page' => static function (): void {
        test_assert_same(in_array('dashboard', PEIRCE_MODULES, true) ? '/dashboard' : '/', auth_home());
    },

    'auth_device names browser and system' => static function (): void {
        $cases = [
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36 Edg/140.0.0.0' => 'Edge on Windows',
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15' => 'Safari on macOS',
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/140.0 Mobile/15E148 Safari/604.1' => 'Chrome on iOS',
            'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36' => 'Chrome on Android',
            '' => 'A browser',
            'curl/8.0' => 'A browser',
        ];
        foreach ($cases as $agent => $device) {
            test_assert_same($device, auth_device($agent), $agent);
        }
    },

    'auth_second_factors reads the environment, and refuses unknown factors' => static function (): void {
        $run = static fn(string $value): array => test_php('require "bootstrap.php"; echo json_encode(auth_second_factors());', ['AUTH_SECOND_FACTORS' => $value]);
        test_assert_same('["totp","email"]', $run('totp, email,totp')['stdout']);
        test_assert_same('[]', $run('none')['stdout']);
        test_assert_contains('Unknown second factor', $run('sms')['stderr']);
    },

    'base32 round trip, RFC 4648' => static function (): void {
        test_assert_same('MZXW6YTBOI', auth_base32_encode('foobar'));
        test_assert_same('foobar', auth_base32_decode('mzxw 6ytb oi=='));
        $bytes = random_bytes(20);
        test_assert_same($bytes, auth_base32_decode(auth_base32_encode($bytes)));
        test_assert_same(32, strlen(auth_totp_secret()));
        test_assert_throws(InvalidArgumentException::class, static fn() => auth_base32_decode('not base32!'));
    },

    'auth_totp_code gives the codes of RFC 6238 (SHA-1, last 6 digits)' => static function (): void {
        $secret = auth_base32_encode('12345678901234567890');
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 2000000000 => '279037'] as $time => $code) {
            test_assert_same($code, auth_totp_code($secret, intdiv($time, 30)), "T=$time");
        }
    },

    'auth_totp_match accepts one step of drift, and never a step already used' => static function () use ($now): void {
        $secret = auth_totp_secret();
        $step = intdiv($now, 30);
        test_assert_same($step, auth_totp_match($secret, auth_totp_code($secret, $step), $now));
        test_assert_same($step - 1, auth_totp_match($secret, auth_totp_code($secret, $step - 1), $now));
        test_assert_same($step + 1, auth_totp_match($secret, auth_totp_code($secret, $step + 1), $now));
        test_assert_same(null, auth_totp_match($secret, auth_totp_code($secret, $step - 2), $now));
        test_assert_same(null, auth_totp_match($secret, auth_totp_code($secret, $step), $now, $step), 'used');
        test_assert_same(null, auth_totp_match($secret, 'abcdef', $now));
    },

    'auth_totp_uri is what authenticator apps read' => static function (): void {
        $uri = auth_totp_uri('JBSWY3DPEHPK3PXP', 'ada+x@example.com');
        $issuer = rawurlencode(view_site_name());
        test_assert_same("otpauth://totp/$issuer:ada%2Bx%40example.com?secret=JBSWY3DPEHPK3PXP&issuer=$issuer&algorithm=SHA1&digits=6&period=30", $uri);
    },

    'auth_totp_enable needs a right code, then gives recovery codes that work once' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'ada@example.com', 'x');
        $secret = auth_totp_secret();
        test_assert_same(null, auth_totp_enable($id, $secret, '000000' === auth_totp_code($secret, intdiv($now, 30)) ? '111111' : '000000', $now, $pdo));
        test_assert_same(null, db_value('SELECT second_factor FROM users WHERE id = ?', [$id], $pdo), 'nothing changes');
        $codes = auth_totp_enable($id, $secret, auth_totp_code($secret, intdiv($now, 30)), $now, $pdo);
        test_assert_same(AUTH_RECOVERY_CODES, count($codes));
        test_assert_true(preg_match('/^([a-z2-7]{4}-){5}[a-z2-7]{4}$/', $codes[0]) === 1, $codes[0]);
        test_assert_same(['totp', $secret], array_values(db_one('SELECT second_factor, totp_secret FROM users WHERE id = ?', [$id], $pdo)));
        test_assert_true(auth_recovery_code_use($id, strtoupper(str_replace('-', ' ', $codes[0])), $pdo), 'case and separators do not matter');
        test_assert_true(!auth_recovery_code_use($id, $codes[0], $pdo), 'once');
        test_assert_same(AUTH_RECOVERY_CODES - 1, auth_recovery_codes_left($id, $pdo));
        $other = $user($pdo, 'bob@example.com', 'x');
        test_assert_true(!auth_recovery_code_use($other, $codes[1], $pdo), 'only for their user');
        $new = auth_recovery_codes_create($id, $pdo);
        test_assert_true(!auth_recovery_code_use($id, $codes[1], $pdo), 'new codes replace the old ones');
        test_assert_true(auth_recovery_code_use($id, $new[0], $pdo));
    },

    'auth_second_factor_set turns the email code on, and off with the app and its codes' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'ada@example.com', 'x');
        $secret = auth_totp_secret();
        auth_totp_enable($id, $secret, auth_totp_code($secret, intdiv($now, 30)), $now, $pdo);
        auth_second_factor_set($id, 'email', $now, $pdo);
        test_assert_same(['email', null], array_values(db_one('SELECT second_factor, totp_secret FROM users WHERE id = ?', [$id], $pdo)));
        test_assert_same(0, auth_recovery_codes_left($id, $pdo));
        auth_second_factor_set($id, null, $now, $pdo);
        test_assert_same(null, db_value('SELECT second_factor FROM users WHERE id = ?', [$id], $pdo));
        test_assert_throws(InvalidArgumentException::class, static fn() => auth_second_factor_set($id, 'totp', $now, $pdo));
    },

    'without a second factor auth_login_or_challenge logs in at once' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'ada@example.com', 'x');
        $state = sess_load(null, $now, $pdo);
        test_assert_same('/about', auth_login_or_challenge($state, $id, '/about', $now, [], pdo: $pdo));
        test_assert_same($id, auth_user_id($state));
    },

    'with an authenticator app the login waits for its code, once, within its time' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'ada@example.com', 'x');
        $secret = auth_totp_secret();
        $codes = auth_totp_enable($id, $secret, auth_totp_code($secret, intdiv($now, 30) - 1), $now, $pdo);
        $state = sess_load(null, $now, $pdo);
        test_assert_same('/auth/verify', auth_login_or_challenge($state, $id, '/about', $now, [], pdo: $pdo));
        test_assert_same(null, auth_user_id($state), 'not logged in yet');
        test_assert_same(['user' => $id, 'factor' => 'totp', 'next' => '/about'], array_intersect_key(auth_challenge($state, $now), ['user' => 1, 'factor' => 1, 'next' => 1]));
        test_assert_same(null, auth_challenge($state, $now + AUTH_CHALLENGE_LIFETIME), 'its time is limited');
        test_assert_same(null, auth_challenge_verify($state, auth_totp_code($secret, intdiv($now, 30) - 1), $now, $pdo), 'the code used to turn it on');
        test_assert_same($id, auth_challenge_verify($state, auth_totp_code($secret, intdiv($now, 30)), $now, $pdo));
        test_assert_same(null, auth_challenge($state, $now), 'the challenge is over');

        auth_login_or_challenge($state, $id, '/', $now, [], pdo: $pdo);
        test_assert_same(null, auth_challenge_verify($state, auth_totp_code($secret, intdiv($now, 30)), $now, $pdo), 'a code works once');
        test_assert_same($id, auth_challenge_verify($state, $codes[0], $now, $pdo), 'a recovery code works too');
    },

    'wrong codes end the challenge after AUTH_CHALLENGE_ATTEMPTS, and a disabled account never passes' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'ada@example.com', 'x');
        $secret = auth_totp_secret();
        auth_totp_enable($id, $secret, auth_totp_code($secret, intdiv($now, 30) - 1), $now, $pdo);
        $state = sess_load(null, $now, $pdo);
        auth_login_or_challenge($state, $id, '/', $now, [], pdo: $pdo);
        $wrong = auth_totp_code($secret, intdiv($now, 30)) === '000000' ? '111111' : '000000';
        for ($i = 1; $i < AUTH_CHALLENGE_ATTEMPTS; $i++) {
            test_assert_same(null, auth_challenge_verify($state, $wrong, $now, $pdo));
            test_assert_true(auth_challenge($state, $now) !== null, "still on after $i");
        }
        auth_challenge_verify($state, $wrong, $now, $pdo);
        test_assert_same(null, auth_challenge($state, $now), 'over');
        test_assert_same(null, auth_challenge_verify($state, auth_totp_code($secret, intdiv($now, 30)), $now, $pdo), 'even with the right code');

        auth_login_or_challenge($state, $id, '/', $now, [], pdo: $pdo);
        db_run('UPDATE users SET disabled_at = 1 WHERE id = ?', [$id], $pdo);
        test_assert_same(null, auth_challenge_verify($state, auth_totp_code($secret, intdiv($now, 30)), $now, $pdo));
    },

    'an email code is sent at the start, and the link that set a password counts as it' => static function (): void {
        $run = test_php(
            'require "bootstrap.php"; require "lib/migrate.php"; $pdo = db_connect(":memory:");'
            . ' migrate_run($pdo, migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)));'
            . ' db_run("INSERT INTO users (email, password_hash, second_factor, created_at, updated_at) VALUES (?, ?, ?, 1, 1)", ["ada@example.com", "x", "email"], $pdo);'
            . ' $s = sess_load(null, 1000, $pdo);'
            . ' echo auth_login_or_challenge($s, 1, "/", 1000, [], pdo: $pdo), " ", json_encode(auth_user_id($s)), " ";'
            . ' $s2 = sess_load(null, 1000, $pdo);'
            . ' echo auth_login_or_challenge($s2, 1, "/", 1000, [], emailProven: true, pdo: $pdo), " ", json_encode(auth_user_id($s2));',
            ['MAIL_URL' => 'log://', 'MAIL_FROM' => 'noreply@example.com', 'APP_ENV' => 'development'],
        );
        test_assert_same(0, $run['code'], $run['stderr']);
        test_assert_same('/auth/verify null / 1', $run['stdout']);
        $mail = array_last(array_filter(
            array_map(static fn(string $l): ?array => json_decode($l, true), explode("\n", $run['stderr'])),
            static fn(?array $e): bool => ($e['subject'] ?? null) === 'Your login code',
        ));
        test_assert_true($mail !== null && preg_match('/\n\d{6}\n/', $mail['text']) === 1, 'the code is in the text, not in the subject');
    },

    'auth_sessions lists the user\'s sessions, auth_end_user_sessions ends only theirs' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $ada = $user($pdo, 'ada@example.com', 'x');
        $bob = $user($pdo, 'bob@example.com', 'x');
        foreach ([[$ada, 'Firefox/1'], [$ada, 'Chrome/1'], [$bob, 'Safari/1']] as $i => [$userId, $agent]) {
            $state = sess_load(null, $now + $i, $pdo);
            auth_login($state, $userId, $now + $i, ['HTTP_USER_AGENT' => $agent, 'REMOTE_ADDR' => "192.0.2.$i"]);
            sess_save($state, $now + $i, $pdo);
        }
        $sessions = auth_sessions($ada, $now + 5, $pdo);
        test_assert_same(['Chrome', 'Firefox'], array_column($sessions, 'device'), 'the newest first');
        test_assert_same(['192.0.2.1', '192.0.2.0'], array_column($sessions, 'ip'));
        $bobs = auth_sessions($bob, $now + 5, $pdo);
        test_assert_same(0, auth_end_user_sessions($ada, [$bobs[0]['id']], $pdo), 'not someone else\'s');
        test_assert_same(1, auth_end_user_sessions($ada, [$sessions[1]['id'], $sessions[1]['id']], $pdo));
        test_assert_same(['Chrome'], array_column(auth_sessions($ada, $now + 5, $pdo), 'device'));
        test_assert_same([], auth_sessions($ada, $now + 1_000_000, $pdo), 'expired sessions are not listed');
    },

    'auth_end_sessions ends the sessions of one user, or of every logged-in user, never the anonymous ones' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $ada = $user($pdo, 'ada@example.com', 'x');
        $bob = $user($pdo, 'bob@example.com', 'x');
        foreach ([[$ada, 'a'], [$ada, 'b'], [$bob, 'c'], [null, 'd']] as [$userId, $name]) {
            $state = sess_load(null, $now, $pdo);
            if ($userId !== null) {
                sess_set($state, AUTH_SESSION_KEY, $userId);
            }
            sess_set($state, 'name', $name);
            sess_save($state, $now, $pdo);
        }
        $names = static fn(): array => array_column(db_all("SELECT json_extract(data, '$.name') AS name FROM sessions ORDER BY name", [], $pdo), 'name');
        test_assert_same(2, auth_end_sessions($ada, $pdo));
        test_assert_same(['c', 'd'], $names());
        test_assert_same(1, auth_end_sessions(null, $pdo));
        test_assert_same(['d'], $names());
    },

    'auth_disable blocks the login and ends the sessions of the account' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'ada@example.com', auth_password_hash('a quiet morning by the river'));
        $state = sess_load(null, $now, $pdo);
        sess_set($state, AUTH_SESSION_KEY, $id);
        sess_save($state, $now, $pdo);
        auth_disable($id, $now + 5, $pdo);
        test_assert_same($now + 5, db_value('SELECT disabled_at FROM users WHERE id = ?', [$id], $pdo));
        test_assert_same(0, db_value('SELECT count(*) FROM sessions', [], $pdo));
        test_assert_same(null, auth_attempt('ada@example.com', 'a quiet morning by the river', $now + 6, $pdo));
        auth_disable($id, $now + 9, $pdo);
        test_assert_same($now + 5, db_value('SELECT disabled_at FROM users WHERE id = ?', [$id], $pdo), 'the first date stays');
    },

    'auth_link_url is built from APP_URL, never from the request' => static function (): void {
        $result = test_php(
            'require "bootstrap.php"; $_SERVER["HTTP_HOST"] = "evil.example"; echo auth_link_url("abc");',
            ['APP_URL' => 'https://example.com/'],
        );
        test_assert_same('https://example.com/auth/password?token=abc', $result['stdout'], $result['stderr']);
        test_assert_same(1, test_php('require "bootstrap.php"; auth_link_url("abc");', ['APP_URL' => ''])['code'], 'required');
    },

    'auth_login_limits: keys per IP, per account and IP, per account' => static function (): void {
        $limits = auth_login_limits('Ada@Example.com', '2001:db8:1:2:3:4:5:6');
        test_assert_same([
            'ip' => ['key' => 'login:ip:2001:db8:1:2::/64', 'limit' => 50, 'window' => 900],
            'account_ip' => ['key' => 'login:account-ip:ada@example.com 2001:db8:1:2::/64', 'limit' => 5, 'window' => 900],
            'account' => ['key' => 'login:account:ada@example.com', 'limit' => 100, 'window' => 3600],
        ], $limits);
    },

    'auth_limits_retry_after waits for the longest exhausted limit' => static function () use ($db, $now): void {
        $pdo = $db();
        $limits = auth_link_limits('ada@example.com', '192.0.2.1');
        test_assert_same(0, auth_limits_retry_after($limits, $now, $pdo));
        foreach (range(1, AUTH_LINK_LIMITS['email'][0]) as $i) {
            auth_limits_hit($limits, $now, $pdo);
        }
        test_assert_same(AUTH_LINK_LIMITS['email'][1], auth_limits_retry_after($limits, $now, $pdo));
        test_assert_same(0, auth_limits_retry_after(auth_link_limits('bob@example.com', '192.0.2.1'), $now, $pdo), 'other email, same IP');
        test_assert_same(0, auth_limits_retry_after([], $now, $pdo), 'no limits');
    },
    'auth_user_email: the logged-in, enabled user only' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $state = sess_load(null, $now, $pdo);
        test_assert_same(null, auth_user_email($state, $pdo), 'anonymous');
        auth_login($state, $user($pdo, 'ada@example.com', 'x'), $now, []);
        test_assert_same('ada@example.com', auth_user_email($state, $pdo));
        auth_login($state, $user($pdo, 'off@example.com', 'x', $now), $now, []);
        test_assert_same(null, auth_user_email($state, $pdo), 'disabled');
        auth_login($state, 999, $now, []);
        test_assert_same(null, auth_user_email($state, $pdo), 'deleted');
    },

    'auth_nav for an anonymous visitor: links, and no session created' => static function () use ($db, $now): void {
        $pdo = $db();
        $state = sess_load(null, $now, $pdo);
        $html = auth_nav($state, $pdo);
        test_assert_contains('<a href="/auth/register">Register</a>', $html);
        test_assert_contains('<a href="/auth/login">Log in</a>', $html);
        test_assert_true(!str_contains($html, '<form'), $html);
        test_assert_same([], $state['data']);
    },

    'auth_nav for a logged-in user: greeting and a log out form with CSRF' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $state = sess_load(null, $now, $pdo);
        auth_login($state, $user($pdo, '<b>@example.com', 'x'), $now, []);
        $html = auth_nav($state, $pdo);
        test_assert_contains('Hello, &lt;b&gt;@example.com', $html, 'escaped');
        test_assert_contains('<form method="post" action="/auth/logout">', $html);
        test_assert_contains('name="_csrf" value="' . sess_get($state, '_csrf') . '"', $html);
        test_assert_true(!str_contains($html, '/auth/login'), $html);
    },

    'auth_can: true in the policy grants every permission' => static function (): void {
        $policy = ['admin' => true, 'user' => [], 'editor' => ['blog.dashboard']];
        test_assert_true(auth_can($policy, 'admin', 'blog.dashboard'));
        test_assert_true(auth_can($policy, 'admin', 'anything.at.all'));
        test_assert_true(auth_can($policy, 'editor', 'blog.dashboard'));
        test_assert_true(!auth_can($policy, 'user', 'blog.dashboard'));
        test_assert_true(!auth_can($policy, null, 'blog.dashboard'), 'no role');
        test_assert_true(!auth_can(['admin' => false], 'admin', 'x'), 'only true grants everything');
    },

    'AUTH_POLICY: the admin can do everything, a basic user nothing' => static function (): void {
        test_assert_true(auth_can(AUTH_POLICY, 'admin', 'blog.dashboard'));
        test_assert_true(!auth_can(AUTH_POLICY, AUTH_DEFAULT_ROLE, 'blog.dashboard'));
    },

    'auth_user reads id, email and role of an enabled account' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $state = sess_load(null, $now, $pdo);
        test_assert_same(null, auth_user($state, $pdo));
        $id = $user($pdo, 'ada@example.com', 'x');
        db_run("UPDATE users SET role = 'admin' WHERE id = ?", [$id], $pdo);
        auth_login($state, $id, $now, []);
        test_assert_same(['id' => $id, 'email' => 'ada@example.com', 'role' => 'admin', 'second_factor' => null], auth_user($state, $pdo));
        db_run('UPDATE users SET disabled_at = 1 WHERE id = ?', [$id], $pdo);
        test_assert_same(null, auth_user($state, $pdo), 'disabled since the login');
    },

    'auth_invite gives an existing account the role, without an email' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $id = $user($pdo, 'ada@example.com', AUTH_DUMMY_HASH);
        auth_invite('ADA@example.com', 'admin', $now, $pdo); // no MAIL_URL here: an email would throw
        test_assert_same('admin', db_value('SELECT role FROM users WHERE id = ?', [$id], $pdo));
        test_assert_same(AUTH_DUMMY_HASH, db_value('SELECT password_hash FROM users WHERE id = ?', [$id], $pdo), 'password kept');
        test_assert_same(0, (int) db_value('SELECT count(*) FROM auth_tokens', [], $pdo), 'no link');
    },

    'auth_invite refuses a bad email, an unknown role and a disabled account' => static function () use ($db, $user, $now): void {
        $pdo = $db();
        $user($pdo, 'off@example.com', AUTH_DUMMY_HASH, 1);
        foreach (['', 'not-an-email'] as $email) {
            test_assert_throws(InvalidArgumentException::class, static fn() => auth_invite($email, 'admin', $now, $pdo), $email);
        }
        test_assert_throws(InvalidArgumentException::class, static fn() => auth_invite('ada@example.com', 'root', $now, $pdo));
        test_assert_throws(RuntimeException::class, static fn() => auth_invite('off@example.com', 'admin', $now, $pdo));
        test_assert_same(1, (int) db_value('SELECT count(*) FROM users', [], $pdo), 'nothing created');
    },

    'auth_invite creates the account with an unusable password and emails an invite link' => static function (): void {
        $run = test_php(
            'require "bootstrap.php"; require "lib/migrate.php"; $pdo = db_connect(":memory:");'
            . ' migrate_run($pdo, migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)));'
            . ' auth_invite("grace@example.com", "admin", time(), $pdo);'
            . ' $u = auth_user_by_email("grace@example.com", $pdo);'
            . ' echo json_encode([$u["role"], password_get_info($u["password_hash"])["algoName"],'
            . ' (int) db_value("SELECT count(*) FROM auth_tokens WHERE email = ?", ["grace@example.com"], $pdo)]);',
            // Development: only there does log:// write the text of the email, which this test reads.
            ['MAIL_URL' => 'log://', 'MAIL_FROM' => 'noreply@peirce.test', 'APP_URL' => 'https://example.test', 'APP_ENV' => 'development'],
        );
        test_assert_same('["admin","argon2id",1]', $run['stdout'], $run['stderr']);
        test_assert_contains('Choose your password', $run['stderr']);
        test_assert_contains('has been created for this email address', $run['stderr']);
        test_assert_contains('nobody can log in until a password is chosen', $run['stderr']);
    },
];
