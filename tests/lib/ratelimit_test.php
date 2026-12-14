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
    'hits are counted per key within the window' => static function () use ($db, $now): void {
        $pdo = $db();
        test_assert_same(1, ratelimit_hit('login:a', 60, $now, $pdo));
        test_assert_same(2, ratelimit_hit('login:a', 60, $now + 10, $pdo));
        test_assert_same(1, ratelimit_hit('login:b', 60, $now + 10, $pdo), 'other keys are independent');
        test_assert_same(3, ratelimit_hit('login:a', 60, $now + 59, $pdo));
    },

    'a new window starts when the old one ends' => static function () use ($db, $now): void {
        $pdo = $db();
        ratelimit_hit('k', 60, $now, $pdo);
        ratelimit_hit('k', 60, $now + 30, $pdo);
        test_assert_same(1, ratelimit_hit('k', 60, $now + 60, $pdo));
        test_assert_same(2, ratelimit_hit('k', 60, $now + 119, $pdo), 'the new window started at the first hit after the old one');
    },

    'ratelimit_retry_after is 0 below the limit, then the time left' => static function () use ($db, $now): void {
        $pdo = $db();
        test_assert_same(0, ratelimit_retry_after('k', 3, $now, $pdo), 'no hits');
        ratelimit_hit('k', 900, $now, $pdo);
        ratelimit_hit('k', 900, $now + 1, $pdo);
        test_assert_same(0, ratelimit_retry_after('k', 3, $now + 2, $pdo));
        ratelimit_hit('k', 900, $now + 2, $pdo);
        test_assert_same(898, ratelimit_retry_after('k', 3, $now + 2, $pdo));
        test_assert_same(1, ratelimit_retry_after('k', 3, $now + 899, $pdo));
        test_assert_same(0, ratelimit_retry_after('k', 3, $now + 900, $pdo), 'window over');
    },

    'ratelimit_clear forgets a key only' => static function () use ($db, $now): void {
        $pdo = $db();
        ratelimit_hit('a', 60, $now, $pdo);
        ratelimit_hit('b', 60, $now, $pdo);
        ratelimit_clear('a', $pdo);
        test_assert_same(1, ratelimit_hit('a', 60, $now, $pdo));
        test_assert_same(2, ratelimit_hit('b', 60, $now, $pdo));
    },

    'keys are stored as hashes and expired counters are deleted' => static function () use ($db, $now): void {
        $pdo = $db();
        ratelimit_hit('login:account:ada@example.com', 60, $now, $pdo);
        test_assert_same([hash('sha256', 'login:account:ada@example.com')], array_column(db_all('SELECT id FROM rate_limits', [], $pdo), 'id'));
        ratelimit_hit('other', 60, $now + 60, $pdo);
        test_assert_same(1, db_value('SELECT COUNT(*) FROM rate_limits', [], $pdo), 'the expired counter is gone');
    },

    'the window must be positive' => static function () use ($db, $now): void {
        $pdo = $db();
        test_assert_throws(InvalidArgumentException::class, static fn() => ratelimit_hit('k', 0, $now, $pdo));
    },

    'ratelimit_ip keeps IPv4 and reduces IPv6 to its /64' => static function (): void {
        test_assert_same('203.0.113.7', ratelimit_ip('203.0.113.7'));
        test_assert_same('2001:db8:1:2::/64', ratelimit_ip('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
        test_assert_same(ratelimit_ip('2001:db8:1:2::1'), ratelimit_ip('2001:0db8:0001:0002:ffff::'));
        test_assert_throws(InvalidArgumentException::class, static fn() => ratelimit_ip('not an ip'));
    },

    'ratelimit_deny discards the page and sends 429' => static function (): void {
        $run = test_php(
            'require "bootstrap.php";'
            . ' register_shutdown_function(static function (): void { fwrite(STDERR, "status=" . http_response_code()); });'
            . ' ob_start(); echo "secret"; ratelimit_deny(120); echo "page ran";',
        );
        test_assert_same(0, $run['code'], $run['stderr']);
        test_assert_contains('status=429', $run['stderr']);
        test_assert_contains('"event":"ratelimit.denied"', $run['stderr']);
        test_assert_contains('<h1>Too many requests</h1>', $run['stdout']);
        test_assert_true(!str_contains($run['stdout'], 'secret'), 'earlier output discarded');
        test_assert_true(!str_contains($run['stdout'], 'page ran'), 'the page stops');
    },
];
