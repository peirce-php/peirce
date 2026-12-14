<?php

declare(strict_types=1);

/*
 * lib/server.php (D43). There is no server in the tests: the generated files are checked by the tools that will read
 * them on the server (bash, visudo, nft, systemd-analyze), where they are installed.
 */

$frankenphp = ['x86_64' => str_repeat('a', 64), 'aarch64' => str_repeat('b', 64)];
/**
 * A unit as systemd-analyze verify can check it on this machine: it also checks that ExecStart exists, and FrankenPHP
 * is in /usr/local/bin only on the server, so the copy points to the FrankenPHP running the tests.
 */
$verifiable = static fn (string $unit): string => str_replace('/usr/local/bin/frankenphp', PHP_BINARY, $unit);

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

/**
 * A fake server in a temporary directory, to run the deploy and rollback scripts for real: the same paths under
 * $dir, and stand-ins for sudo (which logs each command, writes with tee, and has FrankenPHP read its standard input
 * as a careless command would), curl (a release with a BROKEN file does not answer) and sleep.
 *
 * @return array{dir: string, paths: array<string, string>, run: Closure(string): array{code: int, stdout: string, stderr: string}, log: Closure(): list<string>, release: Closure(string, bool=): string}
 */
$fakeServer = static function (): array {
    $dir = sys_get_temp_dir() . '/peirce-test-server-' . bin2hex(random_bytes(4));
    $paths = [...server_paths('myblog'), 'root' => "$dir/srv", 'releases' => "$dir/srv/releases", 'current' => "$dir/srv/current", 'env' => "$dir/etc/env"];
    foreach (["$dir/bin", $paths['releases'], "$dir/etc"] as $path) {
        mkdir($path, 0700, true);
    }
    $scripts = [
        'sudo' => <<<'SH'
            #!/bin/bash
            [ "$1" = -n ] || exit 99
            shift
            user=root
            if [ "$1" = -u ]; then user=$2; shift 2; fi
            echo "$user $*" >> "$FAKE_LOG"
            case "$1" in
                /usr/bin/tee) cat > "$2" ;;
                /usr/bin/systemctl) ;;
                /usr/local/bin/frankenphp) cat > /dev/null; [ "${FAKE_FAIL:-}" != "$4" ] ;;
                *) exit 98 ;;
            esac
            SH,
        'curl' => "#!/bin/bash\n[ ! -e \"\$(readlink \"\$FAKE_CURRENT\")/BROKEN\" ]\n",
        'sleep' => "#!/bin/bash\n",
    ];
    foreach ($scripts as $name => $content) {
        file_put_contents("$dir/bin/$name", $content);
        chmod("$dir/bin/$name", 0700);
    }
    $run = static function (string $script, array $env = []) use ($dir, $paths): array {
        $process = proc_open(['bash', '-s'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $dir, [
            ...getenv(), 'PATH' => "$dir/bin:" . getenv('PATH'), 'FAKE_LOG' => "$dir/log", 'FAKE_CURRENT' => $paths['current'], ...$env,
        ]);
        fwrite($pipes[0], $script);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    };
    $log = static function () use ($dir): array {
        $lines = is_file("$dir/log") ? file("$dir/log", FILE_IGNORE_NEW_LINES) : [];
        @unlink("$dir/log");
        return $lines;
    };
    $release = static function (string $id, bool $broken = false) use ($paths): string {
        mkdir($paths['releases'] . "/$id");
        if ($broken) {
            touch($paths['releases'] . "/$id/BROKEN");
        }
        return $id;
    };
    return ['dir' => $dir, 'paths' => $paths, 'run' => $run, 'log' => $log, 'release' => $release];
};

$envFile = server_env_file(['APP_DOMAIN' => 'example.com', 'APP_URL' => 'https://example.com', 'MAIL_URL' => 'smtp://u:pa$$@mail.example.com'], 'myblog');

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

    'the service runs as the application, sandboxed, writing only to shared/ and its state directory' => static function () use ($verifiable): void {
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
            file_put_contents("$dir/myblog.service", $verifiable($unit));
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
        // nft needs CAP_NET_ADMIN even to check: it gets it in a network namespace of its own, where that is allowed
        // (not on every machine: GitHub's Ubuntu runners forbid such namespaces, and may lack nft).
        exec('command -v nft > /dev/null && unshare -rn true 2>&1', $output, $namespaces);
        if ($namespaces === 0) {
            $result = $check(['unshare', '-rn', 'nft', '-c', '-f'], $rules);
            test_assert_same(0, $result['code'], $result['output']);
        }
    },

    'SSH: keys only, no root, only admin and deploy, read before any provider drop-in' => static function () use ($frankenphp): void {
        $sshd = server_sshd();
        foreach (['PermitRootLogin no', 'PasswordAuthentication no', 'KbdInteractiveAuthentication no', 'AllowUsers admin deploy'] as $line) {
            test_assert_contains($line, $sshd);
        }
        test_assert_contains('/etc/ssh/sshd_config.d/00-peirce.conf', server_harden_script('myblog', 'ssh-ed25519 AAAA', $frankenphp));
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

    'the harden script is valid bash, uses the values given, and closes SSH last' => static function () use ($check, $key, $frankenphp): void {
        $script = server_harden_script('myblog', $key, $frankenphp);
        $result = $check(['bash', '-n'], $script);
        test_assert_same(0, $result['code'], $result['output']);
        test_assert_contains("set -euo pipefail\n", $script);
        test_assert_contains('VERSION_ID:-}" = 13', $script, 'Debian 13 only');
        test_assert_contains("grep -qxF '$key'", $script);
        test_assert_contains('useradd --system --user-group --home-dir /srv/myblog', $script);
        test_assert_contains("x86_64) sum={$frankenphp['x86_64']} ;;", $script);
        test_assert_contains("aarch64) sum={$frankenphp['aarch64']} ;;", $script);
        test_assert_contains('/download/v' . SERVER_FRANKENPHP_VERSION . '/frankenphp-linux-$arch', $script);
        test_assert_contains("put /etc/sudoers.d/peirce 0440 root:root 'visudo -cqf'", $script);
        test_assert_contains("put /etc/nftables.conf 0755 root:root 'nft -c -f'", $script);
        test_assert_contains('timedatectl set-ntp true', $script, 'a synchronized clock for the logs');
        $previous = 0;
        foreach (["step 'Accounts", "step 'FrankenPHP", "step 'The myblog.service service and the nightly backup", "step 'Firewall", "step 'SSH", 'systemctl reload ssh', "step 'Done'"] as $step) {
            $position = strpos($script, $step);
            test_assert_true($position !== false && $position > $previous, "$step comes after the previous step");
            $previous = $position;
        }
    },

    'the harden script refuses values it could not quote safely' => static function () use ($key, $frankenphp): void {
        test_assert_throws(InvalidArgumentException::class, static fn () => server_harden_script('myblog', "$key me@laptop", $frankenphp));
        test_assert_throws(InvalidArgumentException::class, static fn () => server_harden_script("my'blog", $key, $frankenphp));
        test_assert_throws(InvalidArgumentException::class, static fn () => server_harden_script('deploy', $key, $frankenphp));
    },
    'the production environment: APP_DOMAIN and its https APP_URL, no DB_PATH, values in single quotes' => static function () use ($envFile): void {
        $ok = ['APP_DOMAIN' => 'example.com', 'APP_URL' => 'https://example.com'];
        test_assert_same(null, server_env_problem($ok));
        test_assert_same(null, server_env_problem([...$ok, 'APP_ENV' => 'production', 'SECRET' => 'a$b\c"d e#f']));
        foreach ([
            [],
            ['APP_DOMAIN' => 'localhost', 'APP_URL' => 'https://localhost'],
            ['APP_DOMAIN' => 'example.com', 'APP_URL' => 'http://example.com'],
            ['APP_DOMAIN' => 'example.com', 'APP_URL' => 'https://example.com/'],
            [...$ok, 'APP_ENV' => 'development'],
            [...$ok, 'DB_PATH' => '/tmp/x.sqlite'],
            [...$ok, 'SECRET' => "it's"],
            [...$ok, 'SECRET' => "a\tb"],
        ] as $vars) {
            test_assert_true(server_env_problem($vars) !== null, var_export($vars, true));
        }
        test_assert_true(!str_contains((string) server_env_problem([...$ok, 'SECRET' => "zq9'secret"]), 'zq9'), 'the message never shows a value');
        test_assert_contains("MAIL_URL='smtp://u:pa\$\$@mail.example.com'\nDB_PATH='/srv/myblog/shared/myblog.sqlite'\n", $envFile);
        test_assert_same([
            'APP_DOMAIN' => 'example.com', 'APP_URL' => 'https://example.com', 'MAIL_URL' => 'smtp://u:pa$$@mail.example.com', 'DB_PATH' => '/srv/myblog/shared/myblog.sqlite',
        ], config_env_parse($envFile), 'the CLI on the server reads the same values systemd does');
    },

    'release names sort by time and carry the commit' => static function (): void {
        $commit = str_repeat('ab', 20);
        test_assert_same('20261213T090500Z-abababababab', server_release_id(gmmktime(9, 5, 0, 12, 13, 2026), $commit));
        test_assert_true(server_release_id(1_000_000_000, $commit) < server_release_id(1_000_000_001, $commit));
        test_assert_throws(InvalidArgumentException::class, static fn () => server_release_id(0, 'HEAD'));
    },

    'the extract command makes a new release directory from a tar on standard input' => static function () use ($fakeServer): void {
        $server = $fakeServer();
        try {
            $source = $server['dir'] . '/source';
            mkdir($source);
            file_put_contents("$source/app.php", '<?php');
            exec('tar -cf ' . escapeshellarg($server['dir'] . '/release.tar') . ' -C ' . escapeshellarg($source) . ' app.php');
            $command = server_extract_command($server['paths'], '20261213T090500Z-abababababab');
            exec('bash -c ' . escapeshellarg($command) . ' < ' . escapeshellarg($server['dir'] . '/release.tar') . ' 2>&1', $output, $code);
            test_assert_same(0, $code, implode("\n", $output));
            test_assert_true(is_file($server['paths']['releases'] . '/20261213T090500Z-abababababab/app.php'));
            exec('bash -c ' . escapeshellarg($command) . ' < /dev/null 2>&1', $output, $again);
            test_assert_true($again !== 0, 'never into an existing release');
        } finally {
            test_remove_dir($server['dir']);
        }
    },

    'deploy: environment, backup, migrations and seeds as the application, then live and answering' => static function () use ($fakeServer, $envFile): void {
        $server = $fakeServer();
        try {
            $id = $server['release']('20261213T090000Z-aaaaaaaaaaaa');
            $result = $server['run'](server_deploy_script($server['paths'], 'myblog', $id, $envFile, 'example.com'));
            test_assert_same(0, $result['code'], $result['stderr']);
            test_assert_same($server['paths']['releases'] . "/$id", readlink($server['paths']['current']));
            test_assert_same($envFile, file_get_contents($server['paths']['env']));
            test_assert_same($server['paths']['env'], readlink($server['paths']['releases'] . "/$id/.env"));
            test_assert_same([
                'root /usr/bin/tee ' . $server['paths']['env'],
                'myblog /usr/local/bin/frankenphp php-cli peirce backup',
                'myblog /usr/local/bin/frankenphp php-cli peirce migrate',
                'myblog /usr/local/bin/frankenphp php-cli peirce seed',
                'root /usr/bin/systemctl restart myblog.service',
            ], $server['log'](), 'every command ran, although FrankenPHP reads standard input');
            test_assert_contains('https://example.com/ answers.', $result['stdout']);
        } finally {
            test_remove_dir($server['dir']);
        }
    },

    'deploy: a release that does not answer gives way to the previous one' => static function () use ($fakeServer, $envFile): void {
        $server = $fakeServer();
        try {
            $good = $server['release']('20261213T090000Z-aaaaaaaaaaaa');
            $server['run'](server_deploy_script($server['paths'], 'myblog', $good, $envFile, 'example.com'));
            $server['log']();
            $broken = $server['release']('20261213T100000Z-bbbbbbbbbbbb', broken: true);
            $result = $server['run'](server_deploy_script($server['paths'], 'myblog', $broken, $envFile, 'example.com'));
            test_assert_same(1, $result['code']);
            test_assert_contains("does not answer: $good is live again", $result['stderr']);
            test_assert_same($server['paths']['releases'] . "/$good", readlink($server['paths']['current']));
            test_assert_same(2, substr_count(implode("\n", $server['log']()), 'systemctl restart'), 'restarted on the new release, then on the old one');
            test_assert_true(is_dir($server['paths']['releases'] . "/$broken"), 'kept, to look at');
        } finally {
            test_remove_dir($server['dir']);
        }
    },

    'deploy: a failed migration stops before going live, and the release is removed' => static function () use ($fakeServer, $envFile): void {
        $server = $fakeServer();
        try {
            $good = $server['release']('20261213T090000Z-aaaaaaaaaaaa');
            $server['run'](server_deploy_script($server['paths'], 'myblog', $good, $envFile, 'example.com'));
            $server['log']();
            $next = $server['release']('20261213T100000Z-bbbbbbbbbbbb');
            $result = $server['run'](server_deploy_script($server['paths'], 'myblog', $next, $envFile, 'example.com'), ['FAKE_FAIL' => 'migrate']);
            test_assert_same(1, $result['code']);
            test_assert_same($server['paths']['releases'] . "/$good", readlink($server['paths']['current']));
            test_assert_true(!file_exists($server['paths']['releases'] . "/$next"));
            test_assert_true(!str_contains(implode("\n", $server['log']()), 'systemctl'), 'no restart');
        } finally {
            test_remove_dir($server['dir']);
        }
    },

    'deploy keeps the last releases, rollback goes back one at a time' => static function () use ($fakeServer, $envFile): void {
        $server = $fakeServer();
        try {
            foreach (range(1, SERVER_KEEP_RELEASES + 2) as $n) {
                $id = $server['release'](sprintf('20261213T%02d0000Z-%012d', $n, $n));
                $result = $server['run'](server_deploy_script($server['paths'], 'myblog', $id, $envFile, 'example.com'));
                test_assert_same(0, $result['code'], $result['stderr']);
            }
            $left = array_values(array_diff(scandir($server['paths']['releases']), ['.', '..']));
            test_assert_same(SERVER_KEEP_RELEASES, count($left));
            test_assert_same(sprintf('20261213T%02d0000Z-%012d', 3, 3), $left[0], 'the oldest went');

            $rollback = server_rollback_script($server['paths'], 'example.com');
            $result = $server['run']($rollback);
            test_assert_same(0, $result['code'], $result['stderr']);
            test_assert_same($server['paths']['releases'] . '/' . $left[SERVER_KEEP_RELEASES - 2], readlink($server['paths']['current']));
            test_assert_contains('The database is as the last deploy left it.', $result['stdout']);
            foreach (range(1, SERVER_KEEP_RELEASES - 2) as $_) {
                $server['run']($rollback);
            }
            test_assert_same($server['paths']['releases'] . '/' . $left[0], readlink($server['paths']['current']));
            $result = $server['run']($rollback);
            test_assert_same(1, $result['code']);
            test_assert_contains('there is no release before the live one', $result['stderr']);
        } finally {
            test_remove_dir($server['dir']);
        }
    },

    'rollback with nothing deployed fails' => static function () use ($fakeServer): void {
        $server = $fakeServer();
        try {
            $result = $server['run'](server_rollback_script($server['paths'], 'example.com'));
            test_assert_same(1, $result['code']);
            test_assert_contains('nothing is deployed yet', $result['stderr']);
        } finally {
            test_remove_dir($server['dir']);
        }
    },

    'the nightly backup runs peirce backup in the live release, and harden enables it' => static function () use ($frankenphp, $verifiable): void {
        $units = server_backup_units('myblog');
        test_assert_contains("\nExecStart=/usr/local/bin/frankenphp php-cli peirce backup\n", $units['service']);
        test_assert_contains("\nConditionPathExists=/srv/myblog/current\n", $units['service']);
        test_assert_contains("\nOnCalendar=*-*-* 03:00:00 UTC\n", $units['timer']);
        test_assert_contains('systemctl enable --now myblog-backup.timer', server_harden_script('myblog', 'ssh-ed25519 AAAA', $frankenphp));
        $dir = sys_get_temp_dir() . '/peirce-test-unit-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            file_put_contents("$dir/myblog-backup.service", $verifiable($units['service']));
            file_put_contents("$dir/myblog-backup.timer", $units['timer']);
            exec('systemd-analyze verify ' . escapeshellarg("$dir/myblog-backup.service") . ' ' . escapeshellarg("$dir/myblog-backup.timer") . ' 2>&1', $output, $code);
            test_assert_same(0, $code, implode("\n", $output));
        } finally {
            test_remove_dir($dir);
        }
    },

    'the scripts are read whole before they run, with nothing on standard input' => static function () use ($envFile, $frankenphp): void {
        foreach ([
            server_harden_script('myblog', 'ssh-ed25519 AAAA', $frankenphp),
            server_deploy_script(server_paths('myblog'), 'myblog', '20261213T090000Z-aaaaaaaaaaaa', $envFile, 'example.com'),
            server_rollback_script(server_paths('myblog'), 'example.com'),
        ] as $script) {
            test_assert_true(str_ends_with($script, "}\nmain < /dev/null\n"));
        }
    },
    'the fingerprint of an environment depends on its values, not on order, comments or blank lines' => static function (): void {
        $a = server_env_fingerprint(config_env_parse("A=1\nB='two'\n"));
        test_assert_same($a, server_env_fingerprint(config_env_parse("# production\nB=two\n\nA=1")));
        test_assert_true($a !== server_env_fingerprint(config_env_parse("A=1\nB=three\n")));
        test_assert_true($a !== server_env_fingerprint(config_env_parse("A=1\nB=two\nC=\n")), 'a new variable counts');
        test_assert_same(64, strlen($a));
    },
    'harden --ci-key opens the deploy account to the CI key, and nothing else' => static function () use ($frankenphp): void {
        $script = server_harden_script('myblog', 'ssh-ed25519 AAAAdev', $frankenphp, 'ssh-ed25519 AAAAci');
        test_assert_same(2, substr_count($script, "'ssh-ed25519 AAAAci'"), 'one grep, one append');
        test_assert_contains("deploy_home=\$(getent passwd deploy | cut -d: -f6)\ngrep -qxF 'ssh-ed25519 AAAAci' \"\$deploy_home/.ssh/authorized_keys\"", $script);
        test_assert_true(!str_contains(server_harden_script('myblog', 'ssh-ed25519 AAAAdev', $frankenphp), 'deploy_home'), 'no CI key, no line');
        test_assert_throws(InvalidArgumentException::class, static fn () => server_harden_script('myblog', 'ssh-ed25519 AAAAdev', $frankenphp, "ssh-ed25519 AAAA'x"));
    },

    'CI installs the FrankenPHP the server runs' => static function (): void {
        $workflow = (string) file_get_contents(config_root() . '/.github/workflows/ci.yml');
        test_assert_contains("\n  FRANKENPHP_VERSION: " . SERVER_FRANKENPHP_VERSION . "\n", $workflow);
        test_assert_contains("gh attestation verify frankenphp --repo php/frankenphp", $workflow, 'the build is FrankenPHP\'s, whatever its checksum');
        test_assert_contains("vars.ENV_PRODUCTION_SHA256 != ''", $workflow, 'deploys only with a production environment');
        test_assert_contains("ENV_PRODUCTION_SHA256: \${{ vars.ENV_PRODUCTION_SHA256 }}", $workflow, 'the fingerprint for peirce deploy');
    },
];
