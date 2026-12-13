<?php

declare(strict_types=1);

/*
 * Dashboard module (D30): the reserved area, with its own layout. It depends on auth (D18).
 * Other modules plug in with a page at /<module>/dashboard; the dashboard finds them in PEIRCE_MODULES,
 * the same list that gives the routes (D29).
 */

/** The dashboard's layout: a page of the reserved area assigns it to $g_layout. */
const DASHBOARD_LAYOUT = __DIR__ . '/views/_layout.php';

/** Modules that are not sections of the dashboard: the ones it is built on. */
const DASHBOARD_EXCLUDED_MODULES = ['auth', 'dashboard'];

/**
 * The sections of the dashboard: every module in $modules (PEIRCE_MODULES) except auth and the dashboard itself,
 * in the same order, each with its page /<module>/dashboard. current is true when $route is inside that section.
 *
 * @param list<string> $modules
 * @return list<array{label: string, url: string, current: bool}>
 */
function dashboard_links(array $modules, string $route): array
{
    return array_values(array_map(
        static fn(string $module): array => [
            'label' => ucfirst(str_replace('-', ' ', $module)),
            'url' => "/$module/dashboard",
            'current' => $route === "/$module/dashboard" || str_starts_with($route, "/$module/dashboard/"),
        ],
        array_diff($modules, DASHBOARD_EXCLUDED_MODULES),
    ));
}

/**
 * Id of the logged-in user; an anonymous visitor is sent to the login page, which brings them back to $route.
 * Put it at the top of every page of the reserved area, then check the permissions the page needs with auth_can().
 */
function dashboard_require(array $session, string $route): int
{
    return auth_require($session, '/auth/login?next=' . rawurlencode($route));
}
