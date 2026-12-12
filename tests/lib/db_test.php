<?php

declare(strict_types=1);

$removeDb = static function (string $path): void {
    foreach ([$path, $path . '-wal', $path . '-shm'] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
};

/** A fresh in-memory database with a small table. */
$memory = static function (): PDO {
    $pdo = db_connect(':memory:');
    $pdo->exec("CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, draft INTEGER NOT NULL DEFAULT 0);
                INSERT INTO posts (title, draft) VALUES ('First', 0), ('Second', 1), ('Third', 0);");
    return $pdo;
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

    'db_query binds values with their type' => static function () use ($memory): void {
        $types = db_query('SELECT typeof(?) AS i, typeof(?) AS s, typeof(?) AS n, typeof(?) AS b, typeof(?) AS f', [5, 'x', null, true, 1.5], $memory())->fetch();
        test_assert_same(['i' => 'integer', 's' => 'text', 'n' => 'null', 'b' => 'integer', 'f' => 'text'], $types);
    },

    'db_query accepts named parameters, with or without the colon' => static function () use ($memory): void {
        $pdo = $memory();
        test_assert_same('Second', db_value('SELECT title FROM posts WHERE id = :id', ['id' => 2], $pdo));
        test_assert_same('Third', db_value('SELECT title FROM posts WHERE id = :id', [':id' => 3], $pdo));
    },

    'db_all returns every row, LIMIT included' => static function () use ($memory): void {
        $rows = db_all('SELECT id, title FROM posts WHERE draft = ? ORDER BY id LIMIT ?', [false, 10], $memory());
        test_assert_same([['id' => 1, 'title' => 'First'], ['id' => 3, 'title' => 'Third']], $rows);
    },

    'db_one returns the first row or null' => static function () use ($memory): void {
        $pdo = $memory();
        test_assert_same(['title' => 'First'], db_one('SELECT title FROM posts ORDER BY id', [], $pdo));
        test_assert_same(null, db_one('SELECT title FROM posts WHERE id = ?', [99], $pdo));
    },

    'db_value returns the first column or null' => static function () use ($memory): void {
        $pdo = $memory();
        test_assert_same(3, db_value('SELECT COUNT(*) FROM posts', [], $pdo));
        test_assert_same(null, db_value('SELECT id FROM posts WHERE id = ?', [99], $pdo));
    },

    'db_run returns affected rows and db_last_id the new id' => static function () use ($memory): void {
        $pdo = $memory();
        test_assert_same(2, db_run('UPDATE posts SET draft = ? WHERE draft = ?', [1, 0], $pdo));
        test_assert_same(1, db_run('INSERT INTO posts (title) VALUES (?)', ['Fourth'], $pdo));
        test_assert_same(4, db_last_id($pdo));
    },

    'db_query keeps SQL and values apart' => static function () use ($memory): void {
        $pdo = $memory();
        $evil = "x'); DROP TABLE posts; --";
        db_run('INSERT INTO posts (title) VALUES (?)', [$evil], $pdo);
        test_assert_same($evil, db_value('SELECT title FROM posts WHERE id = ?', [db_last_id($pdo)], $pdo));
        test_assert_same(4, db_value('SELECT COUNT(*) FROM posts', [], $pdo));
    },

    'db_transaction commits and returns the result' => static function () use ($memory): void {
        $pdo = $memory();
        $id = db_transaction(static function (PDO $tx): int {
            db_run('INSERT INTO posts (title) VALUES (?)', ['Fourth'], $tx);
            return db_last_id($tx);
        }, $pdo);
        test_assert_same(4, $id);
        test_assert_same('Fourth', db_value('SELECT title FROM posts WHERE id = 4', [], $pdo));
        test_assert_true(!$pdo->inTransaction(), 'transaction closed');
    },

    'db_transaction rolls back and rethrows' => static function () use ($memory): void {
        $pdo = $memory();
        $e = test_assert_throws(RuntimeException::class, static fn() => db_transaction(static function (PDO $tx): never {
            db_run('DELETE FROM posts', [], $tx);
            throw new RuntimeException('stop');
        }, $pdo));
        test_assert_same('stop', $e->getMessage());
        test_assert_same(3, db_value('SELECT COUNT(*) FROM posts', [], $pdo));
        test_assert_true(!$pdo->inTransaction(), 'transaction closed');
    },

    'db_transaction rejects nesting' => static function () use ($memory): void {
        $pdo = $memory();
        test_assert_throws(LogicException::class, static fn() => db_transaction(static fn(PDO $tx) => db_transaction(static fn() => null, $tx), $pdo));
        test_assert_true(!$pdo->inTransaction(), 'outer transaction rolled back');
    },

    'db_transaction takes the write lock immediately' => static function () use ($removeDb): void {
        $path = tempnam(sys_get_temp_dir(), 'peirce-db-test-');
        try {
            $first = db_connect($path);
            $second = db_connect($path);
            $second->exec('PRAGMA busy_timeout = 0');
            db_transaction(static function () use ($second): void {
                // With BEGIN IMMEDIATE the first connection already holds the write lock, even before writing.
                test_assert_throws(PDOException::class, static fn() => $second->exec('BEGIN IMMEDIATE'));
            }, $first);
        } finally {
            $removeDb($path);
        }
    },
];
