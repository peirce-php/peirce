# Seeds

Seeds put data in the database: data every installation needs, such as the first administrator, and demo content
for development (D37). Run them with `peirce seed`, after `peirce migrate`.

## Writing a seed

A seed is a PHP file named `NNNN_description.php` that returns a function of the database connection:

```php
<?php

declare(strict_types=1);

// seeds/0001_categories.php
return static function (PDO $pdo): void {
    foreach (['News', 'Guides'] as $name) {
        db_run('INSERT INTO categories (name) VALUES (?)', [$name], $pdo);
    }
};
```

- Use the `$pdo` you are given: the seed runs in a transaction on it, together with the row that records it.
  If the seed throws, everything it wrote is rolled back and it is not recorded, so the next `peirce seed` tries again.
- Each seed runs **once**. To add data later, write a new seed; changing a seed that already ran does nothing.
- Seeds are written for the latest schema: `peirce seed` refuses to run while a migration is pending.
- A file named `NNNN_description.dev.php` is a **development seed**: it runs only with `APP_ENV=development`
  (demo content, fake users). In production it is never run nor recorded.
- Configuration comes from environment variables (`config_get()`), never written in the seed: a seed is code,
  committed with the project.

## Where seeds live

| Directory | Seeds of |
|-----------|----------|
| `seeds/` | the application (an application directory, D35) |
| `modules/<name>/seeds/` | a module, copied with it |

They run in the order of the migrations: the application's `seeds/` first, then the modules in the order of
`PEIRCE_MODULES`; inside a directory, by file name. A seed's id is `<source>/<file>` (`core/0001_categories.php`,
`auth/0001_admin.php`), recorded in the `schema_seeds` table.

## Seeds of the modules

| Seed | What it does |
|------|--------------|
| `auth/0001_admin.php` | the first administrator: `ADMIN_EMAIL` gets the `admin` role and an email with a link to choose the password (`auth_invite()`). Without `ADMIN_EMAIL` it throws |
| `blog/0001_demo.dev.php` | development only: three published posts, a draft and a few comments, one waiting for moderation |

## The first administrator, in production

No password is written anywhere: not in a file, a variable or a command line.

1. Configure the email (`MAIL_URL`, `MAIL_FROM`) and `APP_URL`, which password resets need anyway.
2. Deploy with `ADMIN_EMAIL` set, and run `peirce migrate`, then `peirce seed`.
3. The administrator gets an email "Choose your password" and opens the link within an hour.
   If it expires, `/auth/password-reset` sends a new one: the account exists already.

In development, write your email as `ADMIN_EMAIL` in `.env` and, with `./peirce dev` running, seed: the email arrives
in Mailpit (`http://localhost:8025`).

```sh
$ ./peirce seed
Seeded auth/0001_admin.php
Seeded blog/0001_demo.dev.php
```

## Functions (`lib/seed.php`)

Loaded only by the CLI.

| Function | What it does |
|----------|--------------|
| `seed_sources(string $root, array $modules): array` | source name => directory: `core` (`seeds/`), then each module of `$modules` |
| `seed_files(array $sources, bool $development): array` | every seed as `['id', 'path']`, in order, `*.dev.php` only if `$development`; rejects badly named files |
| `seed_applied(PDO $pdo): array` | ids of the seeds already run |
| `seed_load(string $path): Closure` | the function a seed file returns, loaded in a scope of its own; throws if it returns anything else |
| `seed_run(PDO $pdo, array $seeds): array` | runs the seeds not run yet, each in its own transaction, and returns their ids |
