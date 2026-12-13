<?php

declare(strict_types=1);

/*
 * The production server (D42, D43): what `peirce harden` writes on a Debian 13 server, as pure functions that return
 * text. Loaded only by the CLI, never by the bootstrap. The paths are the same for every project, named after
 * PEIRCE_APP: the code in /srv/<app>, the environment in /etc/<app>/env, the service <app>.service.
 */

/** The FrankenPHP static binary installed on the server: the release and the SHA-256 GitHub publishes for it. */
const SERVER_FRANKENPHP_VERSION = '1.14.1';
const SERVER_FRANKENPHP_SHA256 = [
    'x86_64' => '7effb0b087cb6a3489d8364f4ae9307eadd9284d494ad146a743a104a400bc40',
    'aarch64' => '3dc20844b2cc67669fb861c86a67e5e05232e7548304e70e3cf48f8b187b4f4a',
];

/** The developer's account (sudo) and the one deploys use, local or from CI (limited, see server_sudoers()). */
const SERVER_ADMIN = 'admin';
const SERVER_DEPLOY = 'deploy';

/** The public keys accepted by server_public_key(). */
const SERVER_KEY_TYPES = [
    'ssh-ed25519', 'sk-ssh-ed25519@openssh.com', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384', 'ecdsa-sha2-nistp521',
    'sk-ecdsa-sha2-nistp256@openssh.com', 'ssh-rsa',
];

/**
 * The server paths of the application $app.
 *
 * @return array{root: string, releases: string, current: string, shared: string, backups: string, database: string, etc: string, env: string, state: string, unit: string, service: string}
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
 * $app must have passed server_app_problem(), $key server_public_key().
 */
function server_harden_script(string $app, string $key): string
{
    if (server_app_problem($app) !== null || preg_match('/^[a-z][a-z0-9-]*$/D', $app) !== 1 || server_public_key($key) !== $key) {
        throw new InvalidArgumentException('Invalid application name or public key.');
    }
    $paths = server_paths($app);
    $file = static fn (string $path, string $mode, string $owner, string $content, string $check = ''): string =>
        "put $path $mode $owner" . ($check === '' ? '' : " '$check'") . " <<'PEIRCE_EOF'\n" . $content . "PEIRCE_EOF\n";
    $values = [
        '{{APP}}' => $app,
        '{{KEY}}' => $key,
        '{{ADMIN}}' => SERVER_ADMIN,
        '{{DEPLOY}}' => SERVER_DEPLOY,
        '{{VERSION}}' => SERVER_FRANKENPHP_VERSION,
        '{{SHA_X86_64}}' => SERVER_FRANKENPHP_SHA256['x86_64'],
        '{{SHA_AARCH64}}' => SERVER_FRANKENPHP_SHA256['aarch64'],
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
        '{{FILE_NFTABLES}}' => $file('/etc/nftables.conf', '0755', 'root:root', server_nftables(), 'nft -c -f'),
        '{{FILE_SSHD}}' => $file('/etc/ssh/sshd_config.d/00-peirce.conf', '0644', 'root:root', server_sshd()),
    ];
    return strtr(<<<'BASH'
        #!/bin/bash
        # peirce harden (D43): prepares a Debian 13 server for {{APP}}. Safe to run again.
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
        usermod -aG systemd-journal {{DEPLOY}}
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

        step 'The {{SERVICE}} service'
        {{FILE_UNIT}}
        systemctl daemon-reload
        systemctl enable {{SERVICE}}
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

        BASH, $values);
}
