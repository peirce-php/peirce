# Migrations

The database schema evolves through numbered SQL files, applied in order and only forward (D20).

## Writing a migration

Add a new file to `migrations/` (core) or `modules/<name>/migrations/` (a module), named
`NNNN_description.sql`, with the next number:

```sql
-- migrations/0002_create_posts.sql
CREATE TABLE posts (
    id INTEGER PRIMARY KEY,
    title TEXT NOT NULL,
    draft INTEGER NOT NULL DEFAULT 0
) STRICT;

CREATE INDEX posts_draft ON posts (draft);
```

Then run `./peirce migrate`. A file can contain several statements; it runs in a single transaction,
so a migration is either applied entirely or not at all.

Rules:

- **Never edit a migration that was already applied** (anywhere: a colleague's machine, production).
  `peirce migrate` compares checksums and stops if one changed. Write a new migration instead.
- **No down migrations.** To undo a change, write a new migration that reverses it.
- Prefer `STRICT` tables: SQLite then enforces the declared column types.

## Order and tracking

Sources are applied in a fixed order: the core first, then the modules in the order of
`PEIRCE_MODULES` in `bootstrap.php` (auth, dashboard, blog). Inside a source, files are applied by name.
Each migration has an id `<source>/<file>`, e.g. `core/0001_sessions.sql`, recorded in the
`schema_migrations` table together with its SHA-256 checksum and the time it was applied.

## Functions (`lib/migrate.php`)

Loaded only by the CLI. Used by `peirce migrate` and by the test server, which migrates its temporary database.

| Function | What it does |
|----------|--------------|
| `migrate_sources(string $root, array $modules): array` | source name => directory: `core`, then each module of `$modules` (`PEIRCE_MODULES`) |
| `migrate_files(array $sources): array` | every migration as `['id', 'path']`, in order; rejects badly named files |
| `migrate_applied(PDO $pdo): array` | applied migrations, id => checksum |
| `migrate_pending(PDO $pdo, array $migrations): array` | migrations still to apply; throws if an applied one was changed or deleted |
| `migrate_run(PDO $pdo, array $migrations): array` | applies the pending ones, each in its own transaction, and returns their ids |
