<?php

declare(strict_types=1);

/*
 * Project CLI (D10). Each command is a `cli_<command>` function that receives the arguments
 * and the project root, writes to stdout/stderr and returns the exit code.
 */

/**
 * Dispatches the command. $argv is PHP's: $argv[0] is the script name.
 * The global `peirce` (the framework's clone, D34) runs `new` itself and passes every other command to the `peirce`
 * of the project it is run in, as `rails` does (D38); outside a project it works on its own directory.
 *
 * @param list<string> $argv
 */
function cli_main(array $argv, string $root, ?string $cwd = null): int
{
    $command = $argv[1] ?? 'help';
    $args = array_slice($argv, 2);
    $cwd ??= (string) getcwd();

    // The global peirce works on the directory it is run in: a project, or a clone of the framework (D34).
    $here = cli_peirce_root($cwd);
    if ($command !== 'new' && !is_file($root . '/peirce.lock') && $here !== null && $here !== realpath($root)) {
        cli_delegate($here, array_slice($argv, 1));
    }
    if ($here === null && !in_array($command, ['new', 'help', '--help', '-h'], true) && !cli_inside($cwd, $root)) {
        fwrite(STDERR, "Not inside a Peirce project: run `peirce $command` in one, or create one with `peirce new`." . PHP_EOL);
        return 2;
    }
    // The local .env (D39): not for `test`, which must give the same result everywhere, nor for `new`, which works on
    // another directory. `dev` writes the development one if there is none.
    if ($command === 'dev' && !file_exists($root . '/.env')) {
        file_put_contents($root . '/.env', cli_env_development());
        fwrite(STDOUT, 'Created .env with the development values.' . PHP_EOL);
    }
    if (!in_array($command, ['test', 'new'], true)) {
        cli_env_load($root . '/.env');
    }

    return match ($command) {
        'new' => cli_new($args, $root, $cwd),
        'test' => cli_test($args, $root),
        'migrate' => cli_migrate($root),
        'seed' => cli_seed($root),
        'dev' => cli_dev($root),
        'harden' => cli_harden($args, (string) getenv('HOME')),
        'deploy' => cli_deploy($args, $root),
        'rollback' => cli_rollback($args, $root),
        'logs' => cli_logs($args, $root),
        'backup' => cli_backup(),
        'secrets' => cli_secrets($args, $root),
        'help', '--help', '-h' => cli_help(),
        default => cli_unknown($command),
    };
}

/** The development mail server: Mailpit, started by `peirce dev`. */
const CLI_DEV_MAIL_URL = 'smtp://localhost:1025';

/**
 * The .env of a development environment (D39), written by `peirce new` and by `peirce dev` when there is none.
 * The only place with the development values.
 */
function cli_env_development(): string
{
    $mail = CLI_DEV_MAIL_URL;
    return <<<ENV
        # Local configuration (D39): read by ./peirce, never committed. In production the real environment variables
        # are used instead; a variable already set in the environment wins over this file. See docs/structure.md.
        APP_ENV=development
        APP_URL=https://localhost:8443
        MAIL_URL=$mail
        MAIL_FROM=noreply@peirce.test

        # The first administrator (auth module): write your email here, then run ./peirce seed
        ADMIN_EMAIL=

        ENV;
}

/**
 * Puts the variables of the env file $file into the environment of this process, and so of the processes it starts,
 * except those already set: the real environment wins. A missing file sets nothing. Returns the names set.
 *
 * @return list<string>
 */
function cli_env_load(string $file): array
{
    if (!is_file($file)) {
        return [];
    }
    $set = [];
    foreach (config_env_parse((string) file_get_contents($file)) as $name => $value) {
        if (getenv($name) !== false || isset($_SERVER[$name])) {
            continue;
        }
        putenv("$name=$value");
        $set[] = $name;
    }
    return $set;
}

function cli_help(): int
{
    fwrite(STDOUT, <<<TXT
        Usage: peirce <command> [arguments]

        Commands:
          new <name> [--with module,…]  create a project in ./<name>, with the modules and those they require
          dev            development environment: FrankenPHP, Tailwind in watch mode and Mailpit
          harden [user@]host [--key file] [--ci-key file] [--print]
                         prepare a Debian 13 server (first time as root@host, then as admin)
          deploy [host]  deploy the committed HEAD with .env.production (host: APP_DOMAIN by default)
          rollback [host]
                         put the previous release back live (code only, not the database)
          logs [host] [--follow]
                         the application's logs on the server
          secrets push   upload .env.production to GitHub for CI, with its fingerprint; enable the pre-push hook
          secrets check  compare .env.production with the fingerprint on GitHub
          backup         copy the database into backups/ beside it, keeping the last 14
          migrate        apply the pending database migrations (database: DB_PATH)
          seed           run the seeds not run yet (*.dev.php ones only with APP_ENV=development)
          test [path…]   run the tests (default: tests/); accepts directories and files
          help           show this help

        TXT);
    return 0;
}

function cli_unknown(string $command): int
{
    fwrite(STDERR, "Unknown command: $command" . PHP_EOL . 'Run `peirce help` for the list of commands.' . PHP_EOL);
    return 2;
}

/**
 * `peirce test [path…]`: runs the tests (D16). With no arguments it runs the whole tests/ directory.
 * Each file runs in its own process, as many at a time as there are CPUs, and a line on stdout tells when each one
 * ends. `--results <file>` is how a file's process is run: its results go to <file>, as JSON.
 *
 * @param list<string> $args
 */
function cli_test(array $args, string $root): int
{
    if (($args[0] ?? '') === '--results' && isset($args[1])) {
        $results = test_run(test_files(array_slice($args, 2)));
        file_put_contents($args[1], json_encode($results, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
        return test_exit_code($results);
    }
    $start = microtime(true);
    $relative = static fn(string $path): string => str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
    $progress = static function (string $file, array $results, float $seconds) use ($relative): void {
        $failed = count(array_filter($results, static fn(array $r): bool => $r['status'] !== 'pass'));
        fwrite(STDOUT, sprintf(
            '%-4s  %s  %d tests%s, %.1f s' . PHP_EOL,
            $failed === 0 ? 'ok' : 'FAIL',
            $relative($file),
            count($results),
            $failed === 0 ? '' : ", $failed not passed",
            $seconds,
        ));
    };
    $results = test_run_parallel(test_files($args === [] ? [$root . '/tests'] : $args), $root . '/peirce', cli_cpus(), $progress);
    $exitCode = test_exit_code($results);
    fwrite($exitCode === 0 ? STDOUT : STDERR, PHP_EOL . test_report($results, $root, microtime(true) - $start));
    return $exitCode;
}

/** How many CPUs this machine has (Linux and macOS), 1 if it cannot tell. */
function cli_cpus(): int
{
    return max(1, (int) trim((string) shell_exec('getconf _NPROCESSORS_ONLN 2>/dev/null')));
}

/** The public keys `peirce harden` looks for in ~/.ssh when --key is not given, in this order. */
const CLI_HARDEN_KEYS = ['id_ed25519.pub', 'id_ecdsa.pub', 'id_rsa.pub'];

/**
 * `peirce harden [user@]host [--key file] [--ci-key file] [--print]`: runs server_harden_script() as root on the server
 * over SSH (D43). The first time as root@host, then as admin (the default user). The key is the developer's public
 * key, given or found in $home/.ssh; --ci-key adds the public key of deploys from CI, to the deploy account only.
 * --print writes the script instead of running it.
 *
 * @param list<string> $args
 */
function cli_harden(array $args, string $home): int
{
    $options = cli_harden_args($args, $home);
    if (is_string($options)) {
        fwrite(STDERR, $options . PHP_EOL . 'Usage: peirce harden [user@]host [--key public-key-file] [--ci-key public-key-file] [--print]' . PHP_EOL);
        return 2;
    }
    $problem = server_app_problem(PEIRCE_APP);
    if ($problem !== null) {
        fwrite(STDERR, $problem . PHP_EOL);
        return 2;
    }
    $frankenphp = cli_frankenphp_digests(config_get('PEIRCE_GITHUB_API', 'https://api.github.com'));
    if (is_string($frankenphp)) {
        fwrite(STDERR, $frankenphp . PHP_EOL);
        return 1;
    }
    $script = server_harden_script(PEIRCE_APP, $options['key'], $frankenphp, $options['ci_key']);
    if ($options['print']) {
        fwrite(STDOUT, $script);
        return 0;
    }
    $process = proc_open(server_ssh_command($options['user'], $options['host']), [0 => ['pipe', 'r'], 1 => STDOUT, 2 => STDERR], $pipes);
    fwrite($pipes[0], $script);
    fclose($pipes[0]);
    return proc_close($process);
}

/**
 * The SHA-256 of the FrankenPHP binaries of SERVER_FRANKENPHP_VERSION, by architecture, as GitHub publishes them for
 * the release, each checked to have a build attestation in php/frankenphp (made by FrankenPHP's release workflow); or
 * the message that explains what is missing. $api is GitHub's API (PEIRCE_GITHUB_API changes it, for the tests).
 *
 * @return array<string, string>|string
 */
function cli_frankenphp_digests(string $api): array|string
{
    // ignore_errors: a 404 (no attestation for a hash) is an answer to read, {"message": "Not Found"}, not a failure.
    $get = static fn (string $path): mixed => json_decode((string) file_get_contents($api . $path, context: stream_context_create([
        'http' => ['header' => "User-Agent: peirce\r\nAccept: application/vnd.github+json\r\n", 'timeout' => 30, 'ignore_errors' => true],
    ])), true, flags: JSON_THROW_ON_ERROR);
    $release = $get('/repos/php/frankenphp/releases/tags/v' . SERVER_FRANKENPHP_VERSION);
    $digests = [];
    foreach (SERVER_ARCHITECTURES as $arch) {
        $asset = array_find($release['assets'] ?? [], static fn (array $a): bool => ($a['name'] ?? '') === "frankenphp-linux-$arch");
        if (preg_match('/^sha256:([0-9a-f]{64})$/D', (string) ($asset['digest'] ?? ''), $match) !== 1) {
            return "GitHub publishes no SHA-256 for FrankenPHP " . SERVER_FRANKENPHP_VERSION . " on $arch.";
        }
        if (($get('/repos/php/frankenphp/attestations/sha256:' . $match[1])['attestations'] ?? []) === []) {
            return "The FrankenPHP " . SERVER_FRANKENPHP_VERSION . " binary for $arch has no build attestation from php/frankenphp: not installing it.";
        }
        $digests[$arch] = $match[1];
    }
    return $digests;
}

/**
 * The options of `peirce harden`, or the message that explains what is wrong with them.
 *
 * @param list<string> $args
 * @return array{user: string, host: string, key: string, ci_key: ?string, print: bool}|string
 */
function cli_harden_args(array $args, string $home): array|string
{
    $target = null;
    $keyFile = null;
    $ciKeyFile = null;
    $print = false;
    for ($i = 0; $i < count($args); $i++) {
        match (true) {
            $args[$i] === '--print' => $print = true,
            $args[$i] === '--key' && isset($args[$i + 1]) => $keyFile = $args[++$i],
            $args[$i] === '--ci-key' && isset($args[$i + 1]) => $ciKeyFile = $args[++$i],
            $target === null && !str_starts_with($args[$i], '-') => $target = $args[$i],
            default => $target = '',
        };
    }
    $parsed = server_target((string) $target);
    if ($target === null || $target === '' || $parsed === null) {
        return $target === null ? 'Which server?' : 'Invalid arguments.';
    }
    if ($keyFile === null) {
        $found = array_filter(array_map(static fn (string $name): string => "$home/.ssh/$name", CLI_HARDEN_KEYS), is_file(...));
        if ($found === []) {
            return "No public key in $home/.ssh (" . implode(', ', CLI_HARDEN_KEYS) . '): create one with ssh-keygen -t ed25519, or give it with --key.';
        }
        $keyFile = reset($found);
    }
    $key = is_file($keyFile) ? server_public_key((string) file_get_contents($keyFile)) : null;
    if ($key === null) {
        return "$keyFile is not an SSH public key.";
    }
    $ciKey = $ciKeyFile === null ? null : (is_file($ciKeyFile) ? server_public_key((string) file_get_contents($ciKeyFile)) : null);
    if ($ciKeyFile !== null && ($ciKey === null || $ciKey === $key)) {
        return $ciKey === null ? "$ciKeyFile is not an SSH public key." : 'The CI key must be a key of its own, not yours.';
    }
    return [...$parsed, 'key' => $key, 'ci_key' => $ciKey, 'print' => $print];
}

/**
 * `peirce backup`: copies the database into backups/ beside it (D43), named after the project and the time, and
 * removes the oldest copies beyond SERVER_KEEP_BACKUPS. Without a database there is nothing to copy.
 */
function cli_backup(): int
{
    $database = db_path();
    if (!is_file($database)) {
        fwrite(STDOUT, "No database to back up: $database" . PHP_EOL);
        return 0;
    }
    $dir = dirname($database) . '/backups';
    if (!is_dir($dir)) {
        mkdir($dir, 0700);
    }
    $file = $dir . '/' . PEIRCE_APP . '-' . gmdate('Ymd\THis\Z') . '.sqlite';
    db_backup($file);
    fwrite(STDOUT, "Backed up to $file" . PHP_EOL);
    foreach (cli_backup_old(glob($dir . '/' . PEIRCE_APP . '-*.sqlite') ?: [], SERVER_KEEP_BACKUPS) as $old) {
        unlink($old);
        fwrite(STDOUT, "Removed $old" . PHP_EOL);
    }
    return 0;
}

/**
 * The backups to remove so that the newest $keep remain. Their names sort by time.
 *
 * @param list<string> $files
 * @return list<string>
 */
function cli_backup_old(array $files, int $keep): array
{
    sort($files);
    return array_slice($files, 0, max(0, count($files) - $keep));
}

/**
 * The production environment (.env.production, D43) and the server it goes to: the host given, or APP_DOMAIN.
 * Or the message that explains what is wrong.
 *
 * @param list<string> $args
 * @param list<string> $flags the options the command accepts
 * @return array{host: string, env: array<string, string>, flags: list<string>}|string
 */
function cli_production(array $args, string $root, array $flags = []): array|string
{
    $file = $root . '/.env.production';
    if (!is_file($file)) {
        return 'No .env.production: write the production environment there (see docs/production.md).';
    }
    $env = config_env_parse((string) file_get_contents($file));
    $problem = server_env_problem($env);
    if ($problem !== null) {
        return ".env.production: $problem";
    }
    $given = array_values(array_diff($args, $flags));
    if (count($given) > 1 || array_filter($given, static fn (string $arg): bool => str_starts_with($arg, '-')) !== []) {
        return 'Invalid arguments.';
    }
    $host = $given[0] ?? $env['APP_DOMAIN'];
    if (server_target($host) === null || str_contains($host, '@')) {
        return "Invalid host: $host";
    }
    return ['host' => $host, 'env' => $env, 'flags' => array_values(array_intersect($args, $flags))];
}

/**
 * Runs $command with standard output and error passed through, and $input (a file path) or nothing as standard
 * input. Returns its exit code.
 *
 * @param list<string> $command
 */
function cli_run(array $command, ?string $input = null, ?string $cwd = null): int
{
    $process = proc_open($command, [0 => $input === null ? ['file', '/dev/null', 'r'] : ['file', $input, 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $cwd);
    return proc_close($process);
}

/**
 * Runs $command and returns its exit code and standard output; standard error is passed through.
 *
 * @param list<string> $command
 * @return array{code: int, stdout: string}
 */
function cli_capture(array $command, ?string $cwd = null): array
{
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, $cwd);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return ['code' => proc_close($process), 'stdout' => $stdout];
}

/**
 * `peirce deploy [host]` (D43): sends the committed HEAD, with the CSS built here, to the server as a new release,
 * and runs server_deploy_script() there as the deploy account. A working tree with uncommitted changes stops it:
 * what is deployed is what is committed.
 *
 * @param list<string> $args
 */
function cli_deploy(array $args, string $root): int
{
    $production = cli_production($args, $root);
    if (is_string($production)) {
        fwrite(STDERR, $production . PHP_EOL . 'Usage: peirce deploy [host]' . PHP_EOL);
        return 2;
    }
    $status = cli_capture(['git', 'status', '--porcelain'], $root);
    if ($status['code'] !== 0 || $status['stdout'] !== '') {
        fwrite(STDERR, ($status['code'] !== 0 ? 'Not a git repository with a commit.' : 'Uncommitted changes: commit them, or stash them, first.') . PHP_EOL);
        return 1;
    }
    $secrets = cli_secrets_compare($root);
    if ($secrets['state'] === 'different') {
        fwrite(STDERR, $secrets['message'] . PHP_EOL);
        return 1;
    }
    if ($secrets['state'] !== 'same') {
        fwrite(STDOUT, $secrets['message'] . PHP_EOL);
    }
    $tailwind = cli_dev_find('tailwindcss', (string) getenv('PATH'));
    if ($tailwind === null) {
        fwrite(STDERR, 'The Tailwind CLI (tailwindcss) is needed to build the CSS: see README.md.' . PHP_EOL);
        return 1;
    }
    $commit = trim(cli_capture(['git', 'rev-parse', 'HEAD'], $root)['stdout']);
    $release = server_release_id(time(), $commit);
    $paths = server_paths(PEIRCE_APP);
    $script = server_deploy_script($paths, PEIRCE_APP, $release, server_env_file($production['env'], PEIRCE_APP), $production['env']['APP_DOMAIN']);

    $stage = sys_get_temp_dir() . '/peirce-deploy-' . bin2hex(random_bytes(6));
    mkdir($stage . '/public/css', 0700, true);
    try {
        fwrite(STDOUT, "==> Building release $release" . PHP_EOL);
        cli_deploy_archive($root, $tailwind, $stage, $commit);
        fwrite(STDOUT, "==> Sending it to {$production['host']}" . PHP_EOL);
        $code = cli_run(server_ssh(SERVER_DEPLOY, $production['host'], server_extract_command($paths, $release)), $stage . '/release.tar');
        if ($code !== 0) {
            fwrite(STDERR, 'The release could not be sent: is the server prepared with peirce harden?' . PHP_EOL);
            return 1;
        }
        file_put_contents($stage . '/deploy.sh', $script);
        return cli_run(server_ssh(SERVER_DEPLOY, $production['host'], 'bash -s'), $stage . '/deploy.sh') === 0 ? 0 : 1;
    } finally {
        array_map(unlink(...), array_filter(["$stage/release.tar", "$stage/deploy.sh", "$stage/REVISION", "$stage/public/css/style.css"], is_file(...)));
        array_map(rmdir(...), ["$stage/public/css", "$stage/public", $stage]);
    }
}

/** What a release leaves out (ASVS 15.2.3): production has no tests, documentation or development tools. */
const CLI_RELEASE_EXCLUDED = ['tests', 'docs', 'dev'];

/**
 * Writes $stage/release.tar: the files of HEAD (`git archive`) but CLI_RELEASE_EXCLUDED, the CSS built with
 * Tailwind, and REVISION with the commit, so the server can tell which commit is live.
 */
function cli_deploy_archive(string $root, string $tailwind, string $stage, string $commit): void
{
    cli_css($tailwind, $root, $stage . '/public/css/style.css');
    file_put_contents($stage . '/REVISION', $commit . "\n");
    $steps = [
        ['git', 'archive', '--format=tar', '-o', $stage . '/release.tar', $commit, '--', '.', ...array_map(static fn (string $path): string => ":(exclude)$path", CLI_RELEASE_EXCLUDED)],
        ['tar', '-rf', $stage . '/release.tar', '-C', $stage, 'public/css/style.css', 'REVISION'],
    ];
    foreach ($steps as $step) {
        if (cli_capture($step, $root)['code'] !== 0) {
            throw new RuntimeException('Could not build the release: ' . implode(' ', $step));
        }
    }
}

/** The GitHub secret that holds .env.production for CI, and the repository variable with its fingerprint (D43). */
const CLI_SECRET = 'ENV_PRODUCTION';
const CLI_SECRET_FINGERPRINT = 'ENV_PRODUCTION_SHA256';

/**
 * `peirce secrets push|check` (D43).
 *
 * @param list<string> $args
 */
function cli_secrets(array $args, string $root): int
{
    if ($args === ['check']) {
        $secrets = cli_secrets_compare($root);
        fwrite($secrets['state'] === 'different' ? STDERR : STDOUT, $secrets['message'] . PHP_EOL);
        return $secrets['state'] === 'different' ? 1 : 0;
    }
    if ($args !== ['push']) {
        fwrite(STDERR, 'Usage: peirce secrets push|check' . PHP_EOL);
        return 2;
    }
    $production = cli_production([], $root);
    if (is_string($production)) {
        fwrite(STDERR, $production . PHP_EOL);
        return 2;
    }
    $fingerprint = server_env_fingerprint($production['env']);
    $steps = [
        [['gh', 'secret', 'set', CLI_SECRET], $root . '/.env.production'],
        [['gh', 'variable', 'set', CLI_SECRET_FINGERPRINT, '--body', $fingerprint], null],
        [['git', 'config', 'core.hooksPath', '.githooks'], null],
    ];
    foreach ($steps as [$command, $input]) {
        if (cli_run($command, $input, $root) !== 0) {
            fwrite(STDERR, 'Failed: ' . implode(' ', $command) . PHP_EOL);
            return 1;
        }
    }
    fwrite(STDOUT, 'GitHub has .env.production as the secret ' . CLI_SECRET . ', and its fingerprint as the variable '
        . CLI_SECRET_FINGERPRINT . '. The pre-push hook (.githooks/pre-push) now stops a push while they differ.' . PHP_EOL);
    return 0;
}

/**
 * Compares .env.production with the fingerprint of the copy CI has: the ENV_PRODUCTION_SHA256 environment variable
 * when set (CI passes the repository variable), else the repository variable read with gh. The states:
 * `same`, `different` (stop), and `unchecked` (no .env.production here, no fingerprint on GitHub, or gh could not
 * tell: with the reason in the message, which never contains a value).
 *
 * @return array{state: 'same'|'different'|'unchecked', message: string}
 */
function cli_secrets_compare(string $root): array
{
    $file = $root . '/.env.production';
    if (!is_file($file)) {
        return ['state' => 'unchecked', 'message' => 'No .env.production here: nothing to compare with GitHub.'];
    }
    $local = server_env_fingerprint(config_env_parse((string) file_get_contents($file)));
    $expected = (string) getenv(CLI_SECRET_FINGERPRINT);
    if ($expected === '') {
        $process = proc_open(['gh', 'variable', 'get', CLI_SECRET_FINGERPRINT], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        if ($code !== 0) {
            return ['state' => 'unchecked', 'message' => str_contains($stderr, 'was not found')
                ? 'No ' . CLI_SECRET_FINGERPRINT . ' on GitHub: CI has no production environment (peirce secrets push gives it one).'
                : 'Could not read ' . CLI_SECRET_FINGERPRINT . ' with gh, so .env.production was not compared with GitHub: ' . trim($stderr)];
        }
        $expected = trim($stdout);
    }
    return hash_equals($expected, $local)
        ? ['state' => 'same', 'message' => '.env.production is the same as the production environment on GitHub.']
        : ['state' => 'different', 'message' => '.env.production differs from the production environment on GitHub, which CI would deploy: '
            . 'run peirce secrets push, or bring .env.production back to what was pushed.'];
}

/**
 * `peirce rollback [host]` (D43): the release before the live one goes back live.
 *
 * @param list<string> $args
 */
function cli_rollback(array $args, string $root): int
{
    $production = cli_production($args, $root);
    if (is_string($production)) {
        fwrite(STDERR, $production . PHP_EOL . 'Usage: peirce rollback [host]' . PHP_EOL);
        return 2;
    }
    $script = sys_get_temp_dir() . '/peirce-rollback-' . bin2hex(random_bytes(6));
    file_put_contents($script, server_rollback_script(server_paths(PEIRCE_APP), $production['env']['APP_DOMAIN']));
    try {
        return cli_run(server_ssh(SERVER_DEPLOY, $production['host'], 'bash -s'), $script) === 0 ? 0 : 1;
    } finally {
        unlink($script);
    }
}

/**
 * `peirce logs [host] [--follow]` (D43): the last lines of the application's journal on the server, and with
 * --follow the new ones as they come.
 *
 * @param list<string> $args
 */
function cli_logs(array $args, string $root): int
{
    $production = cli_production($args, $root, ['--follow']);
    if (is_string($production)) {
        fwrite(STDERR, $production . PHP_EOL . 'Usage: peirce logs [host] [--follow]' . PHP_EOL);
        return 2;
    }
    $command = 'journalctl --unit ' . server_paths(PEIRCE_APP)['service'] . ' --lines 200 --no-pager'
        . ($production['flags'] === [] ? '' : ' --follow');
    return cli_run(server_ssh(SERVER_DEPLOY, $production['host'], $command));
}

/**
 * `peirce migrate`: applies the pending migrations (D20) to the database in DB_PATH.
 */
function cli_migrate(string $root): int
{
    $applied = migrate_run(db_connection(), migrate_files(migrate_sources($root, PEIRCE_MODULES)));
    fwrite(STDOUT, $applied === []
        ? 'Nothing to migrate.' . PHP_EOL
        : implode('', array_map(static fn(string $id): string => "Applied $id" . PHP_EOL, $applied)));
    return 0;
}

/**
 * `peirce seed`: runs the seeds not run yet (D37), after checking that no migration is pending:
 * seeds are written for the latest schema.
 */
function cli_seed(string $root): int
{
    $pdo = db_connection();
    if (migrate_pending($pdo, migrate_files(migrate_sources($root, PEIRCE_MODULES))) !== []) {
        fwrite(STDERR, 'Pending migrations: run `peirce migrate` first.' . PHP_EOL);
        return 1;
    }
    $done = seed_run($pdo, seed_files(seed_sources($root, PEIRCE_MODULES), config_is_development()));
    fwrite(STDOUT, $done === []
        ? 'Nothing to seed.' . PHP_EOL
        : implode('', array_map(static fn(string $id): string => "Seeded $id" . PHP_EOL, $done)));
    return 0;
}

/**
 * `peirce dev`: applies the pending migrations, then runs FrankenPHP with Caddyfile.dev, Tailwind in watch mode
 * and, if installed, Mailpit, until Ctrl+C or until one of them stops.
 */
function cli_dev(string $root): int
{
    $plan = cli_dev_plan($root, PHP_BINARY, [
        'tailwindcss' => cli_dev_find('tailwindcss', (string) getenv('PATH')),
        'mailpit' => cli_dev_find('mailpit', (string) getenv('PATH')),
    ], getenv());
    foreach ($plan['notices'] as $notice) {
        fwrite(STDERR, $notice . PHP_EOL);
    }
    if ($plan['processes'] === []) {
        return 1;
    }
    cli_migrate($root);
    fwrite(STDOUT, 'https://localhost:8443' . (isset($plan['processes']['mail']) ? ' · emails on http://localhost:8025' : '') . ' · Ctrl+C to stop' . PHP_EOL);
    return cli_dev_run($plan['processes'], $plan['env'], $root);
}

/**
 * Path of an executable found in $path (a PATH value), or null.
 */
function cli_dev_find(string $binary, string $path): ?string
{
    foreach (explode(PATH_SEPARATOR, $path) as $dir) {
        $candidate = rtrim($dir, '/') . '/' . $binary;
        if ($dir !== '' && is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }
    return null;
}

/**
 * What `peirce dev` runs: the commands by name and the environment they get on top of the current one.
 * Without Tailwind there is nothing to run (processes is empty); without Mailpit emails go to the log.
 * The development values come from .env (D39): the plan changes only MAIL_URL, to the log, when Mailpit is missing.
 *
 * @param array{tailwindcss: ?string, mailpit: ?string} $binaries
 * @param array<string, string> $env
 * @return array{processes: array<string, list<string>>, env: array<string, string>, notices: list<string>}
 */
function cli_dev_plan(string $root, string $frankenphp, array $binaries, array $env): array
{
    if ($binaries['tailwindcss'] === null) {
        return ['processes' => [], 'env' => [], 'notices' => ['Tailwind CSS CLI not found in PATH: install the standalone binary (see README.md).']];
    }
    $processes = [
        'php' => [$frankenphp, 'run', '--config', $root . '/Caddyfile.dev'],
        // Without "=always" Tailwind stops when its stdin closes, so it never outlives peirce dev.
        'css' => [$binaries['tailwindcss'], '-i', $root . '/input.css', '-o', $root . '/public/css/style.css', '--watch', '--minify'],
    ];
    $notices = [];
    if ($binaries['mailpit'] !== null) {
        // Mailpit listens on every interface by default: the emails would be visible to the whole network.
        $processes['mail'] = [$binaries['mailpit'], '--listen', '127.0.0.1:8025', '--smtp', '127.0.0.1:1025'];
    } else {
        $notices[] = 'Mailpit not found in PATH: emails go to the log (see README.md to install it).';
    }
    // The development values come from .env (D39). Only one is changed: without Mailpit, its address would make every
    // email fail, so they go to the log.
    $extra = [];
    if ($binaries['mailpit'] === null && ($env['MAIL_URL'] ?? '') === CLI_DEV_MAIL_URL) {
        $extra['MAIL_URL'] = 'log://';
    }
    return ['processes' => $processes, 'env' => $extra, 'notices' => $notices];
}

/**
 * Runs the processes side by side, each line of their output prefixed with their name.
 * Ctrl+C in a terminal reaches the whole foreground process group, so every process stops on its own.
 * No signal handler is installed: with FrankenPHP 1.14.1, pcntl_signal() handlers crash php-cli when a signal arrives.
 * If one process stops by itself, the others get SIGTERM (SIGKILL after 5 seconds) and the exit code is 1.
 *
 * @param array<string, list<string>> $processes name => command
 * @param array<string, string> $env added to the current environment
 */
function cli_dev_run(array $processes, array $env, string $cwd): int
{
    $running = [];
    foreach ($processes as $name => $command) {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, [...getenv(), ...$env]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $running[$name] = ['process' => $process, 'stdin' => $pipes[0], 'out' => [$pipes[1], $pipes[2]], 'buffer' => ['', '']];
    }
    $width = max(array_map(strlen(...), array_keys($processes)));
    $print = static function (string $name, string $line) use ($width): void {
        fwrite(STDOUT, '[' . str_pad($name, $width) . '] ' . $line . PHP_EOL);
    };

    $stopped = null;
    while ($stopped === null) {
        $streams = array_merge(...array_values(array_map(static fn(array $p): array => $p['out'], $running)));
        $write = $except = null;
        if (stream_select($streams, $write, $except, 0, 200_000) > 0) {
            foreach ($running as $name => &$entry) {
                foreach ($entry['out'] as $i => $stream) {
                    $entry['buffer'][$i] .= (string) fread($stream, 65536);
                    while (($newline = strpos($entry['buffer'][$i], "\n")) !== false) {
                        $print($name, rtrim(substr($entry['buffer'][$i], 0, $newline), "\r"));
                        $entry['buffer'][$i] = substr($entry['buffer'][$i], $newline + 1);
                    }
                }
            }
            unset($entry);
        }
        foreach ($running as $name => $entry) {
            if (!proc_get_status($entry['process'])['running']) {
                $stopped = $name;
                break;
            }
        }
    }

    fwrite(STDERR, "$stopped stopped: stopping the others." . PHP_EOL);
    foreach ($running as $entry) {
        proc_terminate($entry['process'], SIGTERM);
    }
    $deadline = microtime(true) + 5;
    foreach ($running as $entry) {
        while (proc_get_status($entry['process'])['running'] && microtime(true) < $deadline) {
            usleep(50_000);
        }
        if (proc_get_status($entry['process'])['running']) {
            proc_terminate($entry['process'], SIGKILL);
        }
        fclose($entry['stdin']);
        array_map(fclose(...), $entry['out']);
        proc_close($entry['process']);
    }
    return 1;
}

/*
 * `peirce new` (D18, D34, D35, D38): a project made of framework files, copied as they are and recorded in
 * peirce.lock, and application files, which the project owns.
 */

/** Framework files and directories (D35): the project never edits them, a future `peirce update` replaces them. */
const CLI_FRAMEWORK_PATHS = [
    'VERSION', 'peirce', 'bootstrap.php', 'lib', 'migrations', 'public/index.php', 'public/js/htmx.min.js',
    'views/_head.php', 'views/styleguide.php', 'views/hello.php', 'views/sitemap.php', 'dev/hot-reload', '.githooks',
];

/** Application files copied as they are; the views not in CLI_FRAMEWORK_PATHS and the chosen modules are copied too. */
const CLI_APP_PATHS = ['input.css', '.github/workflows/ci.yml', 'Caddyfile', 'Caddyfile.common', 'Caddyfile.dev', 'public/favicon.svg', 'seeds', 'tests/views'];

/** Marks the end of the lines of .gitignore that a project needs: the ones after it are the framework repository's. */
const CLI_GITIGNORE_MARKER = '# --- Framework repository only';

/**
 * The root of the Peirce project that contains $dir (a directory with peirce.lock and peirce), or null.
 */
function cli_project_root(string $dir): ?string
{
    $dir = realpath($dir);
    while (is_string($dir)) {
        if (is_file($dir . '/peirce.lock') && is_file($dir . '/peirce')) {
            return $dir;
        }
        $parent = dirname($dir);
        $dir = $parent === $dir ? false : $parent;
    }
    return null;
}

/**
 * The directory with its own `peirce` that contains $dir, or null: a project, or a clone of the framework, whose
 * `peirce` the global one passes its commands to.
 */
function cli_peirce_root(string $dir): ?string
{
    $dir = realpath($dir);
    while (is_string($dir)) {
        if (is_file($dir . '/peirce') && is_file($dir . '/bootstrap.php')) {
            return $dir;
        }
        $parent = dirname($dir);
        $dir = $parent === $dir ? false : $parent;
    }
    return null;
}

/** Whether $dir is $root or below it. */
function cli_inside(string $dir, string $root): bool
{
    $dir = realpath($dir);
    $root = realpath($root);
    return $dir !== false && $root !== false && ($dir === $root || str_starts_with($dir . '/', $root . '/'));
}

/**
 * Runs the project's own `peirce` with the same arguments, in place of this process: signals, exit code and
 * terminal go to it directly.
 *
 * @param list<string> $args
 */
function cli_delegate(string $project, array $args): never
{
    pcntl_exec(PHP_BINARY, ['php-cli', $project . '/peirce', ...$args]); // PHP_BINARY is frankenphp
    throw new RuntimeException("Could not run $project/peirce");
}

/** Peirce's repository on GitHub: where `peirce new` downloads its releases from (D46). */
const CLI_REPOSITORY = 'peirce-php/peirce';

/**
 * `peirce new <name> [--with module,…] [--version X.Y.Z | --local]` (D38, D46). By default the files come from a
 * release on GitHub, the latest or the one of --version: its archive is downloaded and its own `peirce new --local`
 * writes the project, so a project is always made by the code of its version. --local copies from this directory
 * instead: for the framework's own development and tests.
 *
 * @param list<string> $args
 */
function cli_new(array $args, string $root, string $cwd): int
{
    $usage = 'Usage: peirce new <name> [--with module,…] [--version X.Y.Z | --local]' . PHP_EOL;
    $parsed = cli_new_args($args);
    if (is_string($parsed)) {
        fwrite(STDERR, $parsed . PHP_EOL . $usage);
        return 2;
    }
    if (!$parsed['local']) {
        $refusal = cli_new_refusal($root, $cwd, $parsed['name']);
        if ($refusal !== null) {
            fwrite(STDERR, $refusal . PHP_EOL);
            return 1;
        }
        return cli_new_release($parsed, $cwd, config_get('PEIRCE_GITHUB_API', 'https://api.github.com'), config_get('PEIRCE_GITHUB', 'https://github.com'));
    }
    $available = cli_new_available_modules($root);
    $unknown = array_diff($parsed['with'], $available);
    $refusal = $unknown !== []
        ? 'Unknown module: ' . implode(', ', $unknown) . ' (available: ' . implode(', ', $available) . ')'
        : cli_new_refusal($root, $cwd, $parsed['name']);
    if ($refusal !== null) {
        fwrite(STDERR, $refusal . PHP_EOL);
        return 1;
    }
    $modules = config_module_order($parsed['with'], static fn(string $m): array => config_module($root, $m));
    $target = $cwd . '/' . $parsed['name'];
    cli_new_write($target, cli_new_files($root, $parsed['name'], $modules));

    $version = trim((string) file_get_contents($root . '/VERSION'));
    $steps = ['cd ' . $parsed['name']];
    $tailwind = cli_dev_find('tailwindcss', (string) getenv('PATH'));
    if ($tailwind !== null) {
        cli_css($tailwind, $target, $target . '/public/css/style.css'); // the pages link it: without it they fail, tests included
    } else {
        $steps[] = 'tailwindcss -i input.css -o public/css/style.css --minify   # Tailwind was not found in the PATH';
    }
    $steps[] = './peirce dev        # https://localhost:8443, emails on http://localhost:8025';
    if (in_array('auth', $modules, true)) {
        $steps[] = './peirce seed       # with ./peirce dev running, after writing your email as ADMIN_EMAIL in .env';
    }
    $steps[] = 'git init && git add -A && git commit -m "New Peirce project"';
    fwrite(STDOUT, sprintf(
        "Created %s (Peirce %s), modules: %s\n\n%s\n",
        $parsed['name'],
        $version,
        $modules === [] ? 'none' : implode(', ', $modules),
        implode('', array_map(static fn(string $line): string => "  $line\n", $steps)),
    ));
    return 0;
}

/**
 * `peirce new` from a release: the version asked for, or the latest one on GitHub ($api, $github: PEIRCE_GITHUB_API and
 * PEIRCE_GITHUB change them, for the tests); its archive (the tag v<version>), extracted in a temporary directory,
 * must carry that VERSION; then its own peirce writes the project with --local. The temporary directory is removed.
 *
 * @param array{name: string, with: list<string>, version: ?string, local: bool} $parsed
 */
function cli_new_release(array $parsed, string $cwd, string $api, string $github): int
{
    $version = $parsed['version'];
    if ($version === null) {
        $latest = cli_fetch("$api/repos/" . CLI_REPOSITORY . '/releases/latest');
        $tag = $latest === null ? '' : (string) (json_decode($latest, true, flags: JSON_THROW_ON_ERROR)['tag_name'] ?? '');
        if (preg_match('/^v(\d+\.\d+\.\d+)$/D', $tag, $match) !== 1) {
            fwrite(STDERR, 'No release of Peirce found on GitHub. To copy from this clone instead: peirce new ' . $parsed['name'] . ' --local' . PHP_EOL);
            return 1;
        }
        $version = $match[1];
    }
    fwrite(STDOUT, "Downloading Peirce $version from GitHub…\n");
    $archive = cli_fetch("$github/" . CLI_REPOSITORY . "/archive/refs/tags/v$version.tar.gz");
    if ($archive === null) {
        fwrite(STDERR, "There is no Peirce $version on GitHub." . PHP_EOL);
        return 1;
    }
    $temp = sys_get_temp_dir() . '/peirce-release-' . bin2hex(random_bytes(6));
    mkdir($temp, 0700);
    try {
        file_put_contents("$temp/release.tar.gz", $archive);
        if (cli_run(['tar', '-xzf', "$temp/release.tar.gz", '-C', $temp]) !== 0) {
            fwrite(STDERR, "The archive of Peirce $version could not be extracted." . PHP_EOL);
            return 1;
        }
        $dirs = glob("$temp/*", GLOB_ONLYDIR) ?: [];
        $found = count($dirs) === 1 && is_file($dirs[0] . '/VERSION') ? trim((string) file_get_contents($dirs[0] . '/VERSION')) : null;
        if ($found !== $version) {
            fwrite(STDERR, "The archive of the tag v$version is not Peirce $version (VERSION: " . ($found ?? 'missing') . '): not using it.' . PHP_EOL);
            return 1;
        }
        $with = $parsed['with'] === [] ? [] : ['--with', implode(',', $parsed['with'])];
        return cli_run([PHP_BINARY, 'php-cli', $dirs[0] . '/peirce', 'new', $parsed['name'], ...$with, '--local'], null, $cwd);
    } finally {
        cli_run(['rm', '-rf', '--', $temp]);
    }
}

/**
 * The body at $url: https:// (status 200; 404 is null; redirects followed, as GitHub's archives need) or file://
 * (null if the file does not exist). Any other answer throws.
 */
function cli_fetch(string $url): ?string
{
    if (str_starts_with($url, 'file://')) {
        $path = substr($url, 7);
        return is_file($path) ? (string) file_get_contents($path) : null;
    }
    if (!str_starts_with($url, 'https://')) {
        throw new InvalidArgumentException("Only https:// and file:// URLs: $url");
    }
    $body = file_get_contents($url, context: stream_context_create([
        'http' => ['header' => "User-Agent: peirce\r\nAccept: application/vnd.github+json\r\n", 'timeout' => 60, 'ignore_errors' => true],
        'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
    ]));
    $statuses = array_filter(http_get_last_response_headers() ?? [], static fn(string $h): bool => str_starts_with($h, 'HTTP/'));
    $status = (int) (explode(' ', (string) array_last($statuses), 3)[1] ?? 0); // the last response, after redirects
    return match (true) {
        $status === 200 && is_string($body) => $body,
        $status === 404 => null,
        default => throw new RuntimeException("$url answered with status $status"),
    };
}

/**
 * The arguments of `peirce new`: the project's name, the modules of --with (--with=a,b or --with a,b), the release of
 * --version (X.Y.Z) and --local, or an error message.
 *
 * @param list<string> $args
 * @return array{name: string, with: list<string>, version: ?string, local: bool}|string
 */
function cli_new_args(array $args): array|string
{
    $names = [];
    $with = [];
    $version = null;
    $local = false;
    for ($i = 0; $i < count($args); $i++) {
        $arg = $args[$i];
        if ($arg === '--local') {
            $local = true;
            continue;
        }
        if ($arg === '--version' || str_starts_with($arg, '--version=')) {
            $version = $arg === '--version' ? ($args[++$i] ?? '') : substr($arg, 10);
            if (preg_match('/^\d+\.\d+\.\d+$/D', $version) !== 1) {
                return "--version needs a release number like 0.1.0: $version";
            }
            continue;
        }
        if ($arg === '--with') {
            $value = $args[++$i] ?? '';
        } elseif (str_starts_with($arg, '--with=')) {
            $value = substr($arg, 7);
        } elseif (str_starts_with($arg, '-')) {
            return "Unknown option: $arg";
        } else {
            $names[] = $arg;
            continue;
        }
        $modules = array_map(trim(...), explode(',', $value));
        if (in_array('', $modules, true)) {
            return '--with needs a comma-separated list of modules';
        }
        $with = [...$with, ...$modules];
    }
    if (count($names) !== 1) {
        return 'Give exactly one project name';
    }
    if (preg_match('/^[a-z][a-z0-9-]*$/', $names[0]) !== 1) {
        return 'The project name must be lowercase letters, digits and dashes, starting with a letter: ' . $names[0];
    }
    if ($local && $version !== null) {
        return '--local copies this directory: it takes no --version';
    }
    return ['name' => $names[0], 'with' => array_values(array_unique($with)), 'version' => $version, 'local' => $local];
}

/**
 * The modules the framework offers: the directories of modules/ with a manifest.
 *
 * @return list<string>
 */
function cli_new_available_modules(string $root): array
{
    $dirs = glob($root . '/modules/*/module.php');
    $names = array_map(static fn(string $file): string => basename(dirname($file)), $dirs === false ? [] : $dirs);
    sort($names);
    return $names;
}

/**
 * Why `peirce new` must not create $name from $cwd, or null: run from a project, inside a project or inside the
 * framework's directory, or onto something that exists.
 */
function cli_new_refusal(string $root, string $cwd, string $name): ?string
{
    $here = realpath($cwd);
    return match (true) {
        is_file($root . '/peirce.lock') => '`peirce new` runs from the framework, not from a project: use the global peirce (see README.md)',
        $here === false => "Not a directory: $cwd",
        cli_inside($here, $root) => 'Run `peirce new` outside the framework\'s directory',
        cli_peirce_root($here) !== null => 'This directory is inside a Peirce project: run `peirce new` somewhere else',
        file_exists($here . '/' . $name) => "$name already exists",
        default => null,
    };
}

/**
 * Every file of a new project: relative path => content and whether it is a framework file. Nothing is written.
 *
 * @param list<string> $modules in the order of PEIRCE_MODULES
 * @return array<string, array{content: string, framework: bool}>
 */
function cli_new_files(string $root, string $name, array $modules): array
{
    $read = static fn(string $path): string => (string) file_get_contents($root . '/' . $path);
    $files = [];
    foreach (CLI_FRAMEWORK_PATHS as $path) {
        foreach (cli_new_list($root, $path) as $file) {
            $files[$file] = ['content' => $read($file), 'framework' => true];
        }
    }
    $views = array_map(static fn(string $f): string => 'views/' . basename($f), glob($root . '/views/*.php') ?: []);
    $paths = [...CLI_APP_PATHS, ...array_diff($views, CLI_FRAMEWORK_PATHS)];
    foreach ($modules as $module) {
        $paths = [...$paths, "modules/$module", "tests/modules/$module", "tests/fixtures/$module"];
    }
    foreach ($paths as $path) {
        foreach (cli_new_list($root, $path) as $file) {
            $files[$file] = ['content' => $read($file), 'framework' => false];
        }
    }

    $generated = [
        'app.php' => cli_new_app($read('app.php'), $name, $modules),
        'public/robots.txt' => cli_new_robots($read('public/robots.txt'), cli_new_available_modules($root), $modules),
        '.gitignore' => cli_new_gitignore($read('.gitignore')),
        '.env' => cli_env_development(),
        'README.md' => cli_new_readme($name),
    ];
    foreach ($generated as $file => $content) {
        $files[$file] = ['content' => $content, 'framework' => false];
    }
    // The framework's license travels with its code (MIT), under its own name: LICENSE is left to the project.
    $files['PEIRCE-LICENSE'] = ['content' => $read('LICENSE'), 'framework' => true];

    $framework = array_filter($files, static fn(array $f): bool => $f['framework']);
    ksort($framework);
    $files['peirce.lock'] = [
        'content' => json_encode([
            'version' => trim($read('VERSION')),
            'files' => array_map(static fn(array $f): string => hash('sha256', $f['content']), $framework),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        'framework' => false,
    ];
    ksort($files);
    return $files;
}

/**
 * The files under $path (a file or a directory, relative to $root), recursively and sorted; none if it does not exist.
 *
 * @return list<string>
 */
function cli_new_list(string $root, string $path): array
{
    if (is_file($root . '/' . $path)) {
        return [$path];
    }
    if (!is_dir($root . '/' . $path)) {
        return [];
    }
    $files = [];
    foreach (array_diff(scandir($root . '/' . $path), ['.', '..']) as $entry) {
        $files = [...$files, ...cli_new_list($root, $path . '/' . $entry)];
    }
    sort($files);
    return $files;
}

/** The framework's app.php with the project's name and modules: comments and pages stay as they are. */
function cli_new_app(string $app, string $name, array $modules): string
{
    $list = '[' . implode(', ', array_map(static fn(string $m): string => "'$m'", $modules)) . ']';
    $app = preg_replace("/^const PEIRCE_APP = '[^']*';$/m", "const PEIRCE_APP = '$name';", $app, -1, $apps);
    $app = preg_replace('/^const PEIRCE_MODULES = \[[^\]]*\];$/m', "const PEIRCE_MODULES = $list;", (string) $app, -1, $lists);
    if ($apps !== 1 || $lists !== 1) {
        throw new UnexpectedValueException('app.php must define PEIRCE_APP and PEIRCE_MODULES on one line each');
    }
    return $app;
}

/**
 * robots.txt without the rules of the modules the project does not have: a rule whose path starts with
 * a module's name is kept only if the module is in $modules.
 *
 * @param list<string> $available
 * @param list<string> $modules
 */
function cli_new_robots(string $robots, array $available, array $modules): string
{
    $lines = array_filter(explode("\n", $robots), static function (string $line) use ($available, $modules): bool {
        if (preg_match('#^(?:Allow|Disallow):\s*/([a-z0-9-]+)#i', $line, $match) !== 1) {
            return true;
        }
        return !in_array($match[1], $available, true) || in_array($match[1], $modules, true);
    });
    return implode("\n", $lines);
}

/** The framework's .gitignore up to CLI_GITIGNORE_MARKER: the lines every project needs. */
function cli_new_gitignore(string $gitignore): string
{
    $end = strpos($gitignore, CLI_GITIGNORE_MARKER);
    if ($end === false) {
        throw new UnexpectedValueException('.gitignore has no line starting with ' . CLI_GITIGNORE_MARKER);
    }
    return rtrim(substr($gitignore, 0, $end)) . "\n";
}

/** A short README for the new project. */
function cli_new_readme(string $name): string
{
    return <<<MD
        # $name

        A Peirce application: FrankenPHP, SQLite, Tailwind 4, htmx 4.

        ## Development

        Requirements: FrankenPHP, the Tailwind CSS standalone CLI (v4) and, for emails, Mailpit.

        ```sh
        ./peirce dev     # https://localhost:8443, emails on http://localhost:8025; Ctrl+C stops everything
        ./peirce test
        ./peirce help
        ```

        `app.php` says what the application is: name, modules, pages. Configuration that changes between deploys is in
        environment variables. Framework files (listed in `peirce.lock`) are not edited by hand.

        MD;
}

/**
 * Builds public/css/style.css of the project in $target with the Tailwind CLI. Throws with Tailwind's output if it fails.
 */
function cli_css(string $tailwind, string $root, string $output): void
{
    $process = proc_open(
        [$tailwind, '-i', $root . '/input.css', '-o', $output, '--minify'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException("Tailwind could not build public/css/style.css:\n$output");
    }
}

/**
 * Writes the files of a new project into $target, which must not exist. `peirce` is made executable.
 *
 * @param array<string, array{content: string, framework: bool}> $files
 */
function cli_new_write(string $target, array $files): void
{
    if (file_exists($target)) {
        throw new RuntimeException("$target already exists");
    }
    foreach ($files as $path => $file) {
        $dir = dirname($target . '/' . $path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($target . '/' . $path, $file['content']);
    }
    chmod($target . '/peirce', 0755);
    chmod($target . '/.githooks/pre-push', 0755);
}

