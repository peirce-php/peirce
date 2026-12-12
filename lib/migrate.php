<?php

declare(strict_types=1);

/*
 * Migrations (D20): numbered SQL files, applied in order, forward only.
 * A migration's id is "<source>/<file>"; applied ones are recorded in schema_migrations with their checksum.
 */

/**
 * Migration sources in order: the core first, then the modules in the order given (PEIRCE_MODULES, D5).
 *
 * @param list<string> $modules
 * @return array<string, string> source name => directory
 */
function migrate_sources(string $root, array $modules): array
{
    $sources = ['core' => $root . '/migrations'];
    foreach ($modules as $module) {
        $sources[$module] = $root . '/modules/' . $module . '/migrations';
    }
    return $sources;
}

/**
 * Every migration found in the sources, in the order they must be applied.
 * A missing directory simply has no migrations.
 *
 * @param array<string, string> $sources
 * @return list<array{id: string, path: string}>
 */
function migrate_files(array $sources): array
{
    $migrations = [];
    foreach ($sources as $source => $dir) {
        $files = is_dir($dir) ? glob($dir . '/*.sql') : [];
        sort($files);
        foreach ($files as $path) {
            if (preg_match('/^\d{4}_[a-z0-9_]+\.sql$/', basename($path)) !== 1) {
                throw new UnexpectedValueException("Migration file name must be NNNN_description.sql: $path");
            }
            $migrations[] = ['id' => $source . '/' . basename($path), 'path' => $path];
        }
    }
    return $migrations;
}

/** Creates the schema_migrations table if it does not exist yet. */
function migrate_init(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
        id TEXT PRIMARY KEY,
        checksum TEXT NOT NULL,
        applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) STRICT');
}

/**
 * Applied migrations: id => checksum.
 *
 * @return array<string, string>
 */
function migrate_applied(PDO $pdo): array
{
    migrate_init($pdo);
    return array_column(db_all('SELECT id, checksum FROM schema_migrations ORDER BY id', [], $pdo), 'checksum', 'id');
}

/**
 * Migrations still to apply. Throws if an applied migration was changed or no longer exists:
 * the database and the code would disagree on the schema.
 *
 * @param list<array{id: string, path: string}> $migrations
 * @return list<array{id: string, path: string}>
 */
function migrate_pending(PDO $pdo, array $migrations): array
{
    $applied = migrate_applied($pdo);
    $found = array_column($migrations, 'path', 'id');

    foreach ($applied as $id => $checksum) {
        if (!isset($found[$id])) {
            throw new RuntimeException("Applied migration is missing: $id");
        }
        if (hash_file('sha256', $found[$id]) !== $checksum) {
            throw new RuntimeException("Applied migration was changed: $id (write a new migration instead)");
        }
    }
    return array_values(array_filter($migrations, static fn(array $m): bool => !isset($applied[$m['id']])));
}

/**
 * Applies the pending migrations, each in its own transaction, and returns their ids.
 *
 * @param list<array{id: string, path: string}> $migrations
 * @return list<string>
 */
function migrate_run(PDO $pdo, array $migrations): array
{
    $done = [];
    foreach (migrate_pending($pdo, $migrations) as $migration) {
        db_transaction(static function (PDO $tx) use ($migration): void {
            $tx->exec(file_get_contents($migration['path']));
            db_run(
                'INSERT INTO schema_migrations (id, checksum) VALUES (?, ?)',
                [$migration['id'], hash_file('sha256', $migration['path'])],
                $tx,
            );
        }, $pdo);
        $done[] = $migration['id'];
    }
    return $done;
}
