# Project CLI

`peirce` is the single tool for operations on the project, from the terminal and from CI/CD.
It is written in PHP and runs with the CLI built into FrankenPHP:

```sh
./peirce <command> [arguments]
frankenphp php-cli peirce <command> [arguments]   # equivalent, if the file is not executable
```

Every command except `test` and `new` first reads `.env` from the project's root, without overriding the variables
already set in the environment (see [Configuration](structure.md#configuration)). `test` ignores it, so tests give the
same result on every machine and in CI.

Exit codes: `0` success, `1` the operation failed (for example a failing test), `2` unknown command or wrong arguments.

## Commands

### `peirce new <name> [--with module,…] [--version X.Y.Z | --local]`

Creates a project in `./<name>`: the framework files, listed with their SHA-256 in `peirce.lock`, and the application
files, which the project owns (see [Structure](structure.md#framework-files-and-application-files)). `--with` adds
modules and everything they require (each module's `module.php`, see [Modules](modules.md)); `PEIRCE_MODULES` in
`app.php` is written in dependency order. If Tailwind is in the `PATH`, the CSS is built too.

The files come from a release of Peirce on GitHub (D46): the latest one, or the one given with `--version`. Its
archive (the tag `v<version>`, over HTTPS) is downloaded into a temporary directory, must contain that `VERSION`, and
its own `peirce new` writes the project: a project is always made by the code of the version it records. `--local`
copies from the directory of the `peirce` that runs instead, whatever its state: for working on the framework itself.

```sh
$ peirce new myblog --with blog
Downloading Peirce 0.1.0 from GitHub…
Created myblog (Peirce 0.1.0), modules: auth, dashboard, blog

  cd myblog
  ./peirce dev        # https://localhost:8443, emails on http://localhost:8025
  …
```

The name is lowercase letters, digits and dashes: it becomes `PEIRCE_APP`, so the database is `myblog.sqlite`.
`new` refuses to run from a project's `./peirce`, inside a project, inside the framework's directory, or when
`./<name>` exists. It does not run `git init`: the commands are printed.

Releasing a version, for the framework's maintainers: work happens on `develop`, whose `VERSION` ends in `-dev`;
`main` holds only releases, so a clone of `main` is always the latest one. To release: on `develop` set `VERSION` to
the number (`0.2.0`, without `-dev`) and commit; merge `develop` into `main`; tag that commit `v0.2.0`, push `main` and
the tag, and publish the GitHub release of the tag (`gh release create v0.2.0`); back on `develop`, set `VERSION` to
the next number with `-dev`. A tag whose `VERSION` differs is refused by `peirce new`.

### Installing the global `peirce`

```sh
curl -fsSL https://raw.githubusercontent.com/peirce-php/peirce/main/install.sh | sh
```

`install.sh` (D47) works on Linux and macOS, and on Windows inside WSL; it is POSIX sh, so the user's own shell does
not matter. It clones Peirce's `main` (the latest release) into `~/.peirce`, or updates the clone already there with
`git pull --ff-only`; links `~/.peirce/peirce` into `~/.local/bin`; and, when that directory is not in the `PATH`,
appends one line to the startup file of the user's shell, once:

| `$SHELL` | File | Line |
|----------|------|------|
| zsh | `${ZDOTDIR:-~}/.zshrc` | `export PATH="$HOME/.local/bin:$PATH"` |
| bash | `~/.bashrc` | `export PATH="$HOME/.local/bin:$PATH"` |
| fish | `~/.config/fish/config.fish` | `fish_add_path "$HOME/.local/bin"` |
| any other | `~/.profile` | `export PATH="$HOME/.local/bin:$PATH"` |

`PEIRCE_HOME` and `PEIRCE_BIN` change the two directories. A `PEIRCE_HOME` that exists without being a clone stops
it. It warns when FrankenPHP is not in the `PATH`: `peirce` runs on it.

### The global `peirce` inside a project

The framework is installed by cloning it and linking its `peirce` into the `PATH` (D34), which `install.sh` does. Run inside a project (the
directory with `peirce.lock`, or any directory below it), the global `peirce` passes every command but `new` to the
project's own `./peirce`, so `peirce dev` and `./peirce dev` are the same there. It does the same inside another clone
of the framework (a directory with its own `peirce` and `bootstrap.php`), so `peirce test` in a clone tests that clone.
Outside both, only `new` and `help` work: the other commands answer `Not inside a Peirce project` and exit with `2`.

### `peirce dev`

The development environment, in one terminal:

1. applies the pending migrations (as `peirce migrate`);
2. starts FrankenPHP with `Caddyfile.dev` on `https://localhost:8443` (hot reload included, D14);
3. starts Tailwind in watch mode, which rebuilds `public/css/style.css` from `input.css`, minified as in production
   (Lighthouse is measured in development, D13);
4. starts Mailpit on `127.0.0.1` (SMTP `1025`, emails on `http://localhost:8025`), if it is installed.

```sh
$ ./peirce dev
https://localhost:8443 · emails on http://localhost:8025 · Ctrl+C to stop
[mail] … [smtpd] starting on 127.0.0.1:1025 (no encryption)
[php ] {"level":"info",…,"msg":"FrankenPHP started 🐘",…}
[css ] ≈ tailwindcss v4.3.5
```

Every line of output is prefixed with the name of its process. The configuration comes from `.env` (D39): if there is
none, `peirce dev` writes one with the development values (`APP_ENV=development`, `APP_URL=https://localhost:8443`,
`MAIL_URL=smtp://localhost:1025` for Mailpit, `MAIL_FROM`). Without Mailpit, that `MAIL_URL` becomes `log://`.
Without the Tailwind CLI it exits with `1`; without Mailpit it warns and goes on. The requirements are in the README.

Ctrl+C stops everything: the terminal sends it to every process. If one of them stops on its own (for example
FrankenPHP with an invalid Caddyfile), the others are stopped and the command exits with `1`.
Stopping only the `peirce dev` process (`kill <pid>`) would leave FrankenPHP and Mailpit running (see D27).

### `peirce migrate`

Applies the pending migrations to the database (`db_path()`: `DB_PATH`, default `<PEIRCE_APP>.sqlite`) and lists them:

```sh
$ ./peirce migrate
Applied core/0001_sessions.sql
$ ./peirce migrate
Nothing to migrate.
```

It stops with an error if a migration that was already applied has been changed or deleted.
See [Migrations](migrations.md).

### `peirce seed`

Runs the seeds not run yet and lists them; development seeds (`*.dev.php`) only with `APP_ENV=development`.
It refuses to run while a migration is pending (exit code `1`). Run it after `peirce migrate`, at every deploy too:
seeds that already ran are skipped.

```sh
$ ./peirce seed      # ADMIN_EMAIL=me@example.com written in .env
Seeded auth/0001_admin.php
Seeded blog/0001_demo.dev.php
$ ./peirce seed
Nothing to seed.
```

`peirce dev` does not run the seeds. See [Seeds](seeds.md).

### `peirce harden [user@]host [--key file] [--ci-key file] [--print]`

Prepares a Debian 13 server for the application, over SSH as root: updates, accounts, FrankenPHP, the systemd service,
firewall, SSH by key only. The first time `root@host`, later `host` (the `admin` account, with sudo). `--key` gives
the public key to install (default: the first of `~/.ssh/id_ed25519.pub`, `id_ecdsa.pub`, `id_rsa.pub`); `--ci-key`
adds the key of deploys from CI, to the `deploy` account only; `--print` writes the script instead of running it. It can run again. Exit code: the script's, `2` for wrong arguments or no key.
See [Production](production.md).

### `peirce deploy [host]`

Deploys the committed `HEAD` with the environment in `.env.production`, to `host` or else to `APP_DOMAIN`, as the
`deploy` account: a working tree with uncommitted changes stops it. It builds the CSS here, sends the release, then
on the server writes the environment, backs up the database, migrates, seeds, puts the release live and checks that
the site answers, going back to the previous release by itself if it does not. Exit code `1` if anything fails, `2`
for wrong arguments or an invalid `.env.production`. See [Production](production.md#deploying-peirce-deploy).

### `peirce rollback [host]`

Puts the release before the live one back live, and checks that the site answers. Code only: the database stays as
the last deploy left it. Run it again to go back further.

### `peirce logs [host] [--follow]`

The last 200 lines of the application's journal on the server; with `--follow`, the new ones as they come (Ctrl+C to
stop).

### `peirce secrets push|check`

`push` uploads `.env.production` to the GitHub repository as the secret `ENV_PRODUCTION`, for deploys from CI, and
its fingerprint as the variable `ENV_PRODUCTION_SHA256`; then it enables the pre-push hook (`git config
core.hooksPath .githooks`). It needs the GitHub CLI (`gh`), logged in. `check` compares `.env.production` with that
fingerprint: exit code `1` when they differ, `0` otherwise, with a message when it could not compare (no
`.env.production`, no fingerprint on GitHub, `gh` failing). See
[Production](production.md#the-production-environment-in-ci-peirce-secrets).

### `peirce backup`

Copies the database (`DB_PATH`) into `backups/` beside it, as `<project>-<UTC time>.sqlite`, and removes the oldest
copies beyond 14. On the server a systemd timer runs it every night, and every deploy runs it before migrating. It
works locally too.

### `peirce test [path…]`

Runs the tests. With no arguments it runs every `*_test.php` file under `tests/`.
Accepts directories (searched recursively) and files, even without the `_test.php` suffix.

```sh
./peirce test                      # all tests
./peirce test tests/lib            # one directory
./peirce test tests/lib/db_test.php
```

Each file runs in its own process, as many at a time as the machine has CPUs, and a line on stdout tells as each one
ends: `ok` or `FAIL`, how many tests, how long. A file's logs stay with its process: they are shown only, in the
report, for the files that fail. If every test passes it prints the summary to stdout; otherwise it prints the failure
details and the summary to stderr and exits with `1`. See [Tests](test.md).

```
ok    tests/lib/qr_test.php  6 tests, 0.1 s
FAIL  tests/lib/db_test.php  16 tests, 1 not passed, 0.3 s
…
418 tests: 417 passed, 1 failed, 0 errors in 43.8 s
```

### `peirce help`

Lists the commands. It is also what `peirce` does with no arguments.

## Adding a command

Each command is a `cli_<command>(array $args, string $root): int` function in `lib/cli.php`,
wired into the `match` of `cli_main()`. It writes to stdout/stderr and returns the exit code.
