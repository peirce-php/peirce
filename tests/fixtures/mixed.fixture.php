<?php

declare(strict_types=1);

return [
    'passes' => static function (): void {
        test_assert_true(true);
    },
    'fails' => static function (): void {
        test_assert_same('expected', 'actual', 'comparison');
    },
    'errors' => static function (): void {
        throw new RuntimeException('boom');
    },
];
