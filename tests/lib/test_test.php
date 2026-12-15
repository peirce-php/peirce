<?php

declare(strict_types=1);

$fixtures = dirname(__DIR__) . '/fixtures';

return [
    'test_assert_same accepts identical values' => static function (): void {
        test_assert_same([1, 'a'], [1, 'a']);
    },

    'test_assert_same tells types apart (=== not ==)' => static function (): void {
        $e = test_assert_throws(AssertionError::class, static fn() => test_assert_same(1, '1'));
        test_assert_same("expected 1, got '1'", $e->getMessage());
    },

    'test_assert_same prepends the message' => static function (): void {
        $e = test_assert_throws(AssertionError::class, static fn() => test_assert_same(true, false, 'flag'));
        test_assert_same('flag: expected true, got false', $e->getMessage());
    },

    'test_assert_true fails on false' => static function (): void {
        test_assert_true(true);
        test_assert_throws(AssertionError::class, static fn() => test_assert_true(false));
    },

    'test_assert_contains looks for a substring' => static function (): void {
        test_assert_contains('ell', 'hello');
        $e = test_assert_throws(AssertionError::class, static fn() => test_assert_contains('x', 'hello'));
        test_assert_same("'x' not found in 'hello'", $e->getMessage());
    },

    'test_assert_throws returns the expected exception, subclasses included' => static function (): void {
        $e = test_assert_throws(LogicException::class, static fn() => throw new InvalidArgumentException('no'));
        test_assert_same(InvalidArgumentException::class, $e::class);
    },

    'test_assert_throws fails with no exception or the wrong class' => static function (): void {
        $none = test_assert_throws(AssertionError::class, static fn() => test_assert_throws(RuntimeException::class, static fn() => null));
        test_assert_contains('nothing was thrown', $none->getMessage());

        $wrong = test_assert_throws(AssertionError::class, static fn() => test_assert_throws(RuntimeException::class, static fn() => throw new LogicException('x')));
        test_assert_contains('got LogicException: x', $wrong->getMessage());
    },

    'test_export writes arrays on one line' => static function (): void {
        test_assert_same("array ( 0 => 'a', )", test_export(['a']));
    },

    'test_files finds only *_test.php, recursively and sorted' => static function (): void {
        $files = test_files([dirname(__DIR__)]);
        test_assert_true(in_array(__FILE__, $files, true), 'finds this file');
        test_assert_true(array_all($files, static fn(string $f): bool => str_ends_with($f, '_test.php')), 'only *_test.php');
        $sorted = $files;
        sort($sorted);
        test_assert_same($sorted, $files);
    },

    'test_files uses an explicit file even without the _test.php suffix' => static function () use ($fixtures): void {
        test_assert_same([$fixtures . '/passing.fixture.php'], test_files([$fixtures . '/passing.fixture.php']));
    },

    'test_files rejects a path that does not exist' => static function () use ($fixtures): void {
        test_assert_throws(InvalidArgumentException::class, static fn() => test_files([$fixtures . '/missing']));
    },

    'test_load rejects a file that does not return an array of closures' => static function () use ($fixtures): void {
        test_assert_throws(UnexpectedValueException::class, static fn() => test_load($fixtures . '/invalid.fixture.php'));
    },

    'test_run_case classifies pass, fail and error' => static function (): void {
        test_assert_same('pass', test_run_case(static fn() => null)['status']);
        test_assert_same('fail', test_run_case(static fn() => test_assert_true(false))['status']);
        $error = test_run_case(static fn() => throw new RuntimeException('boom'));
        test_assert_same('error', $error['status']);
        test_assert_same('RuntimeException: boom', $error['message']);
    },

    'test_run_case points at the line of the test, not of the library' => static function (): void {
        $line = __LINE__ + 1;
        $result = test_run_case(static fn() => test_assert_true(false));
        test_assert_same(__FILE__ . ':' . $line, $result['where']);
    },

    'test_run runs every case and reports invalid files' => static function () use ($fixtures): void {
        $results = test_run([$fixtures . '/mixed.fixture.php', $fixtures . '/invalid.fixture.php']);
        test_assert_same(['pass', 'fail', 'error', 'error'], array_column($results, 'status'));
        test_assert_same('(loading the file)', $results[3]['name']);
    },

    'test_run_parallel runs each file in its own process and keeps the order of the files' => static function () use ($fixtures): void {
        $ended = [];
        $results = test_run_parallel(
            [$fixtures . '/mixed.fixture.php', $fixtures . '/passing.fixture.php', $fixtures . '/logs.fixture.php', $fixtures . '/dies.fixture.php'],
            config_root() . '/peirce',
            3,
            static function (string $file, array $results, float $seconds) use (&$ended): void {
                $ended[basename($file)] = count($results);
            },
        );
        test_assert_same(['pass', 'fail', 'error', 'pass', 'fail', 'error'], array_column($results, 'status'));
        ksort($ended);
        test_assert_same(['dies.fixture.php' => 1, 'logs.fixture.php' => 1, 'mixed.fixture.php' => 3, 'passing.fixture.php' => 1], $ended, 'one call per file');
        test_assert_same('a log line of the failing file', $results[4]['output'], 'the output of a failing file is kept');
        test_assert_true(!isset($results[3]['output']), 'not for a passing one');
        test_assert_same('(the test process)', $results[5]['name']);
        test_assert_contains('dying before any test', $results[5]['output']);
    },

    'test_report shows the output of a failing file and the time' => static function (): void {
        $report = test_report([['file' => 'a_test.php', 'name' => 'x', 'status' => 'fail', 'message' => 'm', 'where' => '', 'output' => "one\ntwo"]], '', 1.5);
        test_assert_contains("output of the file (last lines):\n        one\n        two", $report);
        test_assert_contains('1 tests: 0 passed, 1 failed, 0 errors in 1.5 s', $report);
    },

    'test_report shows failures and the summary, with relative paths' => static function () use ($fixtures): void {
        $report = test_report(test_run([$fixtures . '/mixed.fixture.php']), dirname($fixtures));
        test_assert_contains('FAIL  fixtures/mixed.fixture.php › fails', $report);
        test_assert_contains("comparison: expected 'expected', got 'actual'", $report);
        test_assert_contains('ERROR  fixtures/mixed.fixture.php › errors', $report);
        test_assert_contains('3 tests: 1 passed, 1 failed, 1 errors', $report);
        test_assert_true(!str_contains($report, '› passes'), 'passing tests are not listed');
    },

    'test_exit_code is 0 only if every test passes and there is at least one' => static function (): void {
        $pass = ['file' => 'f.php', 'name' => 'a', 'status' => 'pass', 'message' => '', 'where' => ''];
        $fail = ['file' => 'f.php', 'name' => 'b', 'status' => 'fail', 'message' => 'x', 'where' => 'f.php:1'];
        $error = ['file' => 'f.php', 'name' => 'c', 'status' => 'error', 'message' => 'x', 'where' => 'f.php:1'];
        test_assert_same(0, test_exit_code([$pass]));
        test_assert_same(1, test_exit_code([$pass, $fail]));
        test_assert_same(1, test_exit_code([$error]));
        test_assert_same(1, test_exit_code([]));
    },
];
