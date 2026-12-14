<?php

declare(strict_types=1);

/*
 * Pages of the auth module (D28). The front controller sends every request under /auth here;
 * each path is matched exactly, anything else is a 404. Pages share the front controller's scope ($g_*).
 */

$g_page = match ($g_route) {
    '/auth/login' => 'login.php',
    '/auth/logout' => 'logout.php',
    '/auth/register' => 'register.php',
    '/auth/password-reset' => 'password-reset.php',
    '/auth/password' => 'password.php',
    '/auth/verify' => 'verify.php',
    '/auth/confirm' => 'confirm.php',
    default => null,
};

if ($g_page === null) {
    http_response_code(404);
    require $g_viewDir . '404.php';
} else {
    require __DIR__ . '/views/' . $g_page;
}
