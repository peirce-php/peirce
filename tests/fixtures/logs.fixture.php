<?php

declare(strict_types=1);

return [
    'logs, then fails' => static function (): void {
        fwrite(STDERR, "a log line of the failing file\n");
        test_assert_true(false);
    },
];
