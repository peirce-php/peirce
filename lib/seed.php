<?php

declare(strict_types=1);

/*
 * Seeds (D37): PHP files that put data in the database, each run once, in the order of the migrations (D20).
 * A seed file returns static function (PDO $pdo): void; files named NNNN_description.dev.php run only in development.
 * A seed's id is "<source>/<file>"; the ones already run are recorded in schema_seeds.
 */

/**
 * Seed sources in order: the application's seeds/ first, then the modules in the order given (PEIRCE_MODULES).
 *
 * @param list<string> $modules
 * @return array<string, string> source name => directory
 */
function seed_sources(string $root, array $modules): array
{
    $sources = ['core' => $root . '/seeds'];
    foreach ($modules as $module) {
        $sources[$module] = $root . '/modules/' . $module . '/seeds';
    }
    return $sources;
}

/**
 * Every seed found in the sources, in the order they must run. Development seeds (*.dev.php) are left out
 * unless $development. A missing directory simply has no seeds.
 *
 * @param array<string, string> $sources
 * @return list<array{id: string, path: string}>
 */
function seed_files(array $sources, bool $development): array
{
    $seeds = [];
    foreach ($sources as $source => $dir) {
        $files = is_dir($dir) ? glob($dir . '/*.php') : [];
        sort($files);
        foreach ($files as $path) {
            if (preg_match('/^\d{4}_[a-z0-9_]+(\.dev)?\.php$/', basename($path)) !== 1) {
                throw new UnexpectedValueException("Seed file name must be NNNN_description.php or NNNN_description.dev.php: $path");
            }
            if (str_ends_with($path, '.dev.php') && !$development) {
                continue;
            }
            $seeds[] = ['id' => $source . '/' . basename($path), 'path' => $path];
        }
    }
    return $seeds;
}

/**
 * Ids of the seeds already run.
 *
 * @return list<string>
 */
function seed_applied(PDO $pdo): array
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS schema_seeds (
        id TEXT PRIMARY KEY,
        applied_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) STRICT');
    return array_column(db_all('SELECT id FROM schema_seeds ORDER BY id', [], $pdo), 'id');
}

/**
 * The function a seed file returns. The file runs in a scope of its own, so it sees no variable of the caller.
 */
function seed_load(string $path): Closure
{
    $seed = (static fn(string $__path): mixed => require $__path)($path);
    if (!$seed instanceof Closure) {
        throw new UnexpectedValueException("A seed file must return static function (PDO \$pdo): void: $path");
    }
    return $seed;
}

/**
 * Runs the seeds not run yet, each in its own transaction with its schema_seeds row, and returns their ids.
 * A seed that throws is rolled back and not recorded: the next run tries it again.
 *
 * @param list<array{id: string, path: string}> $seeds
 * @return list<string>
 */
function seed_run(PDO $pdo, array $seeds): array
{
    $applied = array_flip(seed_applied($pdo));
    $done = [];
    foreach ($seeds as $seed) {
        if (isset($applied[$seed['id']])) {
            continue;
        }
        $fn = seed_load($seed['path']);
        db_transaction(static function (PDO $tx) use ($fn, $seed): void {
            $fn($tx);
            db_run('INSERT INTO schema_seeds (id) VALUES (?)', [$seed['id']], $tx);
        }, $pdo);
        $done[] = $seed['id'];
    }
    return $done;
}
