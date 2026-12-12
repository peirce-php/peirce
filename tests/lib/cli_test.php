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
];
