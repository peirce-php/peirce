<?php

declare(strict_types=1);

$rules = [
    'email' => [validate_required(...), validate_email(...)],
    'password' => [validate_required(...), validate_length(?, min: 15, max: 1024)],
    'nickname' => [validate_length(?, max: 20)],
];

return [
    'valid input gives no errors' => static function () use ($rules): void {
        test_assert_same([], validate_input(
            ['email' => 'ada@example.com', 'password' => 'correct horse battery staple', 'nickname' => ''],
            $rules,
        ));
    },

    'each field gets its first error, in rule order' => static function () use ($rules): void {
        test_assert_same(
            ['email' => 'This field is required.', 'password' => 'Use at least 15 characters.', 'nickname' => 'Use at most 20 characters.'],
            validate_input(['email' => '   ', 'password' => 'short', 'nickname' => str_repeat('n', 21)], $rules),
        );
    },

    'a missing field counts as empty' => static function () use ($rules): void {
        test_assert_same(
            ['email' => 'This field is required.', 'password' => 'This field is required.'],
            validate_input([], $rules),
        );
    },

    'arrays and invalid UTF-8 are rejected before the rules' => static function (): void {
        $rules = ['a' => [], 'b' => []];
        test_assert_same(
            ['a' => 'This value is not valid.', 'b' => 'This value is not valid.'],
            validate_input(['a' => ['x'], 'b' => "\xC3\x28"], $rules),
        );
    },

    'validate_string never returns anything but a string' => static function (): void {
        $input = ['name' => 'Ada', 'list' => ['x'], 'number' => 7];
        test_assert_same('Ada', validate_string($input, 'name'));
        test_assert_same('', validate_string($input, 'list'));
        test_assert_same('', validate_string($input, 'number'));
        test_assert_same('', validate_string($input, 'missing'));
    },

    'rules other than required accept the empty string' => static function (): void {
        foreach ([
            validate_email(...),
            validate_length(?, min: 5),
            validate_integer(?, min: 1),
            validate_in(?, ['a']),
            validate_pattern(?, '/^x$/'),
        ] as $rule) {
            test_assert_same(null, $rule(''));
        }
    },

    'validate_email' => static function (): void {
        test_assert_same(null, validate_email('ada@example.com'));
        foreach (['ada', 'ada@', '@example.com', 'ada@example.com ', "ada@example.com\n"] as $bad) {
            test_assert_same('Enter a valid email address.', validate_email($bad), test_export($bad));
        }
        test_assert_same('Enter a valid email address.', validate_email(str_repeat('a', 64) . '@' . str_repeat('b', 186) . '.com'), 'over 254');
    },

    'validate_length counts characters, not bytes' => static function (): void {
        test_assert_same(null, validate_length('àèìòù', min: 5, max: 5));
        test_assert_same('Use at least 6 characters.', validate_length('àèìòù', min: 6));
    },

    'validate_integer accepts only plain whole numbers in range' => static function (): void {
        test_assert_same(null, validate_integer('42'));
        test_assert_same(null, validate_integer('-3', min: -5));
        foreach (['4.2', '1e3', ' 4', '0x1A', '+4', 'four', '99999999999999999999'] as $bad) {
            test_assert_same('Enter a whole number.', validate_integer($bad), test_export($bad));
        }
        test_assert_same('Enter a number of at least 1.', validate_integer('0', min: 1));
        test_assert_same('Enter a number of at most 10.', validate_integer('11', max: 10));
    },

    'validate_in compares exactly' => static function (): void {
        test_assert_same(null, validate_in('draft', ['draft', 'published']));
        test_assert_same('Choose one of the options.', validate_in('Draft', ['draft', 'published']));
    },

    'validate_pattern uses the given message' => static function (): void {
        $slug = validate_pattern(?, '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'Use lowercase letters, digits and dashes.');
        test_assert_same(null, $slug('hello-world'));
        test_assert_same('Use lowercase letters, digits and dashes.', $slug('Hello World'));
        test_assert_same('This value has the wrong format.', validate_pattern('x', '/^y$/'));
    },
];
