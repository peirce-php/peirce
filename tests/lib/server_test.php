<?php

declare(strict_types=1);

/*
 * lib/server.php (D43). There is no server in the tests: the generated files are checked by the tools that will read
 * them on the server (bash, visudo, nft, systemd-analyze), where they are installed.
 */

$key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIDy+4ivhzMpynLnayst6u3XYg3sWZGW/OF9BO/xzl3xG';

/** Runs $command on the file $content; returns its exit code and output. */
$check = static function (array $command, string $content): array {
    $file = tempnam(sys_get_temp_dir(), 'peirce-test-server-');
    file_put_contents($file, $content);
    try {
        $process = proc_open([...$command, $file], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($process), 'output' => $output];
    } finally {
        unlink($file);
    }
};

return [
    'server_target reads [user@]host, admin by default, and refuses what ssh could read as an option' => static function (): void {
        test_assert_same(['user' => 'root', 'host' => '203.0.113.5'], server_target('root@203.0.113.5'));
        test_assert_same(['user' => 'admin', 'host' => 'example.com'], server_target('example.com'));
        test_assert_same(['user' => 'admin', 'host' => '2001:db8::1'], server_target('2001:db8::1'));
        foreach (['', '-oProxyCommand=touch /tmp/x', 'root@-oProxyCommand=x', 'root@', '@example.com', 'a b', 'Root@example.com', 'example.com.', "example.com\n"] as $bad) {
            test_assert_same(null, server_target($bad), var_export($bad, true));
        }
    },

    'server_ssh_command runs the script as root, with sudo when not root, and ends the options before the host' => static function (): void {
        test_assert_same(['ssh', '-l', 'root', '--', 'example.com', 'bash -s'], server_ssh_command('root', 'example.com'));
        test_assert_same(['ssh', '-l', 'admin', '--', 'example.com', 'sudo bash -s'], server_ssh_command('admin', 'example.com'));
    },

    'server_public_key keeps type and key, and refuses anything else' => static function () use ($key): void {
        test_assert_same($key, server_public_key("$key me@laptop\n"));
        test_assert_same('ssh-rsa AAAAB3NzaC1yc2E=', server_public_key('ssh-rsa AAAAB3NzaC1yc2E='));
        foreach ([
            '-----BEGIN OPENSSH PRIVATE KEY-----',
            "command=\"sh\" $key",
            "$key a\n$key b",
            'ssh-dss AAAAB3NzaC1kc3M=',
            "ssh-ed25519 AAAA'quote",
            '',
        ] as $bad) {
            test_assert_same(null, server_public_key($bad), var_export($bad, true));
        }
    },

    'server_app_problem refuses the names of the server accounts and names too long for Linux' => static function (): void {
        test_assert_same(null, server_app_problem('myblog'));
        foreach (['root', 'admin', 'deploy', str_repeat('a', 33)] as $app) {
            test_assert_true(server_app_problem($app) !== null, $app);
        }
    },

    'the service runs as the application, sandboxed, writing only to shared/ and its state directory' => static function (): void {
        $unit = server_unit('myblog');
        foreach ([
            'User=myblog', 'WorkingDirectory=/srv/myblog/current', 'ExecStart=/usr/local/bin/frankenphp run --config Caddyfile',
            'Environment=DB_PATH=/srv/myblog/shared/myblog.sqlite', 'EnvironmentFile=/etc/myblog/env', 'StateDirectory=myblog',
            'AmbientCapabilities=CAP_NET_BIND_SERVICE', 'CapabilityBoundingSet=CAP_NET_BIND_SERVICE', 'NoNewPrivileges=true',
            'ProtectSystem=strict', 'ReadWritePaths=/srv/myblog/shared', 'ProtectHome=true', 'PrivateTmp=true',
        ] as $line) {
            test_assert_contains("\n$line", $unit);
        }
        // systemd-analyze takes the unit's name from the file's: it gets a file named like the real one.
        $dir = sys_get_temp_dir() . '/peirce-test-unit-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents("$dir/myblog.service", $unit);
            exec('systemd-analyze verify ' . escapeshellarg("$dir/myblog.service") . ' 2>&1', $output, $code);
            test_assert_same(0, $code, implode("\n", $output));
            test_assert_same([], $output, 'no warnings');
        } finally {
            test_remove_dir($dir);
        }
    },

    'the firewall drops everything incoming but SSH, HTTP, HTTPS, HTTP/3, ICMP and replies' => static function () use ($check): void {
        $rules = server_nftables();
        test_assert_contains('policy drop;', $rules);
        test_assert_contains('tcp dport { 22, 80, 443 } accept', $rules);
        test_assert_contains('udp dport 443 accept', $rules);
        test_assert_contains('ct state established,related accept', $rules);
        // nft needs CAP_NET_ADMIN even to check: it gets it in a network namespace of its own, where that is allowed.
        exec('unshare -rn true 2>&1', $output, $namespaces);
        if ($namespaces === 0) {
            $result = $check(['unshare', '-rn', 'nft', '-c', '-f'], $rules);
            test_assert_same(0, $result['code'], $result['output']);
        }
    },

    'SSH: keys only, no root, only admin and deploy, read before any provider drop-in' => static function (): void {
        $sshd = server_sshd();
        foreach (['PermitRootLogin no', 'PasswordAuthentication no', 'KbdInteractiveAuthentication no', 'AllowUsers admin deploy'] as $line) {
            test_assert_contains($line, $sshd);
        }
        test_assert_contains('/etc/ssh/sshd_config.d/00-peirce.conf', server_harden_script('myblog', 'ssh-ed25519 AAAA'));
    },

    'sudoers: admin everything, deploy only the deploy commands; visudo accepts it' => static function () use ($check): void {
        $sudoers = server_sudoers('myblog');
        test_assert_contains('admin ALL=(ALL:ALL) NOPASSWD: ALL', $sudoers);
        test_assert_contains('deploy ALL=(root) NOPASSWD: /usr/bin/systemctl restart myblog.service, /usr/bin/tee /etc/myblog/env', $sudoers);
        test_assert_contains('deploy ALL=(myblog) NOPASSWD: /usr/local/bin/frankenphp', $sudoers);
        test_assert_same(2, substr_count($sudoers, "\ndeploy "), 'nothing else for deploy');
        $result = $check(['visudo', '-cqf'], $sudoers);
        test_assert_same(0, $result['code'], $result['output']);
    },

    'the harden script is valid bash, uses the values given, and closes SSH last' => static function () use ($check, $key): void {
        $script = server_harden_script('myblog', $key);
        $result = $check(['bash', '-n'], $script);
        test_assert_same(0, $result['code'], $result['output']);
        test_assert_contains("set -euo pipefail\n", $script);
        test_assert_contains('VERSION_ID:-}" = 13', $script, 'Debian 13 only');
        test_assert_contains("grep -qxF '$key'", $script);
        test_assert_contains('useradd --system --user-group --home-dir /srv/myblog', $script);
        test_assert_contains(SERVER_FRANKENPHP_SHA256['x86_64'], $script);
        test_assert_contains(SERVER_FRANKENPHP_SHA256['aarch64'], $script);
        test_assert_contains('/download/v' . SERVER_FRANKENPHP_VERSION . '/frankenphp-linux-$arch', $script);
        test_assert_contains("put /etc/sudoers.d/peirce 0440 root:root 'visudo -cqf'", $script);
        test_assert_contains("put /etc/nftables.conf 0755 root:root 'nft -c -f'", $script);
        $previous = 0;
        foreach (["step 'Accounts", "step 'FrankenPHP", "step 'The myblog.service", "step 'Firewall", "step 'SSH", 'systemctl reload ssh', "step 'Done'"] as $step) {
            $position = strpos($script, $step);
            test_assert_true($position !== false && $position > $previous, "$step comes after the previous step");
            $previous = $position;
        }
    },

    'the harden script refuses values it could not quote safely' => static function () use ($key): void {
        test_assert_throws(InvalidArgumentException::class, static fn () => server_harden_script('myblog', "$key me@laptop"));
        test_assert_throws(InvalidArgumentException::class, static fn () => server_harden_script("my'blog", $key));
        test_assert_throws(InvalidArgumentException::class, static fn () => server_harden_script('deploy', $key));
    },
];
