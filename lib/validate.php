<?php

declare(strict_types=1);

/*
 * Input validation: pure functions, no exceptions. Bad input is not a bug: it gives messages to show next to the fields.
 *
 * A rule is a callable (string $value): ?string that returns an error message or null.
 * Every rule except validate_required() accepts the empty string, so a field is optional unless it is required.
 * Rules with parameters are bound with partial application: validate_length(?, min: 15, max: 1024).
 */

/**
 * Validates $input (usually $_POST) against $rules (field => list of rules), in order.
 * Returns the first error of each field that has one: an empty array means the input is valid.
 * A value that is not a string (e.g. an array sent as name[]) or not valid UTF-8 is always an error.
 *
 * @param array<string, mixed> $input
 * @param array<string, list<callable(string): ?string>> $rules
 * @return array<string, string> field => message
 */
function validate_input(array $input, array $rules): array
{
    $errors = [];
    foreach ($rules as $field => $fieldRules) {
        $value = $input[$field] ?? '';
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
            $errors[$field] = 'This value is not valid.';
            continue;
        }
        foreach ($fieldRules as $rule) {
            $error = $rule($value);
            if ($error !== null) {
                $errors[$field] = $error;
                break;
            }
        }
    }
    return $errors;
}

/**
 * A field of $input as a string: '' if it is missing or not a string. Use it to read the values after validating,
 * so a malicious array never reaches a function that expects a string.
 *
 * @param array<string, mixed> $input
 */
function validate_string(array $input, string $field): string
{
    $value = $input[$field] ?? '';
    return is_string($value) ? $value : '';
}

/** The value must contain something other than whitespace. */
function validate_required(string $value): ?string
{
    return trim($value) === '' ? 'This field is required.' : null;
}

/** An email address (filter_var's FILTER_VALIDATE_EMAIL), at most 254 characters. */
function validate_email(string $value): ?string
{
    if ($value === '') {
        return null;
    }
    return strlen($value) <= 254 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false
        ? null
        : 'Enter a valid email address.';
}

/** Between $min and $max characters (not bytes). */
function validate_length(string $value, int $min = 0, ?int $max = null): ?string
{
    if ($value === '') {
        return null;
    }
    $length = mb_strlen($value, 'UTF-8');
    return match (true) {
        $length < $min => "Use at least $min characters.",
        $max !== null && $length > $max => "Use at most $max characters.",
        default => null,
    };
}

/** A whole number in decimal notation, optionally between $min and $max. */
function validate_integer(string $value, ?int $min = null, ?int $max = null): ?string
{
    if ($value === '') {
        return null;
    }
    $number = filter_var($value, FILTER_VALIDATE_INT);
    return match (true) {
        $number === false || preg_match('/^-?\d+$/', $value) !== 1 => 'Enter a whole number.',
        $min !== null && $number < $min => "Enter a number of at least $min.",
        $max !== null && $number > $max => "Enter a number of at most $max.",
        default => null,
    };
}

/**
 * One of the allowed values (compared as strings, exactly).
 *
 * @param list<string> $allowed
 */
function validate_in(string $value, array $allowed): ?string
{
    if ($value === '') {
        return null;
    }
    return in_array($value, $allowed, true) ? null : 'Choose one of the options.';
}

/**
 * Matches $pattern (a full PCRE pattern, anchor it with ^ and $). $message says what is expected.
 * Add the u modifier when the pattern deals with non-ASCII characters.
 */
function validate_pattern(string $value, string $pattern, string $message = 'This value has the wrong format.'): ?string
{
    if ($value === '') {
        return null;
    }
    return preg_match($pattern, $value) === 1 ? null : $message;
}
