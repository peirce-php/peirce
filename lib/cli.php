<?php

declare(strict_types=1);

/*
 * Project CLI (D10). Each command is a `cli_<command>` function that receives the arguments
 * and the project root, writes to stdout/stderr and returns the exit code.
 */

/**
 * Dispatches the command. $argv is PHP's: $argv[0] is the script name.
 *
 * @param list<string> $argv
 */
function cli_main(array $argv, string $root): int
{
    $command = $argv[1] ?? 'help';
    $args = array_slice($argv, 2);

    return match ($command) {
        'test' => cli_test($args, $root),
        'migrate' => cli_migrate($root),
        'seed' => cli_seed($root),
        'dev' => cli_dev($root),
        'help', '--help', '-h' => cli_help(),
        default => cli_unknown($command),
    };
}

function cli_help(): int
{
    fwrite(STDOUT, <<<TXT
        Usage: peirce <command> [arguments]

        Commands:
          dev            development environment: FrankenPHP, Tailwind in watch mode and Mailpit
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
 *
 * @param list<string> $args
 */
function cli_test(array $args, string $root): int
{
    $paths = $args === [] ? [$root . '/tests'] : $args;
    $results = $paths |> test_files(...) |> test_run(...);
    $exitCode = test_exit_code($results);
    fwrite($exitCode === 0 ? STDOUT : STDERR, test_report($results, $root));
    return $exitCode;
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
 * MAIL_URL, MAIL_FROM, APP_URL and APP_ENV are set only if the environment does not already have them.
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
    $extra = [];
    if (($env['MAIL_URL'] ?? '') === '') {
        $extra['MAIL_URL'] = $binaries['mailpit'] !== null ? 'smtp://localhost:1025' : 'log://';
    }
    if (($env['MAIL_FROM'] ?? '') === '') {
        $extra['MAIL_FROM'] = 'noreply@peirce.test';
    }
    if (($env['APP_URL'] ?? '') === '') {
        $extra['APP_URL'] = 'https://localhost:8443';
    }
    if (($env['APP_ENV'] ?? '') === '') {
        $extra['APP_ENV'] = 'development';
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
