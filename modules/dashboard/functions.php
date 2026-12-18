<?php

declare(strict_types=1);

/*
 * Dashboard module (D30): the reserved area, with its own layout. It depends on auth (D18).
 * Other modules plug in with a page at /<module>/dashboard; the dashboard finds them in PEIRCE_MODULES,
 * the same list that gives the routes (D29), and shows each to the roles with its permission (D32).
 */

/** The dashboard's layout: a page of the reserved area assigns it to $g_layout. */
const DASHBOARD_LAYOUT = __DIR__ . '/views/_layout.php';

/** Modules that are not sections of the dashboard: the ones it is built on. */
const DASHBOARD_EXCLUDED_MODULES = ['auth', 'dashboard'];

/** Permission a role needs for the dashboard section of $module (D32), e.g. "blog.dashboard". */
function dashboard_permission(string $module): string
{
    return "$module.dashboard";
}

/**
 * The sections of the dashboard that $role may open: every module in $modules (PEIRCE_MODULES) except auth and the
 * dashboard itself, in the same order, whose permission (dashboard_permission()) $policy gives to $role.
 * Each has its page /<module>/dashboard; current is true when $route is inside that section.
 *
 * @param list<string> $modules
 * @param array<string, true|list<string>> $policy
 * @return list<array{label: string, url: string, current: bool}>
 */
function dashboard_links(array $modules, string $route, array $policy, ?string $role): array
{
    $sections = array_filter(
        array_diff($modules, DASHBOARD_EXCLUDED_MODULES),
        static fn(string $module): bool => auth_can($policy, $role, dashboard_permission($module)),
    );
    return array_values(array_map(
        static fn(string $module): array => [
            'label' => ucfirst(str_replace('-', ' ', $module)),
            'url' => "/$module/dashboard",
            'current' => $route === "/$module/dashboard" || str_starts_with($route, "/$module/dashboard/"),
        ],
        $sections,
    ));
}

/**
 * The logged-in user (id, email, role), read from the database. Put it at the top of every page of the reserved area:
 * - an anonymous visitor, or an account disabled or deleted since the login, is sent to the login page,
 *   which brings them back to $route;
 * - with $permission, a role without it (AUTH_POLICY) gets 403. A module's section passes
 *   dashboard_permission('<module>'); pages for every logged-in user (the profile) pass nothing.
 *
 * @return array{id: int, email: string, role: ?string, second_factor: ?string}
 */
function dashboard_require(array $session, string $route, ?string $permission = null, ?PDO $pdo = null): array
{
    $user = auth_user($session, $pdo);
    if ($user === null) {
        http_redirect('/auth/login?next=' . rawurlencode($route));
    }
    if ($permission !== null && !auth_can(AUTH_POLICY, $user['role'], $permission)) {
        auth_deny($user['id']);
    }
    return $user;
}
