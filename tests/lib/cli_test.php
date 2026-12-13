<?php

declare(strict_types=1);

$root = config_root();
$fixtures = $root . '/tests/fixtures';

/**
 * Runs the CLI in a separate process, as a user or CI would.
 *
 * @return array{code: int, stdout: string, stderr: string}
 */
$peirce = static function (string ...$args) use ($root): array {
    $process = proc_open(
        [PHP_BINARY, 'php-cli', $root . '/peirce', ...$args], // PHP_BINARY is frankenphp
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
};

/**
 * Starts cli_dev_run() in a separate process group with fake processes (tests/fixtures/dev-process.php),
 * and waits until each of them has printed its first line.
 *
 * @param array<string, string> $modes process name => "wait" or "exit"
 * @return array{process: resource, stdout: resource, stderr: resource, pids: array<string, string>, script: string, output: string}
 */
$devRun = static function (array $modes) use ($root, $fixtures): array {
    $pids = [];
    $commands = [];
    foreach ($modes as $name => $mode) {
        $pids[$name] = tempnam(sys_get_temp_dir(), 'peirce-test-pid-');
        $commands[$name] = [PHP_BINARY, 'php-cli', $fixtures . '/dev-process.php', $pids[$name], $mode];
    }
    $script = tempnam(sys_get_temp_dir(), 'peirce-test-dev-');
    file_put_contents($script, '<?php require "bootstrap.php"; require "lib/migrate.php"; require "lib/cli.php"; exit(cli_dev_run('
        . var_export($commands, true) . ", ['MAIL_URL' => 'smtp://localhost:1025'], getcwd()));");
    // setsid gives the runner its own process group, like a command started in a terminal.
    $process = proc_open(['setsid', PHP_BINARY, 'php-cli', $script], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    stream_set_timeout($pipes[1], 10);
    $output = '';
    while (substr_count($output, 'started') < count($modes)) {
        $line = fgets($pipes[1]);
        if ($line === false) {
            break;
        }
        $output .= $line;
    }
    return ['process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2], 'pids' => $pids, 'script' => $script, 'output' => $output];
};

/**
 * Waits for the runner to end; returns its exit code, all its output and whether any fake process is still alive.
 *
 * @return array{code: int, stdout: string, stderr: string, alive: list<string>}
 */
$devEnd = static function (array $run): array {
    $stdout = $run['output'] . stream_get_contents($run['stdout']);
    $stderr = stream_get_contents($run['stderr']);
    fclose($run['stdout']);
    fclose($run['stderr']);
    $code = proc_close($run['process']);
    $alive = [];
    foreach ($run['pids'] as $name => $file) {
        $pid = (int) file_get_contents($file);
        $deadline = microtime(true) + 3; // a process needs a moment to stop and be reaped
        while ($pid > 0 && posix_kill($pid, 0) && microtime(true) < $deadline) {
            usleep(50_000);
        }
        if ($pid > 0 && posix_kill($pid, 0)) {
            $alive[] = $name;
            posix_kill($pid, SIGKILL);
        }
        unlink($file);
    }
    unlink($run['script']);
    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr, 'alive' => $alive];
};

/**
 * Runs `peirce harden` with a home directory holding $keys in .ssh/ (file name => content); "{home}" in $args is that
 * directory.
 *
 * @param list<string> $args
 * @param array<string, string> $keys
 * @return array{code: int, stdout: string, stderr: string}
 */
$harden = static function (array $args, array $keys): array {
    $home = sys_get_temp_dir() . '/peirce-test-home-' . bin2hex(random_bytes(4));
    mkdir("$home/.ssh", 0700, true);
    try {
        foreach ($keys as $name => $content) {
            file_put_contents("$home/.ssh/$name", $content);
        }
        $args = array_map(static fn (string $arg): string => str_replace('{home}', $home, $arg), $args);
        return test_php(
            "require 'bootstrap.php'; require 'lib/migrate.php'; require 'lib/seed.php'; require 'lib/server.php'; require 'lib/cli.php';\n"
            . 'exit(cli_main(' . var_export(['peirce', 'harden', ...$args], true) . ', getcwd()));',
            ['HOME' => $home],
        );
    } finally {
        test_remove_dir($home);
    }
};

return [
    'with no command it shows the help' => static function () use ($peirce): void {
        $run = $peirce();
        test_assert_same(0, $run['code']);
        test_assert_contains('Usage: peirce <command>', $run['stdout']);
    },

    'an unknown command exits with 2 and writes to stderr' => static function () use ($peirce): void {
        $run = $peirce('nope');
        test_assert_same(2, $run['code']);
        test_assert_same('', $run['stdout']);
        test_assert_contains('Unknown command: nope', $run['stderr']);
    },

    'test exits with 0 when every test passes' => static function () use ($peirce, $fixtures): void {
        $run = $peirce('test', $fixtures . '/passing.fixture.php');
        test_assert_same(0, $run['code']);
        test_assert_contains('1 tests: 1 passed, 0 failed, 0 errors', $run['stdout']);
    },

    'test exits with 1 on a failure and writes the report to stderr' => static function () use ($peirce, $fixtures): void {
        $run = $peirce('test', $fixtures . '/mixed.fixture.php');
        test_assert_same(1, $run['code']);
        test_assert_same('', $run['stdout']);
        test_assert_contains('FAIL  tests/fixtures/mixed.fixture.php › fails', $run['stderr']);
    },

    'dev needs the Tailwind CLI' => static function (): void {
        $plan = cli_dev_plan('/app', '/bin/frankenphp', ['tailwindcss' => null, 'mailpit' => '/bin/mailpit'], []);
        test_assert_same([], $plan['processes']);
        test_assert_contains('Tailwind CSS CLI not found', $plan['notices'][0]);
    },

    'dev runs FrankenPHP, Tailwind and Mailpit on localhost, with Mailpit as mail server' => static function (): void {
        $plan = cli_dev_plan('/app', '/bin/frankenphp', ['tailwindcss' => '/bin/tailwindcss', 'mailpit' => '/bin/mailpit'], []);
        test_assert_same([
            'php' => ['/bin/frankenphp', 'run', '--config', '/app/Caddyfile.dev'],
            'css' => ['/bin/tailwindcss', '-i', '/app/input.css', '-o', '/app/public/css/style.css', '--watch', '--minify'],
            'mail' => ['/bin/mailpit', '--listen', '127.0.0.1:8025', '--smtp', '127.0.0.1:1025'],
        ], $plan['processes']);
        test_assert_same([], $plan['env'], 'the values come from .env');
        test_assert_same([], $plan['notices']);
    },

    'without Mailpit emails meant for it go to the log' => static function (): void {
        $plan = cli_dev_plan('/app', '/bin/frankenphp', ['tailwindcss' => '/bin/tailwindcss', 'mailpit' => null], ['MAIL_URL' => CLI_DEV_MAIL_URL]);
        test_assert_same(['php', 'css'], array_keys($plan['processes']));
        test_assert_same(['MAIL_URL' => 'log://'], $plan['env']);
        test_assert_contains('Mailpit not found', $plan['notices'][0]);
        $own = cli_dev_plan('/app', '/bin/frankenphp', ['tailwindcss' => '/bin/tailwindcss', 'mailpit' => null], ['MAIL_URL' => 'smtp://localhost:2525']);
        test_assert_same([], $own['env'], 'another mail server is kept');
    },

    'the development .env is valid and complete' => static function (): void {
        test_assert_same(
            ['APP_ENV' => 'development', 'APP_URL' => 'https://localhost:8443', 'MAIL_URL' => CLI_DEV_MAIL_URL, 'MAIL_FROM' => 'noreply@peirce.test', 'ADMIN_EMAIL' => ''],
            config_env_parse(cli_env_development()),
        );
    },

    'cli_env_load sets the variables of the file, except those of the real environment' => static function (): void {
        $file = tempnam(sys_get_temp_dir(), 'peirce-test-env-');
        file_put_contents($file, "PEIRCE_TEST_A=from-file\nPEIRCE_TEST_B=from-file\n");
        try {
            $run = test_php(
                'require "bootstrap.php"; require "lib/cli.php";'
                . ' $set = cli_env_load(' . var_export($file, true) . ');'
                . ' echo json_encode([$set, getenv("PEIRCE_TEST_A"), getenv("PEIRCE_TEST_B"), cli_env_load("/nonexistent/.env")]);',
                ['PEIRCE_TEST_B' => 'from-environment'],
            );
            test_assert_same('[["PEIRCE_TEST_A"],"from-file","from-environment",[]]', $run['stdout'], $run['stderr']);
        } finally {
            unlink($file);
        }
    },

    'peirce test ignores .env, the other commands read it' => static function (): void {
        $dir = sys_get_temp_dir() . '/peirce-test-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/.env', "PEIRCE_TEST_ENV=from-file\n");
        try {
            $code = 'require "bootstrap.php"; require "lib/migrate.php"; require "lib/seed.php"; require "lib/test.php"; require "lib/cli.php";'
                . ' cli_main(["peirce", %s, ' . var_export($dir, true) . '], ' . var_export($dir, true) . ', ' . var_export($dir, true) . ');'
                . ' echo "|" . var_export(getenv("PEIRCE_TEST_ENV"), true);';
            $test = test_php(sprintf($code, '"test"'));
            test_assert_true(str_ends_with($test['stdout'], '|false'), 'test: ' . $test['stdout']);
            $help = test_php(sprintf($code, '"help"'));
            test_assert_true(str_ends_with($help['stdout'], "|'from-file'"), 'help: ' . $help['stdout']);
        } finally {
            test_remove_dir($dir);
        }
    },

    'cli_dev_find looks for executables in PATH' => static function (): void {
        test_assert_same(PHP_BINARY, cli_dev_find(basename(PHP_BINARY), '/nonexistent' . PATH_SEPARATOR . dirname(PHP_BINARY)));
        test_assert_same(null, cli_dev_find('surely-not-installed-binary', (string) getenv('PATH')));
        test_assert_same(null, cli_dev_find('passwd', '/etc'), 'a file that is not executable');
    },

    'dev prefixes each line, and Ctrl+C stops every process' => static function () use ($devRun, $devEnd): void {
        $run = $devRun(['php' => 'wait', 'css' => 'wait']);
        // Ctrl+C in a terminal: SIGINT to the whole foreground process group.
        posix_kill(-proc_get_status($run['process'])['pid'], SIGINT);
        $end = $devEnd($run);
        test_assert_contains('[php] started, MAIL_URL=smtp://localhost:1025', $end['stdout']);
        test_assert_contains('[css] started, MAIL_URL=smtp://localhost:1025', $end['stdout']);
        test_assert_same([], $end['alive'], 'no process left behind');
    },

    'harden needs a server, and refuses what is not one' => static function () use ($harden): void {
        foreach ([[], ['--print'], ['-oProxyCommand=x'], ['example.com', 'other.com'], ['example.com', '--key'], ['bad host']] as $args) {
            $result = $harden($args, ['id_ed25519.pub' => 'ssh-ed25519 AAAA me@laptop']);
            test_assert_same(2, $result['code'], implode(' ', $args));
            test_assert_contains('Usage: peirce harden', $result['stderr']);
            test_assert_same('', $result['stdout']);
        }
    },

    'harden needs a public key: from --key, or the first one in ~/.ssh' => static function () use ($harden): void {
        $none = $harden(['example.com'], []);
        test_assert_same(2, $none['code']);
        test_assert_contains('ssh-keygen -t ed25519', $none['stderr']);

        $found = $harden(['example.com', '--print'], ['id_rsa.pub' => 'ssh-rsa AAAArsa', 'id_ed25519.pub' => 'ssh-ed25519 AAAAed me@laptop']);
        test_assert_same(0, $found['code'], $found['stderr']);
        test_assert_contains("grep -qxF 'ssh-ed25519 AAAAed'", $found['stdout'], 'ed25519 first, without the comment');

        $given = $harden(['example.com', '--key', '{home}/.ssh/other.pub', '--print'], ['other.pub' => 'ssh-rsa AAAArsa']);
        test_assert_same(0, $given['code'], $given['stderr']);
        test_assert_contains("grep -qxF 'ssh-rsa AAAArsa'", $given['stdout']);

        $private = $harden(['example.com', '--key', '{home}/.ssh/id_ed25519', '--print'], ['id_ed25519' => "-----BEGIN OPENSSH PRIVATE KEY-----\n"]);
        test_assert_same(2, $private['code']);
        test_assert_contains('is not an SSH public key', $private['stderr']);
        test_assert_true(!str_contains($private['stderr'] . $private['stdout'], 'BEGIN OPENSSH'), 'the private key is never printed');
    },

    'harden --print writes the script for this project without connecting' => static function () use ($harden): void {
        $result = $harden(['root@203.0.113.5', '--print'], ['id_ed25519.pub' => 'ssh-ed25519 AAAA']);
        test_assert_same(0, $result['code'], $result['stderr']);
        test_assert_same(server_harden_script(PEIRCE_APP, 'ssh-ed25519 AAAA'), $result['stdout']);
    },

    'when a process stops the others are stopped too, with exit code 1' => static function () use ($devRun, $devEnd): void {
        $run = $devRun(['php' => 'exit', 'css' => 'wait']);
        $end = $devEnd($run);
        test_assert_same(1, $end['code']);
        test_assert_contains('php stopped: stopping the others.', $end['stderr']);
        test_assert_same([], $end['alive'], 'no process left behind');
    },
];
