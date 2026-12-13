# Production

A Peirce application runs on a Debian 13 server of its own (D42), with FrankenPHP serving HTTPS directly: no
container, no other web server. The server is prepared once with `peirce harden`; `peirce deploy` (to come) sends a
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
2. installs the updates, and `unattended-upgrades` for the security updates from then on; sets the time zone to UTC;
3. creates the accounts, each with your key: `admin`, for you, with sudo; `deploy`, used by deploys from your machine
   and from CI, which can do only what a deploy needs (see below); the application's system user, named like the
   project (`PEIRCE_APP`), without a shell or a key;
4. creates the directories (see [Server layout](#server-layout));
5. installs FrankenPHP: the static binary of the GitHub release pinned in `lib/server.php`, checked against its
   SHA-256, for `x86_64` or `aarch64`; it is downloaded only when the installed one is not that binary;
6. installs the systemd service, enabled but not started: the first deploy starts it. When a release is already live,
   it restarts it, for a new FrankenPHP or service;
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
