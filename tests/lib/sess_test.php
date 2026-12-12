<?php

declare(strict_types=1);

/** A fresh, migrated in-memory database. */
$db = static function (): PDO {
    $pdo = db_connect(':memory:');
    migrate_run($pdo, migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)));
    return $pdo;
};
$now = 1_800_000_000;

return [
    'a new token is 43 base64url characters and valid' => static function (): void {
        $token = sess_new_token();
        test_assert_true(sess_token_valid($token), $token);
        test_assert_true(sess_new_token() !== $token, 'random');
    },

    'sess_token_valid rejects malformed tokens' => static function (): void {
        foreach (['', 'short', str_repeat('a', 42), str_repeat('a', 44), str_repeat('+', 43), "'; DROP TABLE x; --"] as $bad) {
            test_assert_true(!sess_token_valid($bad), test_export($bad));
        }
    },

    'without a cookie the session is empty and creates nothing' => static function () use ($db, $now): void {
        $pdo = $db();
        $session = sess_save(sess_load(null, $now, $pdo), $now, $pdo);
        test_assert_same(null, $session['token']);
        test_assert_same(null, sess_cookie($session));
        test_assert_same(0, db_value('SELECT COUNT(*) FROM sessions', [], $pdo));
    },

    'storing a value creates the session and the cookie' => static function () use ($db, $now): void {
        $pdo = $db();
        $session = sess_load(null, $now, $pdo);
        sess_set($session, 'user_id', 7);
        $session = sess_save($session, $now, $pdo);
        test_assert_true(sess_token_valid($session['token']));
        test_assert_same('__Host-sid=' . $session['token'] . '; Path=/; Secure; HttpOnly; SameSite=Lax', sess_cookie($session));
        test_assert_same(7, sess_get(sess_load($session['token'], $now + 1, $pdo), 'user_id'));
    },

    'the database stores the hash of the token, never the token' => static function () use ($db, $now): void {
        $pdo = $db();
        $session = sess_load(null, $now, $pdo);
        sess_set($session, 'k', 'v');
        $session = sess_save($session, $now, $pdo);
        test_assert_same([hash('sha256', $session['token'])], array_column(db_all('SELECT id FROM sessions', [], $pdo), 'id'));
    },

    'an existing session does not resend the cookie' => static function () use ($db, $now): void {
        $pdo = $db();
        $first = sess_load(null, $now, $pdo);
        sess_set($first, 'k', 'v');
        $first = sess_save($first, $now, $pdo);
        $again = sess_save(sess_load($first['token'], $now + 10, $pdo), $now + 10, $pdo);
        test_assert_same($first['token'], $again['token']);
        test_assert_same(null, sess_cookie($again));
    },

    'sess_get returns the default and sess_forget removes' => static function () use ($db, $now): void {
        $session = sess_load(null, $now, $db());
        test_assert_same('none', sess_get($session, 'missing', 'none'));
        sess_set($session, 'k', 'v');
        sess_forget($session, 'k');
        test_assert_same(null, sess_get($session, 'k'));
    },

    'an unknown or malformed cookie gives an empty session' => static function () use ($db, $now): void {
        $pdo = $db();
        test_assert_same([], sess_load(sess_new_token(), $now, $pdo)['data']);
        test_assert_same([], sess_load('not a token', $now, $pdo)['data']);
    },

    'the idle timeout expires a session and deletes it' => static function () use ($db, $now): void {
        $pdo = $db();
        $session = sess_load(null, $now, $pdo);
        sess_set($session, 'k', 'v');
        $token = sess_save($session, $now, $pdo)['token'];
        test_assert_same('v', sess_get(sess_load($token, $now + 7199, $pdo), 'k'), 'still valid just before');
        test_assert_same([], sess_load($token, $now + 7200, $pdo)['data']);
        test_assert_same(0, db_value('SELECT COUNT(*) FROM sessions', [], $pdo));
    },

    'activity extends the idle timeout but never past the absolute lifetime' => static function () use ($db, $now): void {
        $pdo = $db();
        $session = sess_load(null, $now, $pdo);
        sess_set($session, 'k', 'v');
        $token = sess_save($session, $now, $pdo)['token'];
        // A request every hour keeps the session alive…
        for ($hour = 1; $hour <= 11; $hour++) {
            sess_save(sess_load($token, $now + $hour * 3600, $pdo), $now + $hour * 3600, $pdo);
        }
        test_assert_same('v', sess_get(sess_load($token, $now + 11 * 3600 + 1, $pdo), 'k'));
        // …until 12 hours after it was created.
        test_assert_same([], sess_load($token, $now + 43200, $pdo)['data']);
    },

    'sess_regenerate issues a new token, deletes the old one and keeps the data' => static function () use ($db, $now): void {
        $pdo = $db();
        $session = sess_load(null, $now, $pdo);
        sess_set($session, 'user_id', 7);
        sess_set($session, '_csrf', 'old');
        $old = sess_save($session, $now, $pdo);
        $session = sess_load($old['token'], $now, $pdo);
        sess_regenerate($session);
        $new = sess_save($session, $now, $pdo);
        test_assert_true($new['token'] !== $old['token']);
        test_assert_contains('__Host-sid=' . $new['token'], (string) sess_cookie($new));
        test_assert_same([], sess_load($old['token'], $now, $pdo)['data'], 'old token is dead');
        test_assert_same(['user_id' => 7], sess_load($new['token'], $now, $pdo)['data'], 'data kept, CSRF token dropped');
    },

    'sess_destroy deletes the session and clears the cookie' => static function () use ($db, $now): void {
        $pdo = $db();
        $session = sess_load(null, $now, $pdo);
        sess_set($session, 'k', 'v');
        $token = sess_save($session, $now, $pdo)['token'];
        $session = sess_load($token, $now, $pdo);
        sess_destroy($session);
        $session = sess_save($session, $now, $pdo);
        test_assert_same('__Host-sid=; Path=/; Secure; HttpOnly; SameSite=Lax; Max-Age=0', sess_cookie($session));
        test_assert_same(0, db_value('SELECT COUNT(*) FROM sessions', [], $pdo));
    },

    'sess_gc deletes only expired sessions' => static function () use ($db, $now): void {
        $pdo = $db();
        foreach ([$now - 10_000, $now] as $start) {
            $session = sess_load(null, $start, $pdo);
            sess_set($session, 'k', 'v');
            sess_save($session, $start, $pdo);
        }
        test_assert_same(1, sess_gc($now, $pdo));
        test_assert_same(1, db_value('SELECT COUNT(*) FROM sessions', [], $pdo));
    },

    'sess_settings reads the timeouts and rejects nonsense' => static function (): void {
        test_assert_same(['idle' => 7200, 'lifetime' => 43200], sess_settings());
        $run = test_php('require "bootstrap.php"; sess_settings();', ['SESSION_IDLE_TIMEOUT' => '-5']);
        test_assert_same(1, $run['code']);
        test_assert_contains('SESSION_IDLE_TIMEOUT must be a positive number of seconds', $run['stderr']);
    },

    'the session saved at shutdown survives an exit, as after http_redirect()' => static function (): void {
        $dir = sys_get_temp_dir() . '/peirce-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            $db = $dir . '/app.sqlite';
            migrate_run(db_connect($db), migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)));
            // The same wiring as public/index.php, then a value stored right before exit.
            $run = test_php(
                'require "bootstrap.php";'
                . ' $g_session = sess_load(null, time());'
                . ' register_shutdown_function(static function () use (&$g_session): void { sess_respond($g_session, time()); });'
                . ' sess_set($g_session, "user_id", 7);'
                . ' exit;',
                ['DB_PATH' => $db],
            );
            test_assert_same(0, $run['code'], $run['stderr']);
            test_assert_same('{"user_id":7}', db_value('SELECT data FROM sessions', [], db_connect($db)));
        } finally {
            test_remove_dir($dir);
        }
    },
];
