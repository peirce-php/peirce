<?php

declare(strict_types=1);

/*
 * SQLite connection (D2). One connection per process, memoized.
 */

/**
 * Opens a connection with the framework's settings:
 * exceptions on errors, associative fetch, WAL, foreign keys on, waiting on locks.
 */
function db_connect(string $path): PDO
{
    $pdo = new PDO('sqlite:' . $path, options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');
    return $pdo;
}

/**
 * The process's connection. The file comes from DB_PATH (default: database.sqlite in the project root).
 */
function db_connection(): PDO
{
    static $pdo = null;
    return $pdo ??= db_connect(config_get('DB_PATH', config_root() . '/database.sqlite'));
}
