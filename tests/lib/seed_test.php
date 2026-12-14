<?php

declare(strict_types=1);

$fixtures = config_root() . '/tests/fixtures/seeds';
$sources = ['first' => $fixtures . '/first', 'second' => $fixtures . '/second'];

/** An in-memory database with the table the fixture seeds write to. */
$db = static function (): PDO {
    $pdo = db_connect(':memory:');
    $pdo->exec('CREATE TABLE tags (name TEXT NOT NULL) STRICT');
    return $pdo;
};

/** The rows the fixture seeds wrote, in order. */
$tags = static fn(PDO $pdo): array => array_column(db_all('SELECT name FROM tags ORDER BY rowid', [], $pdo), 'name');

return [
    'seed_sources starts with the application, then the modules in order' => static function (): void {
        test_assert_same(['core' => '/app/seeds'], seed_sources('/app', []));
        test_assert_same(
            ['core' => '/app/seeds', 'auth' => '/app/modules/auth/seeds', 'blog' => '/app/modules/blog/seeds'],
            seed_sources('/app', ['auth', 'blog']),
        );
    },

    'seed_files lists sources in order and development seeds only in development' => static function () use ($sources): void {
        test_assert_same(
            ['first/0001_tags.php', 'first/0002_demo.dev.php', 'second/0001_more.php'],
            array_column(seed_files($sources, true), 'id'),
        );
        test_assert_same(['first/0001_tags.php', 'second/0001_more.php'], array_column(seed_files($sources, false), 'id'));
    },

    'seed_files skips a missing directory and rejects a badly named file' => static function () use ($fixtures): void {
        test_assert_same([], seed_files(['none' => $fixtures . '/does-not-exist'], true));
        test_assert_throws(UnexpectedValueException::class, static fn() => seed_files(['x' => $fixtures . '/badname'], true));
    },

    'seed_run runs every seed once' => static function () use ($sources, $db, $tags): void {
        $pdo = $db();
        $seeds = seed_files($sources, true);
        test_assert_same(array_column($seeds, 'id'), seed_run($pdo, $seeds));
        test_assert_same(['first', 'demo', 'second'], $tags($pdo));
        test_assert_same([], seed_run($pdo, $seeds), 'second run does nothing');
        test_assert_same(['first', 'demo', 'second'], $tags($pdo));
        test_assert_same(['first/0001_tags.php', 'first/0002_demo.dev.php', 'second/0001_more.php'], seed_applied($pdo));
    },

    'a development seed left out in production runs later in development' => static function () use ($sources, $db, $tags): void {
        $pdo = $db();
        seed_run($pdo, seed_files($sources, false));
        test_assert_same(['first/0002_demo.dev.php'], seed_run($pdo, seed_files($sources, true)));
        test_assert_same(['first', 'second', 'demo'], $tags($pdo));
    },

    'a failing seed is rolled back and not recorded' => static function () use ($fixtures, $db, $tags): void {
        $pdo = $db();
        $e = test_assert_throws(RuntimeException::class, static fn() => seed_run($pdo, seed_files(['bad' => $fixtures . '/bad'], true)));
        test_assert_same('Seed failed on purpose', $e->getMessage());
        test_assert_same([], $tags($pdo), 'no half-written data');
        test_assert_same([], seed_applied($pdo));
    },

    'a seed file must return a function' => static function () use ($fixtures, $db): void {
        test_assert_throws(UnexpectedValueException::class, static fn() => seed_run($db(), seed_files(['x' => $fixtures . '/notclosure'], true)));
    },

    'peirce seed refuses to run with pending migrations' => static function (): void {
        $dir = sys_get_temp_dir() . '/peirce-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            $run = test_php(
                '$argv = ["peirce", "seed"]; require "bootstrap.php"; require "lib/migrate.php"; require "lib/seed.php";'
                . ' require "lib/cli.php"; exit(cli_main($argv, getcwd()));',
                ['DB_PATH' => $dir . '/app.sqlite'],
            );
            test_assert_same(1, $run['code'], $run['stdout']);
            test_assert_contains('run `peirce migrate` first', $run['stderr']);
        } finally {
            test_remove_dir($dir);
        }
    },

    'peirce seed creates the first admin and the demo content only in development' => static function (): void {
        $dir = sys_get_temp_dir() . '/peirce-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $db = $dir . '/app.sqlite';
        $cli = static fn(string $command, array $env): array => test_php(
            '$argv = ["peirce", "' . $command . '"]; require "bootstrap.php"; require "lib/migrate.php"; require "lib/seed.php";'
            . ' require "lib/cli.php"; exit(cli_main($argv, getcwd()));',
            ['DB_PATH' => $db, 'MAIL_URL' => 'log://', 'MAIL_FROM' => 'noreply@peirce.test', 'APP_URL' => 'https://example.test', ...$env],
        );
        try {
            test_assert_same(0, $cli('migrate', [])['code']);

            $missing = $cli('seed', ['APP_ENV' => 'production', 'ADMIN_EMAIL' => '']);
            test_assert_true($missing['code'] !== 0, 'no ADMIN_EMAIL: it fails');
            test_assert_same([], seed_applied(db_connect($db)), 'and records nothing');

            $production = $cli('seed', ['APP_ENV' => 'production', 'ADMIN_EMAIL' => 'Admin@Example.com']);
            test_assert_same(0, $production['code'], $production['stderr']);
            test_assert_same("Seeded auth/0001_admin.php\n", $production['stdout']);
            test_assert_contains('Choose your password', $production['stderr'], 'the invite email');
            test_assert_true(!str_contains($production['stderr'], 'token='), 'its link, with the token, never in production logs');
            test_assert_contains('"event":"auth.invited"', $production['stderr'], 'the invite is a security event');
            $pdo = db_connect($db);
            test_assert_same('admin', db_value('SELECT role FROM users WHERE email = ?', ['admin@example.com'], $pdo));
            test_assert_same(0, (int) db_value('SELECT count(*) FROM posts', [], $pdo), 'no demo content in production');

            $development = $cli('seed', ['APP_ENV' => 'development']);
            test_assert_same("Seeded blog/0001_demo.dev.php\n", $development['stdout'], $development['stderr']);
            test_assert_same(3, (int) db_value("SELECT count(*) FROM posts WHERE status = 'published'", [], $pdo));
            test_assert_same("Nothing to seed.\n", $cli('seed', ['APP_ENV' => 'development'])['stdout']);
        } finally {
            test_remove_dir($dir);
        }
    },
];
