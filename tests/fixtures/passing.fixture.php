<?php

declare(strict_types=1);

return [
    'passes' => static function (): void {
        test_assert_same(1, 1);
    },
];
