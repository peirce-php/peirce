# Project CLI

`peirce` is the single tool for operations on the project, from the terminal and from CI/CD.
It is written in PHP and runs with the CLI built into FrankenPHP:

```sh
./peirce <command> [arguments]
frankenphp php-cli peirce <command> [arguments]   # equivalent, if the file is not executable
```

Exit codes: `0` success, `1` the operation failed (for example a failing test), `2` unknown command.

## Commands

### `peirce migrate`

Applies the pending migrations to the database in `DB_PATH` (default `database.sqlite`) and lists them:

```sh
$ ./peirce migrate
Applied core/0001_sessions.sql
$ ./peirce migrate
Nothing to migrate.
```

It stops with an error if a migration that was already applied has been changed or deleted.
See [Migrations](migrations.md).

### `peirce test [path…]`

Runs the tests. With no arguments it runs every `*_test.php` file under `tests/`.
Accepts directories (searched recursively) and files, even without the `_test.php` suffix.

```sh
./peirce test                      # all tests
./peirce test tests/lib            # one directory
./peirce test tests/lib/db_test.php
```

If every test passes it prints the summary to stdout; otherwise it prints the failure details
and the summary to stderr and exits with `1`. See [Tests](test.md).

### `peirce help`

Lists the commands. It is also what `peirce` does with no arguments.

## Adding a command

Each command is a `cli_<command>(array $args, string $root): int` function in `lib/cli.php`,
wired into the `match` of `cli_main()`. It writes to stdout/stderr and returns the exit code.
