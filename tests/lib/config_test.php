<?php

declare(strict_types=1);

$unset = static function (string $name): void {
    putenv($name);
    unset($_SERVER[$name]);
};

return [
    'config_get reads the process environment' => static function () use ($unset): void {
        putenv('PEIRCE_TEST_VAR=from-process');
        test_assert_same('from-process', config_get('PEIRCE_TEST_VAR'));
        $unset('PEIRCE_TEST_VAR');
    },

    'config_get prefers $_SERVER (the Caddyfile env directive)' => static function () use ($unset): void {
        putenv('PEIRCE_TEST_VAR=from-process');
        $_SERVER['PEIRCE_TEST_VAR'] = 'from-server';
        test_assert_same('from-server', config_get('PEIRCE_TEST_VAR'));
        $unset('PEIRCE_TEST_VAR');
    },

    'config_get uses the default when the variable is missing or empty' => static function () use ($unset): void {
        test_assert_same('default', config_get('PEIRCE_TEST_MISSING', 'default'));
        putenv('PEIRCE_TEST_VAR=');
        test_assert_same('default', config_get('PEIRCE_TEST_VAR', 'default'));
        $unset('PEIRCE_TEST_VAR');
    },

    'config_get throws with no value and no default' => static function (): void {
        $e = test_assert_throws(RuntimeException::class, static fn() => config_get('PEIRCE_TEST_MISSING'));
        test_assert_contains('PEIRCE_TEST_MISSING', $e->getMessage());
    },

    'config_root is the directory of bootstrap.php' => static function (): void {
        test_assert_true(is_file(config_root() . '/bootstrap.php'));
    },
];
