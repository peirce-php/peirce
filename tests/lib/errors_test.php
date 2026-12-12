<?php

declare(strict_types=1);

return [
    'warnings become ErrorException' => static function (): void {
        $e = test_assert_throws(ErrorException::class, static fn() => errors_handle_error(E_WARNING, 'careful', __FILE__, 1));
        test_assert_same(E_WARNING, $e->getSeverity());
    },

    'the @ operator is still respected' => static function (): void {
        test_assert_same(false, @file_get_contents('/path/that/does/not/exist'));
    },

    'errors_page is generic and inside the layout' => static function (): void {
        $page = errors_page();
        test_assert_contains('<!DOCTYPE html>', $page);
        test_assert_contains('Something went wrong', $page);
    },

    'errors_page renders another view, alone when a fragment is asked' => static function (): void {
        test_assert_contains('<h1>Forbidden</h1>', errors_page('403.php'));
        test_assert_contains('<!DOCTYPE html>', errors_page('403.php'));
        $fragment = errors_page('403.php', fragment: true);
        test_assert_true(str_starts_with($fragment, '<h1>Forbidden</h1>'), $fragment);
        test_assert_true(!str_contains($fragment, '<title>'), 'no layout');
    },

    'from the CLI an uncaught exception is logged, printed to stderr and exits with 1' => static function (): void {
        $run = test_php('require "bootstrap.php"; throw new RuntimeException("broken");');
        test_assert_same(1, $run['code']);
        test_assert_same('', $run['stdout']);
        test_assert_contains('"msg":"broken"', $run['stderr']);
        test_assert_contains('Error: broken', $run['stderr']);
    },
];
