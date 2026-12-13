<?php

declare(strict_types=1);

/*
 * SQLite access (D2). One connection per process, memoized; prepared queries only.
 *
 * Every query function takes the SQL, its parameters and, optionally, the connection
 * (default: db_connection()). Parameters are positional (list) or named (['id' => 1] for :id),
 * and each value is bound with its type: plain PDO::execute() would send everything as text.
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

/** The database file: DB_PATH, or <project name>.sqlite in the project root (PEIRCE_APP, D19). */
function db_path(): string
{
    return config_get('DB_PATH', config_root() . '/' . PEIRCE_APP . '.sqlite');
}

/**
 * The process's connection, to the file db_path() gives.
 */
function db_connection(): PDO
{
    static $pdo = null;
    return $pdo ??= db_connect(db_path());
}

/**
 * Prepares and executes a query, binding each parameter with its type.
 *
 * @param array<int|string, scalar|null> $params
 */
function db_query(string $sql, array $params = [], ?PDO $pdo = null): PDOStatement
{
    $statement = ($pdo ?? db_connection())->prepare($sql);
    foreach ($params as $key => $value) {
        $statement->bindValue(
            is_int($key) ? $key + 1 : ':' . ltrim($key, ':'),
            is_bool($value) ? (int) $value : $value,
            match (true) {
                $value === null => PDO::PARAM_NULL,
                is_int($value), is_bool($value) => PDO::PARAM_INT,
                default => PDO::PARAM_STR,
            },
        );
    }
    $statement->execute();
    return $statement;
}

/**
 * All the rows of a query.
 *
 * @param array<int|string, scalar|null> $params
 * @return list<array<string, mixed>>
 */
function db_all(string $sql, array $params = [], ?PDO $pdo = null): array
{
    return db_query($sql, $params, $pdo)->fetchAll();
}

/**
 * The first row of a query, or null if there is none.
 *
 * @param array<int|string, scalar|null> $params
 * @return array<string, mixed>|null
 */
function db_one(string $sql, array $params = [], ?PDO $pdo = null): ?array
{
    $row = db_query($sql, $params, $pdo)->fetch();
    return $row === false ? null : $row;
}

/**
 * The first column of the first row, or null if there is no row.
 *
 * @param array<int|string, scalar|null> $params
 */
function db_value(string $sql, array $params = [], ?PDO $pdo = null): mixed
{
    $value = db_query($sql, $params, $pdo)->fetchColumn();
    return $value === false ? null : $value;
}

/**
 * Runs a statement that changes data (INSERT, UPDATE, DELETE…) and returns the number of affected rows.
 * After an INSERT, the new id is available with db_last_id().
 *
 * @param array<int|string, scalar|null> $params
 */
function db_run(string $sql, array $params = [], ?PDO $pdo = null): int
{
    return db_query($sql, $params, $pdo)->rowCount();
}

/** Id of the last row inserted on the connection. */
function db_last_id(?PDO $pdo = null): int
{
    return (int) ($pdo ?? db_connection())->lastInsertId();
}

/**
 * Runs $fn inside a transaction and returns its result: commit if it ends normally,
 * rollback and rethrow if it throws. $fn receives the connection.
 *
 * It starts with BEGIN IMMEDIATE, which takes the write lock up front: with SQLite this avoids
 * the deadlock of two transactions that both start reading and then both try to write.
 * Nested transactions are not supported: they would hide which level owns the commit.
 *
 * @template T
 * @param callable(PDO): T $fn
 * @return T
 */
function db_transaction(callable $fn, ?PDO $pdo = null): mixed
{
    $pdo ??= db_connection();
    if ($pdo->inTransaction()) {
        throw new LogicException('Nested transactions are not supported');
    }
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        $result = $fn($pdo);
        $pdo->exec('COMMIT');
        return $result;
    } catch (Throwable $e) {
        // Some SQLite errors already roll back on their own: ROLLBACK again would throw and hide $e.
        if ($pdo->inTransaction()) {
            $pdo->exec('ROLLBACK');
        }
        throw $e;
    }
}

/**
 * Copies the database into the new file $file, consistently even while other processes write to it (`VACUUM INTO`):
 * the copy is also compacted. $file must not exist.
 */
function db_backup(string $file, ?PDO $pdo = null): void
{
    if (file_exists($file)) {
        throw new RuntimeException("The backup file already exists: $file");
    }
    db_run('VACUUM INTO ?', [$file], $pdo);
}
