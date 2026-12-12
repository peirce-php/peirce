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
        auth_login($state, 42);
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
        auth_login($state, 42);
        sess_set($state, 'cart', [1, 2]);
        auth_logout($state);
        test_assert_same(null, auth_user_id($state));
        test_assert_same([], $state['data']);
    },

    'auth_require returns the id of the logged-in user' => static function () use ($session): void {
        $state = $session();
        auth_login($state, 42);
        test_assert_same(42, auth_require($state));
    },

    'auth_require redirects an anonymous visitor and stops the page' => static function () use ($run): void {
        $result = $run(
            ' $session = sess_load(null, time(), db_connect(":memory:"));'
            . ' auth_require($session, "/signin");'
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
];
