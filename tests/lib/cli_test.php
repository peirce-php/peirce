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
$harden = static function (array $args, array $keys) use (&$fakeGithub): array {
    $home = sys_get_temp_dir() . '/peirce-test-home-' . bin2hex(random_bytes(4));
    mkdir("$home/.ssh", 0700, true);
    $fakeGithub("$home/github", ['x86_64' => str_repeat('a', 64), 'aarch64' => str_repeat('b', 64)]);
    try {
        foreach ($keys as $name => $content) {
            file_put_contents("$home/.ssh/$name", $content);
        }
        $args = array_map(static fn (string $arg): string => str_replace('{home}', $home, $arg), $args);
        return test_php(
            "require 'bootstrap.php'; require 'lib/migrate.php'; require 'lib/seed.php'; require 'lib/server.php'; require 'lib/cli.php';\n"
            . 'exit(cli_main(' . var_export(['peirce', 'harden', ...$args], true) . ', getcwd()));',
            ['HOME' => $home, 'PEIRCE_GITHUB_API' => "file://$home/github"],
        );
    } finally {
        test_remove_dir($home);
    }
};

/**
 * Writes into $dir what GitHub's API answers about the FrankenPHP release: the release with the SHA-256 of each
 * binary in $digests (architecture => hash), and an attestation for each hash in $attested (all by default).
 *
 * @param array<string, string> $digests
 * @param list<string>|null $attested
 */
$fakeGithub = static function (string $dir, array $digests, ?array $attested = null): void {
    mkdir("$dir/repos/php/frankenphp/releases/tags", 0700, true);
    mkdir("$dir/repos/php/frankenphp/attestations");
    $assets = array_map(static fn (string $arch, string $sha): array => ['name' => "frankenphp-linux-$arch", 'digest' => "sha256:$sha"], array_keys($digests), $digests);
    file_put_contents("$dir/repos/php/frankenphp/releases/tags/v" . SERVER_FRANKENPHP_VERSION, json_encode(['assets' => [['name' => 'frankenphp-mac-arm64', 'digest' => 'sha256:' . str_repeat('c', 64)], ...$assets]]));
    foreach ($digests as $sha) {
        file_put_contents("$dir/repos/php/frankenphp/attestations/sha256:$sha", in_array($sha, $attested ?? $digests, true)
            ? json_encode(['attestations' => [['bundle' => []]]])
            : json_encode(['message' => 'Not Found', 'status' => '404'])); // GitHub's answer when there is none
    }
};

/**
 * A project directory (a git repository) with a fake gh in bin/, which keeps the secret and the variable in files
 * of gh/ and logs its arguments; "fail" in gh/fail makes every call fail as gh does without a network. Returns the
 * directory and a runner of `peirce <args>` there that uses the fake gh.
 *
 * @return array{dir: string, run: Closure(list<string>, array<string, string>=): array{code: int, stdout: string, stderr: string}}
 */
$fakeGh = static function (): array {
    $dir = sys_get_temp_dir() . '/peirce-test-gh-' . bin2hex(random_bytes(4));
    mkdir("$dir/bin", 0700, true);
    mkdir("$dir/gh");
    file_put_contents("$dir/bin/gh", <<<'SH'
        #!/bin/bash
        echo "$*" >> "$FAKE_GH/log"
        if [ -e "$FAKE_GH/fail" ]; then echo 'error connecting to api.github.com' >&2; exit 1; fi
        case "$1 $2" in
            'secret set') cat > "$FAKE_GH/secret" ;;
            'variable set') printf '%s' "$5" > "$FAKE_GH/variable" ;;
            'variable get')
                if [ -e "$FAKE_GH/variable" ]; then cat "$FAKE_GH/variable"; echo; else echo "variable $3 was not found" >&2; exit 1; fi ;;
            *) exit 2 ;;
        esac
        SH);
    chmod("$dir/bin/gh", 0700);
    exec('git init -q ' . escapeshellarg("$dir/project"));
    $run = static function (array $args, array $env = []) use ($dir): array {
        return test_php(
            "require 'bootstrap.php'; require 'lib/migrate.php'; require 'lib/seed.php'; require 'lib/server.php'; require 'lib/cli.php';\n"
            . 'exit(cli_main(' . var_export(['peirce', ...$args], true) . ', ' . var_export("$dir/project", true) . ', ' . var_export("$dir/project", true) . '));',
            ['PATH' => "$dir/bin:" . getenv('PATH'), 'FAKE_GH' => "$dir/gh", 'ENV_PRODUCTION_SHA256' => '', ...$env],
        );
    };
    return ['dir' => $dir, 'run' => $run];
};

$production = "APP_DOMAIN=example.com\nAPP_URL=https://example.com\nMAIL_URL='smtp://u:zq9secret@mail.example.com'\n";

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

    'test exits with 0 when every test passes, with a line for each file as it ends' => static function () use ($peirce, $fixtures): void {
        $run = $peirce('test', $fixtures . '/passing.fixture.php');
        test_assert_same(0, $run['code']);
        test_assert_contains('ok    tests/fixtures/passing.fixture.php  1 tests, ', $run['stdout']);
        test_assert_contains('1 tests: 1 passed, 0 failed, 0 errors', $run['stdout']);
    },

    'test exits with 1 on a failure and writes the report to stderr' => static function () use ($peirce, $fixtures): void {
        $run = $peirce('test', $fixtures . '/mixed.fixture.php');
        test_assert_same(1, $run['code']);
        test_assert_contains('FAIL  tests/fixtures/mixed.fixture.php  3 tests, 2 not passed', $run['stdout'], 'the progress line');
        test_assert_contains('FAIL  tests/fixtures/mixed.fixture.php › fails', $run['stderr']);
        test_assert_contains('3 tests: 1 passed, 1 failed, 1 errors in ', $run['stderr']);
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

    'harden installs the FrankenPHP binaries GitHub publishes for the release, only if attested' => static function () use ($fakeGithub): void {
        $dir = sys_get_temp_dir() . '/peirce-test-github-' . bin2hex(random_bytes(4));
        $digests = ['x86_64' => str_repeat('1', 64), 'aarch64' => str_repeat('2', 64)];
        try {
            $fakeGithub("$dir/ok", $digests);
            test_assert_same($digests, cli_frankenphp_digests("file://$dir/ok"));
            $fakeGithub("$dir/unattested", $digests, [$digests['x86_64']]);
            test_assert_contains('aarch64 has no build attestation', (string) cli_frankenphp_digests("file://$dir/unattested"));
            $fakeGithub("$dir/missing", ['x86_64' => $digests['x86_64']]);
            test_assert_contains('no SHA-256 for FrankenPHP ' . SERVER_FRANKENPHP_VERSION . ' on aarch64', (string) cli_frankenphp_digests("file://$dir/missing"));
        } finally {
            test_remove_dir($dir);
        }
    },

    'harden --ci-key adds a key of its own for CI' => static function () use ($harden): void {
        $keys = ['id_ed25519.pub' => 'ssh-ed25519 AAAAdev me', 'ci.pub' => 'ssh-ed25519 AAAAci ci'];
        $result = $harden(['example.com', '--ci-key', '{home}/.ssh/ci.pub', '--print'], $keys);
        test_assert_same(0, $result['code'], $result['stderr']);
        test_assert_same(server_harden_script(PEIRCE_APP, 'ssh-ed25519 AAAAdev', ['x86_64' => str_repeat('a', 64), 'aarch64' => str_repeat('b', 64)], 'ssh-ed25519 AAAAci'), $result['stdout']);
        $same = $harden(['example.com', '--ci-key', '{home}/.ssh/id_ed25519.pub', '--print'], $keys);
        test_assert_same(2, $same['code']);
        test_assert_contains('a key of its own', $same['stderr']);
        test_assert_same(2, $harden(['example.com', '--ci-key', '{home}/.ssh/missing.pub'], $keys)['code']);
    },

        'harden --print writes the script for this project without connecting' => static function () use ($harden): void {
        $result = $harden(['root@203.0.113.5', '--print'], ['id_ed25519.pub' => 'ssh-ed25519 AAAA']);
        test_assert_same(0, $result['code'], $result['stderr']);
        test_assert_same(server_harden_script(PEIRCE_APP, 'ssh-ed25519 AAAA', ['x86_64' => str_repeat('a', 64), 'aarch64' => str_repeat('b', 64)]), $result['stdout']);
    },

    'backup copies the database beside it and keeps the newest copies' => static function (): void {
        $dir = sys_get_temp_dir() . '/peirce-test-backup-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $none = test_php("require 'bootstrap.php'; require 'lib/server.php'; require 'lib/cli.php'; exit(cli_backup());", ['DB_PATH' => "$dir/app.sqlite"]);
            test_assert_same(0, $none['code'], $none['stderr']);
            test_assert_contains('No database to back up', $none['stdout']);

            db_run('CREATE TABLE t (v TEXT)', [], $pdo = db_connect("$dir/app.sqlite"));
            db_run("INSERT INTO t VALUES ('kept')", [], $pdo);
            $result = test_php("require 'bootstrap.php'; require 'lib/server.php'; require 'lib/cli.php'; exit(cli_backup());", ['DB_PATH' => "$dir/app.sqlite"]);
            test_assert_same(0, $result['code'], $result['stderr']);
            $copies = glob("$dir/backups/" . PEIRCE_APP . '-*.sqlite');
            test_assert_same(1, count($copies));
            test_assert_same('kept', db_value('SELECT v FROM t', [], db_connect($copies[0])));
            test_assert_same(0700, fileperms("$dir/backups") & 0777);
            test_assert_throws(RuntimeException::class, static fn () => db_backup($copies[0], $pdo));
        } finally {
            test_remove_dir($dir);
        }
        test_assert_same(['a-1', 'a-2'], cli_backup_old(['a-4', 'a-1', 'a-3', 'a-2'], 2));
        test_assert_same([], cli_backup_old(['a-1'], 14));
    },

    'deploy, rollback and logs need a valid .env.production, and the server is APP_DOMAIN unless given' => static function (): void {
        $dir = sys_get_temp_dir() . '/peirce-test-production-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            test_assert_contains('No .env.production', (string) cli_production([], $dir));
            file_put_contents("$dir/.env.production", "APP_DOMAIN=example.com\nAPP_URL=http://example.com\n");
            test_assert_contains('APP_URL must be https://example.com', (string) cli_production([], $dir));
            file_put_contents("$dir/.env.production", "APP_DOMAIN=example.com\nAPP_URL=https://example.com\n");
            test_assert_same('example.com', cli_production([], $dir)['host']);
            test_assert_same('203.0.113.5', cli_production(['203.0.113.5'], $dir)['host']);
            test_assert_same(['--follow'], cli_production(['--follow'], $dir, ['--follow'])['flags']);
            foreach ([['a.com', 'b.com'], ['-oProxyCommand=x'], ['root@example.com'], ['--follow']] as $args) {
                test_assert_true(is_string(cli_production($args, $dir)), implode(' ', $args));
            }
        } finally {
            test_remove_dir($dir);
        }
    },

    'deploy refuses uncommitted changes, and the release is HEAD with its CSS and revision' => static function (): void {
        $dir = sys_get_temp_dir() . '/peirce-test-deploy-' . bin2hex(random_bytes(4));
        mkdir("$dir/stage/public/css", 0700, true);
        mkdir("$dir/project");
        $project = "$dir/project";
        $git = static function (string ...$args) use ($project): string {
            exec('git -C ' . escapeshellarg($project) . ' -c user.name=t -c user.email=t@example.com -c commit.gpgsign=false '
                . implode(' ', array_map(escapeshellarg(...), $args)) . ' 2>&1', $output, $code);
            test_assert_same(0, $code, implode("\n", $output));
            return implode("\n", $output);
        };
        try {
            file_put_contents("$project/input.css", "@import \"tailwindcss\";\n");
            file_put_contents("$project/index.html", "<p class=\"underline\">x</p>\n");
            foreach (CLI_RELEASE_EXCLUDED as $excluded) {
                mkdir("$project/$excluded");
                file_put_contents("$project/$excluded/x.md", "not on the server\n");
            }
            file_put_contents("$project/.gitignore", ".env.*\n");
            file_put_contents("$project/.env.production", "APP_DOMAIN=example.com\nAPP_URL=https://example.com\n");
            $git('init', '-q');
            $git('add', '.');
            $git('commit', '-qm', 'first');
            $commit = $git('rev-parse', 'HEAD');

            file_put_contents("$project/index.html", "changed\n");
            $code = "require 'bootstrap.php'; require 'lib/server.php'; require 'lib/cli.php'; exit(cli_deploy([], " . var_export($project, true) . '));';
            $dirty = test_php($code);
            test_assert_same(1, $dirty['code']);
            test_assert_contains('Uncommitted changes', $dirty['stderr']);
            $git('checkout', '-q', 'index.html');
            file_put_contents("$project/untracked.txt", "not committed\n");
            test_assert_contains('Uncommitted changes', test_php($code)['stderr'], 'untracked files too');
            unlink("$project/untracked.txt");

            cli_deploy_archive($project, (string) cli_dev_find('tailwindcss', (string) getenv('PATH')), "$dir/stage", $commit);
            exec('tar -tf ' . escapeshellarg("$dir/stage/release.tar"), $files);
            sort($files);
            test_assert_same(['.gitignore', 'REVISION', 'index.html', 'input.css', 'public/css/style.css'], $files, '.env.production, tests, docs and dev never leave');
            exec('tar -xOf ' . escapeshellarg("$dir/stage/release.tar") . ' public/css/style.css', $css);
            test_assert_contains('underline', implode('', $css), 'Tailwind saw the committed files');
        } finally {
            test_remove_dir($dir);
        }
    },

    'secrets push uploads .env.production and its fingerprint, and enables the pre-push hook' => static function () use ($fakeGh, $production): void {
        $gh = $fakeGh();
        try {
            $project = $gh['dir'] . '/project';
            test_assert_same(2, $gh['run'](['secrets', 'push'])['code'], 'no .env.production');
            file_put_contents("$project/.env.production", $production);
            $result = $gh['run'](['secrets', 'push']);
            test_assert_same(0, $result['code'], $result['stderr']);
            test_assert_same($production, file_get_contents($gh['dir'] . '/gh/secret'), 'the file as it is');
            test_assert_same(server_env_fingerprint(config_env_parse($production)), file_get_contents($gh['dir'] . '/gh/variable'));
            test_assert_same('.githooks', trim((string) shell_exec('git -C ' . escapeshellarg($project) . ' config core.hooksPath')));
            test_assert_true(!str_contains($result['stdout'] . $result['stderr'], 'zq9secret'), 'no value is printed');
            test_assert_same(2, $gh['run'](['secrets'])['code']);
            test_assert_same(2, $gh['run'](['secrets', 'pull'])['code']);
        } finally {
            test_remove_dir($gh['dir']);
        }
    },

    'secrets check: same, different, or unchecked with the reason' => static function () use ($fakeGh, $production): void {
        $gh = $fakeGh();
        try {
            $project = $gh['dir'] . '/project';
            $none = $gh['run'](['secrets', 'check']);
            test_assert_same(0, $none['code']);
            test_assert_contains('No .env.production here', $none['stdout']);

            file_put_contents("$project/.env.production", $production);
            $notSet = $gh['run'](['secrets', 'check']);
            test_assert_same(0, $notSet['code']);
            test_assert_contains('No ENV_PRODUCTION_SHA256 on GitHub', $notSet['stdout']);

            $gh['run'](['secrets', 'push']);
            file_put_contents("$project/.env.production", "# reordered\n" . implode("\n", array_reverse(explode("\n", trim($production)))) . "\n");
            $same = $gh['run'](['secrets', 'check']);
            test_assert_same(0, $same['code'], $same['stderr']);
            test_assert_contains('is the same as', $same['stdout']);

            file_put_contents("$project/.env.production", $production . "ADMIN_EMAIL=me@example.com\n");
            $different = $gh['run'](['secrets', 'check']);
            test_assert_same(1, $different['code']);
            test_assert_contains('run peirce secrets push', $different['stderr']);

            touch($gh['dir'] . '/gh/fail');
            $offline = $gh['run'](['secrets', 'check']);
            test_assert_same(0, $offline['code'], 'a push is not blocked because GitHub cannot be reached');
            test_assert_contains('error connecting to api.github.com', $offline['stdout']);

            $ci = $gh['run'](['secrets', 'check'], ['ENV_PRODUCTION_SHA256' => server_env_fingerprint(config_env_parse($production))]);
            test_assert_same(1, $ci['code'], 'in CI the fingerprint comes from the environment, not from gh');
        } finally {
            test_remove_dir($gh['dir']);
        }
    },

    'the pre-push hook runs secrets check, and deploy stops when .env.production differs from GitHub' => static function () use ($fakeGh, $production): void {
        $hook = (string) file_get_contents(config_root() . '/.githooks/pre-push');
        test_assert_true(is_executable(config_root() . '/.githooks/pre-push'));
        test_assert_contains("\nexec ./peirce secrets check\n", $hook);

        $gh = $fakeGh();
        try {
            $project = $gh['dir'] . '/project';
            file_put_contents("$project/.env.production", $production);
            file_put_contents("$project/.gitignore", ".env.*\n");
            exec('git -C ' . escapeshellarg($project) . ' add . && git -C ' . escapeshellarg($project) . ' -c user.name=t -c user.email=t@example.com -c commit.gpgsign=false commit -qm first');
            file_put_contents($gh['dir'] . '/gh/variable', str_repeat('0', 64));
            $result = $gh['run'](['deploy']);
            test_assert_same(1, $result['code']);
            test_assert_contains('differs from the production environment on GitHub', $result['stderr']);
        } finally {
            test_remove_dir($gh['dir']);
        }
    },

    'when a process stops the others are stopped too, with exit code 1' => static function () use ($devRun, $devEnd): void {
        $run = $devRun(['php' => 'exit', 'css' => 'wait']);
        $end = $devEnd($run);
        test_assert_same(1, $end['code']);
        test_assert_contains('php stopped: stopping the others.', $end['stderr']);
        test_assert_same([], $end['alive'], 'no process left behind');
    },
];
