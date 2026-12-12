<?php

declare(strict_types=1);

$removeDb = static function (string $path): void {
    foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
};

return [
    'db_connect sets WAL, foreign keys and busy_timeout' => static function () use ($removeDb): void {
        $path = tempnam(sys_get_temp_dir(), 'peirce-db-test-');
        try {
            $pdo = db_connect($path);
            test_assert_same('wal', $pdo->query('PRAGMA journal_mode')->fetchColumn());
            test_assert_same(1, $pdo->query('PRAGMA foreign_keys')->fetchColumn());
            test_assert_same(5000, $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        } finally {
            $removeDb($path);
        }
    },

    'db_connect throws on SQL errors' => static function (): void {
        test_assert_throws(PDOException::class, static fn() => db_connect(':memory:')->query('SELECT * FROM missing'));
    },

    'db_connect returns associative rows' => static function (): void {
        $row = db_connect(':memory:')->query("SELECT 1 AS id, 'a' AS name")->fetch();
        test_assert_same(['id' => 1, 'name' => 'a'], $row);
    },

    'db_connect enforces foreign keys' => static function (): void {
        $pdo = db_connect(':memory:');
        $pdo->exec('CREATE TABLE parent (id INTEGER PRIMARY KEY); CREATE TABLE child (parent_id INTEGER REFERENCES parent(id))');
        test_assert_throws(PDOException::class, static fn() => $pdo->exec('INSERT INTO child VALUES (99)'));
    },

    'db_connection uses DB_PATH and is memoized' => static function () use ($removeDb): void {
        // In a separate process: memoization lasts for the whole test process.
        $path = tempnam(sys_get_temp_dir(), 'peirce-db-test-');
        try {
            $run = test_php(
                'require "bootstrap.php"; echo db_connection() === db_connection() ? "same" : "different", " ",'
                . ' db_connection()->query("PRAGMA database_list")->fetch()["file"];',
                ['DB_PATH' => $path],
            );
        } finally {
            $removeDb($path);
        }
        test_assert_same('same ' . realpath(dirname($path)) . '/' . basename($path), $run['stdout']);
    },
];
