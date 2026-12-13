<?php

declare(strict_types=1);

/*
 * Manifest of the auth module (D38): what it needs and how its tests run. Read by `peirce new` and `peirce test`,
 * never by requests.
 */

return [
    'requires' => [],
    // Breached passwords come from a fixture in the tests, not from the network.
    'test_env' => ['AUTH_PWNED_URL' => 'file://' . dirname(__DIR__, 2) . '/tests/fixtures/auth/pwned/{prefix}.txt'],
];
