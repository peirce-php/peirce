<?php

declare(strict_types=1);

$fixtures = config_root() . '/tests/fixtures/migrations';
$sources = ['first' => $fixtures . '/first', 'second' => $fixtures . '/second'];

/** Names of the user tables of a database. */
$tables = static fn(PDO $pdo): array =>
    array_column(db_all("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name", [], $pdo), 'name');

return [
    'migrate_sources starts with the core, then the modules in order' => static function (): void {
        test_assert_same(['core' => '/app/migrations'], migrate_sources('/app', []));
        test_assert_same(
            ['core' => '/app/migrations', 'auth' => '/app/modules/auth/migrations', 'blog' => '/app/modules/blog/migrations'],
            migrate_sources('/app', ['auth', 'blog']),
        );
    },

    'migrate_files lists sources in order, files sorted by name' => static function () use ($sources): void {
        test_assert_same(
            ['first/0001_create_posts.sql', 'first/0002_add_draft.sql', 'second/0001_create_tags.sql'],
            array_column(migrate_files($sources), 'id'),
        );
    },

    'migrate_files skips a missing directory' => static function () use ($fixtures): void {
        test_assert_same([], migrate_files(['none' => $fixtures . '/does-not-exist']));
    },

    'migrate_files rejects a badly named file' => static function () use ($fixtures): void {
        test_assert_throws(UnexpectedValueException::class, static fn() => migrate_files(['x' => $fixtures . '/badname']));
    },

    'migrate_run applies every pending migration once' => static function () use ($sources, $tables): void {
        $pdo = db_connect(':memory:');
        $migrations = migrate_files($sources);
        test_assert_same(array_column($migrations, 'id'), migrate_run($pdo, $migrations));
        test_assert_same(['posts', 'schema_migrations', 'tags'], $tables($pdo));
        test_assert_same([], migrate_run($pdo, $migrations), 'second run does nothing');
    },

    'migrate_run applies only what is new' => static function () use ($sources): void {
        $pdo = db_connect(':memory:');
        migrate_run($pdo, migrate_files(['first' => $sources['first']]));
        test_assert_same(['second/0001_create_tags.sql'], migrate_run($pdo, migrate_files($sources)));
    },

    'migrate_applied records the checksum' => static function () use ($sources): void {
        $pdo = db_connect(':memory:');
        migrate_run($pdo, migrate_files($sources));
        test_assert_same(hash_file('sha256', $sources['first'] . '/0001_create_posts.sql'), migrate_applied($pdo)['first/0001_create_posts.sql']);
    },

    'a failing migration is rolled back entirely and not recorded' => static function () use ($fixtures, $tables): void {
        $pdo = db_connect(':memory:');
        test_assert_throws(PDOException::class, static fn() => migrate_run($pdo, migrate_files(['bad' => $fixtures . '/bad'])));
        test_assert_same(['schema_migrations'], $tables($pdo), 'no half-created table');
        test_assert_same([], migrate_applied($pdo));
    },

    'changing an applied migration is an error' => static function () use ($sources): void {
        $dir = sys_get_temp_dir() . '/peirce-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            copy($sources['first'] . '/0001_create_posts.sql', $dir . '/0001_create_posts.sql');
            $pdo = db_connect(':memory:');
            migrate_run($pdo, migrate_files(['first' => $dir]));
            file_put_contents($dir . '/0001_create_posts.sql', "\n-- edited", FILE_APPEND);
            $e = test_assert_throws(RuntimeException::class, static fn() => migrate_run($pdo, migrate_files(['first' => $dir])));
            test_assert_contains('was changed: first/0001_create_posts.sql', $e->getMessage());
        } finally {
            test_remove_dir($dir);
        }
    },

    'a missing applied migration is an error' => static function () use ($sources): void {
        $pdo = db_connect(':memory:');
        migrate_run($pdo, migrate_files($sources));
        $e = test_assert_throws(RuntimeException::class, static fn() => migrate_run($pdo, migrate_files(['first' => $sources['first']])));
        test_assert_contains('missing: second/0001_create_tags.sql', $e->getMessage());
    },

    'peirce migrate applies the core migrations to DB_PATH' => static function (): void {
        $dir = sys_get_temp_dir() . '/peirce-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            $run = static fn(): array => test_php(
                '$argv = ["peirce", "migrate"]; require "bootstrap.php"; require "lib/migrate.php"; require "lib/cli.php";'
                . ' exit(cli_main($argv, getcwd()));',
                ['DB_PATH' => $dir . '/app.sqlite'],
            );
            $first = $run();
            test_assert_same(0, $first['code'], $first['stderr']);
            $expected = array_column(migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)), 'id');
            test_assert_same(implode('', array_map(static fn(string $id): string => "Applied $id\n", $expected)) ?: "Nothing to migrate.\n", $first['stdout']);
            test_assert_same("Nothing to migrate.\n", $run()['stdout']);
        } finally {
            test_remove_dir($dir);
        }
    },
];
