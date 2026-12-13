<?php

declare(strict_types=1);

/*
 * Pages of the dashboard module (D30). The front controller sends every request under /dashboard here.
 * The sections of other modules live under their own prefix (/blog/dashboard): they are not routed here.
 */

$g_page = match ($g_route) {
    '/dashboard' => 'home.php',
    '/dashboard/profile' => 'profile.php',
    default => null,
};

if ($g_page === null) {
    http_response_code(404);
    require $g_viewDir . '404.php';
} else {
    require __DIR__ . '/views/' . $g_page;
}
