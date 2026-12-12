<?php

declare(strict_types=1);

return [
    'log_exception_context reports class, file, line and cause' => static function (): void {
        $previous = new LogicException('cause');
        $line = __LINE__ + 1;
        $context = log_exception_context(new RuntimeException('effect', 0, $previous));
        test_assert_same(RuntimeException::class, $context['exception']);
        test_assert_same(__FILE__, $context['file']);
        test_assert_same($line, $context['line']);
        test_assert_same(LogicException::class, $context['previous']['exception']);
        test_assert_same('cause', $context['previous']['message']);
    },

    'log_info, log_warning and log_error write JSON to stderr' => static function (): void {
        $run = test_php('require "bootstrap.php"; log_info("one", ["k" => 1]); log_warning("two"); log_error("three");');
        test_assert_same('', $run['stdout']);
        $lines = array_map(static fn(string $l): array => json_decode($l, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($run['stderr'])));
        test_assert_same(['info', 'warn', 'error'], array_column($lines, 'level'));
        test_assert_same(['one', 'two', 'three'], array_column($lines, 'msg'));
        test_assert_same(1, $lines[0]['k']);
    },
];
