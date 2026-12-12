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
        'help', '--help', '-h' => cli_help(),
        default => cli_unknown($command),
    };
}

function cli_help(): int
{
    fwrite(STDOUT, <<<TXT
        Usage: peirce <command> [arguments]

        Commands:
          migrate        apply the pending database migrations (database: DB_PATH)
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
