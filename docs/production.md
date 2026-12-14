# Production

A Peirce application runs on a Debian 13 server of its own (D42), with FrankenPHP serving HTTPS directly: no
container, no other web server. The server is prepared once with `peirce harden`; `peirce deploy` sends a
release to it.

## Preparing the server: `peirce harden`

You need a fresh Debian 13 server you can reach as `root` with your SSH key (the providers ask for the key when you
create the server), and a domain pointing to it.

```sh
./peirce harden root@203.0.113.5     # the first time
./peirce harden 203.0.113.5          # every later time: as admin, with sudo
./peirce harden 203.0.113.5 --print  # write the script instead of running it, to read it
```

The command builds a shell script (`server_harden_script()` in `lib/server.php`) and runs it as root over SSH. Your
public key is the first of `~/.ssh/id_ed25519.pub`, `id_ecdsa.pub` and `id_rsa.pub`, or the one given with
`--key file`; only its type and key are sent, not its comment. The script can run again: every step leaves things as
they should be, whatever it finds. In order, it:

1. checks that the system is Debian 13;
2. installs the updates, and `unattended-upgrades` for the security updates from then on; sets the time zone to UTC
   and keeps the clock synchronized (`systemd-timesyncd`, unless the image comes with chrony), for the logs;
3. creates the accounts, each with your key: `admin`, for you, with sudo; `deploy`, used by deploys from your machine
   and from CI, which can do only what a deploy needs (see below); the application's system user, named like the
   project (`PEIRCE_APP`), without a shell or a key;
4. creates the directories (see [Server layout](#server-layout));
5. installs FrankenPHP: the static binary of the release pinned in `lib/server.php` (`SERVER_FRANKENPHP_VERSION`), for
   `x86_64` or `aarch64`. FrankenPHP rebuilds the binaries of a release in place, with updated libraries, so their
   SHA-256 changes: before connecting, `peirce harden` reads from GitHub the one published now, and goes on only if
   FrankenPHP's release workflow attested that build. The server checks the download against it, and downloads only
   when the installed binary is not that one: running `peirce harden` again installs the latest rebuild;
6. installs the systemd service, enabled but not started: the first deploy starts it. When a release is already live,
   it restarts it, for a new FrankenPHP or service. It also installs the timer of the nightly backup (see
   [Backups](#backups));
7. turns on the firewall (nftables): incoming connections only on 22 (SSH), 80, 443 and 443/udp (HTTP/3);
8. last, closes SSH: keys only, no `root`, only `admin` and `deploy`. Your session stays open; the next one is as
   `admin`.

The SSH port is not moved and there is no fail2ban: with passwords off there is nothing to guess (D43).
If the updates need a reboot, the script says so at the end.

What `deploy` can run as root, and nothing else (`/etc/sudoers.d/peirce`):

| Command | Why |
|---------|-----|
| `sudo tee /etc/<app>/env` | write the production environment |
| `sudo systemctl restart <app>.service` | start the new release |
| `sudo -u <app> /usr/local/bin/frankenphp …` | migrations, seeds and backups as the application's user |

So a deploy key stolen from CI gives the application, not the server.

## Server layout

| Path | Owner | Content |
|------|-------|---------|
| `/srv/<app>/releases/<time>/` | `deploy` | one directory per deploy |
| `/srv/<app>/current` | `deploy` | link to the live release, the service's working directory |
| `/srv/<app>/shared/` | `<app>` | the database (`<app>.sqlite`, the service's `DB_PATH`) and `backups/` |
| `/etc/<app>/env` | `root`, readable by `<app>` | the production environment (`APP_URL`, `APP_DOMAIN`, `MAIL_URL`…) |
| `/var/lib/<app>/` | `<app>` | Caddy's state: the HTTPS certificates |
| `/etc/systemd/system/<app>.service` | `root` | the service |

The service runs `frankenphp run --config Caddyfile` in the current release as the application's user, with the
production `Caddyfile` (see [Structure](structure.md)) and the environment of `/etc/<app>/env`. It is sandboxed: it
can write only to `shared/` and its state directory, sees no home directories, and binds ports 80 and 443 through
`CAP_NET_BIND_SERVICE` instead of running as root. Its logs go to the journal:
`journalctl -u <app>` on the server.

## The production environment: `.env.production`

The production configuration lives in `.env.production` at the project's root, on your machine: `.gitignore` keeps it
out of git (`.env.*`). It has the same format as `.env` (see [Configuration](structure.md#configuration)), and needs at
least:

```sh
APP_DOMAIN=example.com
APP_URL=https://example.com
MAIL_URL=smtps://user:password@smtp.example.com:465
MAIL_FROM=noreply@example.com
ADMIN_EMAIL=me@example.com
```

`APP_URL` must be `https://` followed by `APP_DOMAIN`. Do not set `DB_PATH`: the server sets it to the database in
`shared/`. A value cannot contain a single quote: on the server each value is written in single quotes, which systemd
and the CLI both read literally, `$`, `#` and backslashes included.

## The production environment in CI: `peirce secrets`

To deploy from CI, GitHub needs the same `.env.production`. GitHub secrets cannot be read back, so the two copies are
compared by fingerprint: the SHA-256 of the variables (sorted, so comments, order and blank lines do not count),
which tells whether the values are the same without revealing them.

```sh
./peirce secrets push     # .env.production → secret ENV_PRODUCTION, fingerprint → variable ENV_PRODUCTION_SHA256
./peirce secrets check    # is .env.production the one GitHub has?
```

Run `push` every time you change `.env.production`. It also enables the pre-push hook of the project
(`.githooks/pre-push`), which runs `check` before every `git push` and stops it while the two differ: otherwise a push
would make CI deploy the old environment. A push is not stopped when the comparison cannot be made, for example from a
machine without `.env.production` or without network; the hook says so. `git push --no-verify` skips it once.

`peirce deploy` makes the same check, and stops when they differ. In CI it reads the fingerprint from the
`ENV_PRODUCTION_SHA256` environment variable (the workflow passes the repository variable), elsewhere it asks `gh`.
Without the variable on GitHub (no deploys from CI), it deploys and says so.

## Deploying: `peirce deploy`

```sh
./peirce deploy                 # to APP_DOMAIN
./peirce deploy 203.0.113.5     # to another address, e.g. before the domain points to the server
```

What is deployed is what is committed: with uncommitted changes, or files git does not know, the deploy stops. It
also stops when `.env.production` differs from the one on GitHub (see above).

On your machine it builds the release: the files of `HEAD` (`git archive`) except `tests/`, `docs/` and `dev/`
(`CLI_RELEASE_EXCLUDED`: the server needs none of them), the minified CSS built with Tailwind (the
server has no Tailwind), and a `REVISION` file with the commit. It sends it over SSH as the `deploy` account into
`releases/<UTC time>-<commit>/`, then on the server:

1. writes `/etc/<app>/env` from `.env.production`, plus `DB_PATH`, and links the release's `.env` to it, so the CLI
   reads the same environment as the service;
2. backs up the database (`peirce backup`);
3. runs `peirce migrate` and `peirce seed` as the application's user;
4. puts the release live (the `current` link) and restarts the service: about a second without answers;
5. checks from the server that `https://<APP_DOMAIN>/` answers, for up to a minute (the first deploy waits for the
   certificate). If it does not, the previous release goes back live and the deploy fails: the new one stays in
   `releases/`, to look at;
6. removes the oldest releases beyond 5.

If a step before 4 fails, the live release is untouched and the new one is removed. A migration that ran stays: the
backup of step 2 is the way back (see below).

## Going back: `peirce rollback`

```sh
./peirce rollback
```

Puts the release before the live one back live and checks that it answers. It changes the code, never the database:
migrations only go forward (D20). So write migrations the previous code can live with: new tables, new columns with
a default, new indexes. To remove or rename a column, take two deploys: first the code that stops using it, then the
migration.

If a migration itself went wrong, restore the backup taken just before it, on the server as `admin`:

```sh
sudo systemctl stop myblog
sudo -u myblog cp /srv/myblog/shared/backups/myblog-<time>.sqlite /srv/myblog/shared/myblog.sqlite
sudo rm -f /srv/myblog/shared/myblog.sqlite-wal /srv/myblog/shared/myblog.sqlite-shm
sudo systemctl start myblog
```

## Backups

`peirce backup` copies the database with SQLite's `VACUUM INTO`, consistent even while the site writes, into
`shared/backups/`, keeping the last 14 copies. On the server it runs every night around 03:00 UTC (the
`<app>-backup.timer` installed by `peirce harden`, and at boot if the server was off at that time), and before every
migration. The copies stay on the server: copies elsewhere (Litestream, the provider's snapshots) come later.

## Deploying from CI

Every project has `.github/workflows/ci.yml` (an application file, yours to change). On every push and pull request
it builds the CSS and runs `peirce test`, with the FrankenPHP the server runs (verified by its build attestation) and a
pinned Tailwind (verified by its SHA-256). On a push to `main`, once the tests pass and the repository has a production environment, it
runs `peirce deploy` too; one deploy at a time.

CI deploys as `deploy` with a key of its own, never yours: if the key leaks, it gives the application, not the
server, and you remove it from `/home/deploy/.ssh/authorized_keys` without touching your access. Once:

```sh
ssh-keygen -t ed25519 -N '' -C ci-deploy -f ci-deploy           # a key for CI only, without passphrase
./peirce harden example.com --ci-key ci-deploy.pub              # the server accepts it, for deploy only
gh secret set DEPLOY_SSH_KEY < ci-deploy                        # CI gets the private key
ssh-keyscan example.com | gh secret set DEPLOY_KNOWN_HOSTS      # and the server's identity, so it connects to no other
rm ci-deploy ci-deploy.pub
./peirce secrets push                                           # the production environment: this turns the deploy on
```

Until `peirce secrets push` the deploy job is skipped, as it is in Peirce's own repository.

## Logs

```sh
./peirce logs             # the last 200 lines
./peirce logs --follow    # and the new ones, until Ctrl+C
```

The application logs to standard output and error (12-factor), which systemd keeps in the journal; `deploy` may read
it.
