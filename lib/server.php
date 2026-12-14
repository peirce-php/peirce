<?php

declare(strict_types=1);

/*
 * The production server (D42, D43): what `peirce harden` writes on a Debian 13 server, as pure functions that return
 * text. Loaded only by the CLI, never by the bootstrap. The paths are the same for every project, named after
 * PEIRCE_APP: the code in /srv/<app>, the environment in /etc/<app>/env, the service <app>.service.
 */

/**
 * The FrankenPHP static binary installed on the server, and the architectures it is installed on. FrankenPHP rebuilds
 * the binaries of a release in place (new libraries, same version), so the SHA-256 is not pinned here: `peirce harden`
 * reads the one GitHub publishes for each, and accepts it only if FrankenPHP's own workflow attested the build.
 */
const SERVER_FRANKENPHP_VERSION = '1.14.1';
const SERVER_ARCHITECTURES = ['x86_64', 'aarch64'];

/** The developer's account (sudo) and the one deploys use, local or from CI (limited, see server_sudoers()). */
const SERVER_ADMIN = 'admin';
const SERVER_DEPLOY = 'deploy';

/** How many releases a deploy keeps, the live one included, and how many nightly backups `peirce backup` keeps. */
const SERVER_KEEP_RELEASES = 5;
const SERVER_KEEP_BACKUPS = 14;

/** The public keys accepted by server_public_key(). */
const SERVER_KEY_TYPES = [
    'ssh-ed25519', 'sk-ssh-ed25519@openssh.com', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521',
    'sk-ecdsa-sha2-nistp256@openssh.com', 'ssh-rsa',
];

/**
 * The server paths of the application $app.
 *
 * @return array{root: string, releases: string, current: string, shared: string, backups: string, database: string, etc: string, env: string, state: string, unit: string, service: string, backup_unit: string, backup_timer: string}
 */
function server_paths(string $app): array
{
    return [
        'root' => "/srv/$app",
        'releases' => "/srv/$app/releases",
        'current' => "/srv/$app/current",
        'shared' => "/srv/$app/shared",
        'backups' => "/srv/$app/shared/backups",
        'database' => "/srv/$app/shared/$app.sqlite",
        'etc' => "/etc/$app",
        'env' => "/etc/$app/env",
        'state' => "/var/lib/$app",
        'unit' => "/etc/systemd/system/$app.service",
        'service' => "$app.service",
        'backup_unit' => "/etc/systemd/system/$app-backup.service",
        'backup_timer' => "/etc/systemd/system/$app-backup.timer",
    ];
}

/** Why $app cannot name the application's system user, or null if it can. */
function server_app_problem(string $app): ?string
{
    return match (true) {
        in_array($app, ['root', SERVER_ADMIN, SERVER_DEPLOY], true) => "The project name \"$app\" is also the name of a server account: choose another one.",
        strlen($app) > 32 => "The project name \"$app\" is longer than 32 characters, the limit of a user name on Linux.",
        default => null,
    };
}

/**
 * The account and host of "[user@]host"; the user is SERVER_ADMIN when omitted. Null when it is not a plain host name,
 * IPv4 or IPv6 address (nothing that ssh could read as an option).
 *
 * @return array{user: string, host: string}|null
 */
function server_target(string $target): ?array
{
    $at = strrpos($target, '@');
    $user = $at === false ? SERVER_ADMIN : substr($target, 0, $at);
    $host = $at === false ? $target : substr($target, $at + 1);
    $userOk = preg_match('/^[a-z_][a-z0-9_-]{0,31}$/D', $user) === 1;
    $hostOk = preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9.:-]*[A-Za-z0-9])?$/D', $host) === 1;
    return $userOk && $hostOk ? ['user' => $user, 'host' => $host] : null;
}

/**
 * The ssh command that runs a script read from standard input on $host as root: directly for root, with sudo for the
 * others. `--` ends ssh's options, so a host can never be read as one.
 *
 * @return list<string>
 */
function server_ssh_command(string $user, string $host): array
{
    return ['ssh', '-l', $user, '--', $host, $user === 'root' ? 'bash -s' : 'sudo bash -s'];
}

/**
 * The type and key of an OpenSSH public key ("ssh-ed25519 AAAA… comment"), without the comment; null when $text is
 * not one public key on one line (a private key, several keys, options before the type).
 */
function server_public_key(string $text): ?string
{
    $text = trim($text);
    $types = implode('|', array_map(preg_quote(...), SERVER_KEY_TYPES));
    if (preg_match("/^($types) ([A-Za-z0-9+\/]+={0,2})(?: [^\\r\\n]*)?$/D", $text, $match) !== 1) {
        return null;
    }
    return $match[1] . ' ' . $match[2];
}

/**
 * The systemd service of $app: FrankenPHP run by the application's user on the current release, with the production
 * environment, the database in shared/, and sandboxing (D43): the only writable paths are shared/ and Caddy's state
 * (certificates) in /var/lib/<app>; binding 80 and 443 needs CAP_NET_BIND_SERVICE, not root.
 */
function server_unit(string $app): string
{
    $paths = server_paths($app);
    return <<<UNIT
        # Written by peirce harden (D43): the next run overwrites it.
        [Unit]
        Description=$app (FrankenPHP)
        After=network-online.target
        Wants=network-online.target

        [Service]
        Type=notify
        User=$app
        Group=$app
        WorkingDirectory={$paths['current']}
        ExecStart=/usr/local/bin/frankenphp run --config Caddyfile
        Environment=DB_PATH={$paths['database']} XDG_DATA_HOME={$paths['state']} XDG_CONFIG_HOME={$paths['state']}
        EnvironmentFile={$paths['env']}
        StateDirectory=$app
        StateDirectoryMode=0700
        Restart=on-failure
        TimeoutStopSec=5s
        LimitNOFILE=1048576
        AmbientCapabilities=CAP_NET_BIND_SERVICE
        CapabilityBoundingSet=CAP_NET_BIND_SERVICE
        NoNewPrivileges=true
        ProtectSystem=strict
        ReadWritePaths={$paths['shared']}
        ProtectHome=true
        PrivateTmp=true
        PrivateDevices=true
        ProtectKernelTunables=true
        ProtectKernelModules=true
        ProtectKernelLogs=true
        ProtectControlGroups=true
        ProtectClock=true
        ProtectHostname=true
        RestrictAddressFamilies=AF_UNIX AF_INET AF_INET6
        RestrictNamespaces=true
        RestrictRealtime=true
        RestrictSUIDSGID=true
        LockPersonality=true
        SystemCallArchitectures=native

        [Install]
        WantedBy=multi-user.target

        UNIT;
}

/**
 * The nightly backup (D43): `peirce backup` of the live release, as the application's user, at 03:00 UTC give or take
 * half an hour, and at boot if the server was off at that time. Skipped until the first deploy.
 */
function server_backup_units(string $app): array
{
    $paths = server_paths($app);
    $service = <<<UNIT
        # Written by peirce harden (D43): the next run overwrites it.
        [Unit]
        Description=$app backup
        ConditionPathExists={$paths['current']}

        [Service]
        Type=oneshot
        User=$app
        Group=$app
        WorkingDirectory={$paths['current']}
        ExecStart=/usr/local/bin/frankenphp php-cli peirce backup
        Environment=DB_PATH={$paths['database']}
        NoNewPrivileges=true
        ProtectSystem=strict
        ReadWritePaths={$paths['shared']}
        ProtectHome=true
        PrivateTmp=true
        PrivateDevices=true
        PrivateNetwork=true

        UNIT;
    $timer = <<<UNIT
        # Written by peirce harden (D43): the next run overwrites it.
        [Unit]
        Description=$app nightly backup

        [Timer]
        OnCalendar=*-*-* 03:00:00 UTC
        RandomizedDelaySec=30min
        Persistent=true

        [Install]
        WantedBy=timers.target

        UNIT;
    return ['service' => $service, 'timer' => $timer];
}

/** The firewall: incoming traffic dropped except SSH, HTTP, HTTPS and HTTP/3, ICMP and the replies to our own. */
function server_nftables(): string
{
    return <<<'NFT'
        #!/usr/sbin/nft -f
        # Written by peirce harden (D43): the next run overwrites it.
        flush ruleset

        table inet filter {
            chain input {
                type filter hook input priority filter; policy drop;
                ct state established,related accept
                ct state invalid drop
                iif lo accept
                meta l4proto { icmp, ipv6-icmp } accept
                tcp dport { 22, 80, 443 } accept
                udp dport 443 accept
            }
            chain forward {
                type filter hook forward priority filter; policy drop;
            }
            chain output {
                type filter hook output priority filter; policy accept;
            }
        }

        NFT;
}

/**
 * The SSH rules: keys only, no root, only the two accounts. "00-" because sshd keeps the first value it reads and the
 * drop-ins are read in order, before a provider's (cloud images often enable passwords in 50-cloud-init.conf).
 */
function server_sshd(): string
{
    $admin = SERVER_ADMIN;
    $deploy = SERVER_DEPLOY;
    return <<<SSHD
        # Written by peirce harden (D43): the next run overwrites it.
        PermitRootLogin no
        PasswordAuthentication no
        KbdInteractiveAuthentication no
        AuthenticationMethods publickey
        AllowUsers $admin $deploy

        SSHD;
}

/**
 * Who may do what as root: the developer everything; the deploy account only what a deploy needs, so a CI key is not
 * root: write the production environment, restart the service, and run FrankenPHP (migrations, seeds, backups) as the
 * application's user.
 */
function server_sudoers(string $app): string
{
    $admin = SERVER_ADMIN;
    $deploy = SERVER_DEPLOY;
    $paths = server_paths($app);
    return <<<SUDOERS
        # Written by peirce harden (D43): the next run overwrites it.
        $admin ALL=(ALL:ALL) NOPASSWD: ALL
        $deploy ALL=(root) NOPASSWD: /usr/bin/systemctl restart {$paths['service']}, /usr/bin/tee {$paths['env']}
        $deploy ALL=($app) NOPASSWD: /usr/local/bin/frankenphp

        SUDOERS;
}

/**
 * The script `peirce harden` runs as root on the server (D43). It can run again: each step leaves things as they
 * should be, whatever it finds. SSH is closed to root and passwords last, after the developer's key is in place.
 * $app must have passed server_app_problem(), $key and $ciKey server_public_key(). $frankenphp is the SHA-256 of
 * the FrankenPHP binary for each of SERVER_ARCHITECTURES. $ciKey, if given, is the key of deploys from CI: it opens
 * only the deploy account.
 *
 * @param array<string, string> $frankenphp
 */
function server_harden_script(string $app, string $key, array $frankenphp, ?string $ciKey = null): string
{
    $digestsOk = array_keys($frankenphp) === SERVER_ARCHITECTURES
        && array_all($frankenphp, static fn (mixed $sha): bool => is_string($sha) && preg_match('/^[0-9a-f]{64}$/D', $sha) === 1);
    if (server_app_problem($app) !== null || preg_match('/^[a-z][a-z0-9-]*$/D', $app) !== 1 || server_public_key($key) !== $key
        || ($ciKey !== null && server_public_key($ciKey) !== $ciKey) || !$digestsOk) {
        throw new InvalidArgumentException('Invalid application name, public key or FrankenPHP checksum.');
    }
    $paths = server_paths($app);
    $file = static fn (string $path, string $mode, string $owner, string $content, string $check = ''): string =>
        "put $path $mode $owner" . ($check === '' ? '' : " '$check'") . " <<'PEIRCE_EOF'\n" . $content . "PEIRCE_EOF\n";
    $values = [
        '{{APP}}' => $app,
        '{{KEY}}' => $key,
        '{{CI_KEY}}' => $ciKey === null ? '' : "deploy_home=\$(getent passwd " . SERVER_DEPLOY . " | cut -d: -f6)\n"
            . "grep -qxF '$ciKey' \"\$deploy_home/.ssh/authorized_keys\" || printf '%s\\n' '$ciKey' >> \"\$deploy_home/.ssh/authorized_keys\"\n",
        '{{ADMIN}}' => SERVER_ADMIN,
        '{{DEPLOY}}' => SERVER_DEPLOY,
        '{{VERSION}}' => SERVER_FRANKENPHP_VERSION,
        '{{SHA_X86_64}}' => $frankenphp['x86_64'],
        '{{SHA_AARCH64}}' => $frankenphp['aarch64'],
        '{{ROOT}}' => $paths['root'],
        '{{RELEASES}}' => $paths['releases'],
        '{{CURRENT}}' => $paths['current'],
        '{{SHARED}}' => $paths['shared'],
        '{{BACKUPS}}' => $paths['backups'],
        '{{ETC}}' => $paths['etc'],
        '{{ENV}}' => $paths['env'],
        '{{SERVICE}}' => $paths['service'],
        '{{FILE_UPGRADES}}' => $file('/etc/apt/apt.conf.d/20auto-upgrades', '0644', 'root:root',
            "APT::Periodic::Update-Package-Lists \"1\";\nAPT::Periodic::Unattended-Upgrade \"1\";\n"),
        '{{FILE_SUDOERS}}' => $file('/etc/sudoers.d/peirce', '0440', 'root:root', server_sudoers($app), 'visudo -cqf'),
        '{{FILE_UNIT}}' => $file($paths['unit'], '0644', 'root:root', server_unit($app)),
        '{{FILE_BACKUP_UNIT}}' => $file($paths['backup_unit'], '0644', 'root:root', server_backup_units($app)['service']),
        '{{FILE_BACKUP_TIMER}}' => $file($paths['backup_timer'], '0644', 'root:root', server_backup_units($app)['timer']),
        '{{FILE_NFTABLES}}' => $file('/etc/nftables.conf', '0755', 'root:root', server_nftables(), 'nft -c -f'),
        '{{FILE_SSHD}}' => $file('/etc/ssh/sshd_config.d/00-peirce.conf', '0644', 'root:root', server_sshd()),
    ];
    return strtr(<<<'BASH'
        #!/bin/bash
        # peirce harden (D43): prepares a Debian 13 server for {{APP}}. Safe to run again.
        # Read whole as a function before it runs, with nothing on standard input: it comes through ssh's standard input,
        # which a command could otherwise read the rest of the script from.
        main() {
        set -euo pipefail
        export DEBIAN_FRONTEND=noninteractive

        step() { printf '\n==> %s\n' "$1"; }
        fail() { printf 'peirce harden: %s\n' "$1" >&2; exit 1; }

        # put PATH MODE OWNER:GROUP [CHECK] < content: writes a file whole, after CHECK (a command taking the file) accepts it.
        put() {
            local tmp
            tmp=$(mktemp)
            cat > "$tmp"
            if [ -n "${4:-}" ] && ! $4 "$tmp"; then
                rm -f "$tmp"
                fail "$1 not written: the check failed."
            fi
            install -m "$2" -o "${3%:*}" -g "${3#*:}" "$tmp" "$1"
            rm -f "$tmp"
        }

        step 'Checking the system'
        [ "$(id -u)" -eq 0 ] || fail 'the script must run as root.'
        . /etc/os-release
        [ "$ID" = debian ] && [ "${VERSION_ID:-}" = 13 ] || fail "Debian 13 is required, this is ${PRETTY_NAME:-unknown}."

        step 'Updating the system, automatic security updates'
        apt-get update -q
        apt-get full-upgrade -yq -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold
        apt-get install -yq --no-install-recommends unattended-upgrades nftables sudo curl ca-certificates
        {{FILE_UPGRADES}}
        timedatectl set-timezone UTC
        # A synchronized clock, for the timestamps of the logs (ASVS 16.2.2); chrony, if the image has it, is kept.
        if ! command -v chronyd > /dev/null; then
            apt-get install -yq --no-install-recommends systemd-timesyncd
            timedatectl set-ntp true
        fi

        step 'Accounts: {{ADMIN}} (sudo), {{DEPLOY}} (deploys only), {{APP}} (the application)'
        for user in {{ADMIN}} {{DEPLOY}}; do
            id -u "$user" > /dev/null 2>&1 || useradd --create-home --shell /bin/bash "$user"
            home=$(getent passwd "$user" | cut -d: -f6)
            install -d -m 0700 -o "$user" -g "$user" "$home/.ssh"
            touch "$home/.ssh/authorized_keys"
            chown "$user:$user" "$home/.ssh/authorized_keys"
            chmod 0600 "$home/.ssh/authorized_keys"
            grep -qxF '{{KEY}}' "$home/.ssh/authorized_keys" || printf '%s\n' '{{KEY}}' >> "$home/.ssh/authorized_keys"
        done
        {{CI_KEY}}usermod -aG systemd-journal {{DEPLOY}}
        if id -u {{APP}} > /dev/null 2>&1; then
            [ "$(getent passwd {{APP}} | cut -d: -f6)" = {{ROOT}} ] || fail 'the account {{APP}} exists and is not the application'"'"'s.'
        else
            useradd --system --user-group --home-dir {{ROOT}} --no-create-home --shell /usr/sbin/nologin {{APP}}
        fi
        {{FILE_SUDOERS}}

        step 'Directories'
        install -d -m 0750 -o {{DEPLOY}} -g {{APP}} {{ROOT}} {{RELEASES}}
        install -d -m 0700 -o {{APP}} -g {{APP}} {{SHARED}} {{BACKUPS}}
        install -d -m 0750 -o root -g {{APP}} {{ETC}}
        [ -e {{ENV}} ] || install -m 0640 -o root -g {{APP}} /dev/null {{ENV}}

        step 'FrankenPHP {{VERSION}}'
        arch=$(uname -m)
        case "$arch" in
            x86_64) sum={{SHA_X86_64}} ;;
            aarch64) sum={{SHA_AARCH64}} ;;
            *) fail "no FrankenPHP binary for $arch." ;;
        esac
        if ! echo "$sum  /usr/local/bin/frankenphp" | sha256sum --check --status 2> /dev/null; then
            tmp=$(mktemp)
            curl -fsSL --proto '=https' -o "$tmp" "https://github.com/php/frankenphp/releases/download/v{{VERSION}}/frankenphp-linux-$arch"
            echo "$sum  $tmp" | sha256sum --check --status || { rm -f "$tmp"; fail 'the downloaded FrankenPHP does not match its checksum.'; }
            install -m 0755 -o root -g root "$tmp" /usr/local/bin/frankenphp
            rm -f "$tmp"
        fi

        step 'The {{SERVICE}} service and the nightly backup'
        {{FILE_UNIT}}
        {{FILE_BACKUP_UNIT}}
        {{FILE_BACKUP_TIMER}}
        systemctl daemon-reload
        systemctl enable {{SERVICE}}
        systemctl enable --now {{APP}}-backup.timer
        # Started by the first deploy; restarted here when a release is already live, for a new FrankenPHP or unit.
        if [ -e {{CURRENT}} ]; then
            systemctl restart {{SERVICE}}
        fi

        step 'Firewall: only 22, 80, 443 and 443/udp'
        {{FILE_NFTABLES}}
        systemctl enable nftables
        systemctl restart nftables

        step 'SSH: keys only, no root'
        [ -s "$(getent passwd {{ADMIN}} | cut -d: -f6)/.ssh/authorized_keys" ] || fail 'no key for {{ADMIN}}: SSH left as it was.'
        {{FILE_SSHD}}
        sshd -t || { rm -f /etc/ssh/sshd_config.d/00-peirce.conf; fail 'the SSH configuration is invalid: SSH left as it was.'; }
        systemctl reload ssh

        step 'Done'
        echo 'From now on connect as {{ADMIN}} (sudo) or {{DEPLOY}}: root and passwords are off.'
        [ ! -e /var/run/reboot-required ] || echo 'The updates need a reboot: sudo reboot'
        }
        main < /dev/null

        BASH, $values);
}

/**
 * What is wrong with the production environment $vars (the variables of .env.production), or null. APP_DOMAIN is
 * required and APP_URL must be its https address; DB_PATH belongs to the server (server_env_file() sets it); every
 * value must fit in single quotes, which systemd and config_env_parse() both read literally.
 *
 * @param array<string, string> $vars
 */
function server_env_problem(array $vars): ?string
{
    $domain = $vars['APP_DOMAIN'] ?? '';
    $unquotable = array_keys(array_filter($vars, static fn (string $value): bool => preg_match("/['\\x00-\\x1F\\x7F]/", $value) === 1));
    return match (true) {
        preg_match('/^[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?$/D', $domain) !== 1 || !str_contains($domain, '.') =>
            'APP_DOMAIN must be the site\'s domain, e.g. example.com.',
        ($vars['APP_URL'] ?? '') !== "https://$domain" => "APP_URL must be https://$domain.",
        isset($vars['APP_ENV']) && $vars['APP_ENV'] !== 'production' => 'APP_ENV must be production, or not set.',
        isset($vars['DB_PATH']) => 'DB_PATH is set by the server: remove it.',
        $unquotable !== [] => implode(', ', $unquotable) . ': a value cannot contain single quotes or control characters.',
        default => null,
    };
}

/**
 * The /etc/<app>/env written by a deploy: the variables of .env.production, each in single quotes, and DB_PATH.
 *
 * @param array<string, string> $vars
 */
function server_env_file(array $vars, string $app): string
{
    $problem = server_env_problem($vars);
    if ($problem !== null) {
        throw new InvalidArgumentException($problem);
    }
    $lines = array_map(static fn (string $name, string $value): string => "$name='$value'", array_keys($vars), $vars);
    return "# Written by peirce deploy from .env.production (D43): the next deploy overwrites it.\n"
        . implode("\n", $lines) . "\nDB_PATH='" . server_paths($app)['database'] . "'\n";
}

/**
 * The fingerprint of a production environment: the SHA-256 of its variables in a canonical form (sorted, one
 * NAME=value per line), so comments, order and blank lines do not change it, values do. It is what tells whether
 * .env.production and the copy kept as a GitHub secret are the same (D43); it does not reveal the values.
 *
 * @param array<string, string> $vars
 */
function server_env_fingerprint(array $vars): string
{
    ksort($vars, SORT_STRING);
    return hash('sha256', implode('', array_map(static fn (string $name, string $value): string => "$name=$value\n", array_keys($vars), $vars)));
}

/** The name of the release of $commit deployed at $time: sorting the names sorts the releases by time. */
function server_release_id(int $time, string $commit): string
{
    if (preg_match('/^[0-9a-f]{40}$/D', $commit) !== 1) {
        throw new InvalidArgumentException('Not a commit hash.');
    }
    return gmdate('Ymd\THis\Z', $time) . '-' . substr($commit, 0, 12);
}

/** The ssh command that runs $command on $host as $user. */
function server_ssh(string $user, string $host, string $command): array
{
    return ['ssh', '-l', $user, '--', $host, $command];
}

/** The remote command that extracts the release tar read from standard input into a new release directory. */
function server_extract_command(array $paths, string $release): string
{
    $dir = $paths['releases'] . '/' . $release;
    return 'mkdir -- ' . escapeshellarg($dir) . ' && tar -x -C ' . escapeshellarg($dir);
}

/**
 * The functions the deploy and rollback scripts share: put a release live (link and restart), and wait for the site
 * to answer, from the server itself, for up to a minute (the first deploy waits for its certificate).
 */
function server_script_prelude(array $paths, string $domain): string
{
    return strtr(<<<'BASH'
        #!/bin/bash
        # Read whole as a function before it runs, with nothing on standard input (see server_harden_script()).
        main() {
        set -euo pipefail

        step() { printf '\n==> %s\n' "$1"; }
        fail() { printf 'peirce: %s\n' "$1" >&2; exit 1; }
        live() {
            ln -sfn "$1" {{ROOT}}/.current.new
            mv -T {{ROOT}}/.current.new {{CURRENT}}
            sudo -n /usr/bin/systemctl restart {{SERVICE}}
        }
        answers() {
            for _ in $(seq 30); do
                if curl -fsS -o /dev/null -k --max-time 5 --resolve '{{DOMAIN}}:443:127.0.0.1' 'https://{{DOMAIN}}/'; then
                    return 0
                fi
                sleep 2
            done
            return 1
        }

        BASH, [
        '{{ROOT}}' => $paths['root'],
        '{{CURRENT}}' => $paths['current'],
        '{{SERVICE}}' => $paths['service'],
        '{{DOMAIN}}' => $domain,
    ]);
}

/**
 * The deploy (D43), run as the deploy account once the release is extracted: the production environment, a backup,
 * migrations and seeds as the application's user, then the release goes live and must answer; if it does not, the
 * previous one goes back live. Releases beyond SERVER_KEEP_RELEASES are removed, the live one never. A release that
 * never went live is removed when the script stops.
 */
function server_deploy_script(array $paths, string $app, string $release, string $envFile, string $domain): string
{
    if (preg_match('/^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{12}$/D', $release) !== 1 || str_contains($envFile, "\nPEIRCE_EOF\n")) {
        throw new InvalidArgumentException('Invalid release name or environment.');
    }
    $cli = "sudo -n -u $app /usr/local/bin/frankenphp php-cli peirce";
    return server_script_prelude($paths, $domain) . strtr(<<<'BASH'
        release={{RELEASES}}/{{RELEASE}}
        previous=$(readlink {{CURRENT}} || true)
        went_live=
        forget() { [ -n "$went_live" ] || rm -rf -- "$release"; }
        trap forget EXIT
        cd "$release"

        step 'Production environment'
        sudo -n /usr/bin/tee {{ENV}} > /dev/null <<'PEIRCE_EOF'
        {{ENV_FILE}}PEIRCE_EOF
        ln -sfn {{ENV}} .env

        step 'Backup'
        {{CLI}} backup
        step 'Migrations'
        {{CLI}} migrate
        step 'Seeds'
        {{CLI}} seed

        step 'Release {{RELEASE}}'
        live "$release"
        went_live=1
        if ! answers; then
            if [ -n "$previous" ]; then
                live "$previous"
                fail "https://{{DOMAIN}}/ does not answer: $(basename "$previous") is live again. See peirce logs."
            fi
            fail 'https://{{DOMAIN}}/ does not answer. See peirce logs.'
        fi
        echo 'https://{{DOMAIN}}/ answers.'

        ls -1 {{RELEASES}} | sort | head -n -{{KEEP}} | while read -r old; do
            [ "{{RELEASES}}/$old" = "$(readlink {{CURRENT}})" ] || rm -rf -- "{{RELEASES}}/$old"
        done
        }
        main < /dev/null

        BASH, [
        '{{RELEASES}}' => $paths['releases'],
        '{{RELEASE}}' => $release,
        '{{CURRENT}}' => $paths['current'],
        '{{ENV}}' => $paths['env'],
        '{{ENV_FILE}}' => $envFile,
        '{{CLI}}' => $cli,
        '{{DOMAIN}}' => $domain,
        '{{KEEP}}' => (string) SERVER_KEEP_RELEASES,
    ]);
}

/**
 * `peirce rollback` (D43): the release before the live one goes back live. Code only: the database stays as the last
 * migrations left it, which is why migrations are written compatible with the previous code.
 */
function server_rollback_script(array $paths, string $domain): string
{
    return server_script_prelude($paths, $domain) . strtr(<<<'BASH'
        current=$(readlink {{CURRENT}}) || fail 'nothing is deployed yet.'
        target=
        for release in $(ls -1 {{RELEASES}} | sort); do
            [ "{{RELEASES}}/$release" = "$current" ] && break
            target=$release
        done
        [ -n "$target" ] || fail 'there is no release before the live one.'

        step "Release $target"
        live "{{RELEASES}}/$target"
        answers || fail "https://{{DOMAIN}}/ does not answer with $target either. See peirce logs."
        echo "https://{{DOMAIN}}/ answers. The database is as the last deploy left it."
        }
        main < /dev/null

        BASH, [
        '{{RELEASES}}' => $paths['releases'],
        '{{CURRENT}}' => $paths['current'],
        '{{DOMAIN}}' => $domain,
    ]);
}
