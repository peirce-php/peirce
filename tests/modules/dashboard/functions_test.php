<?php

declare(strict_types=1);

$policy = ['admin' => true, 'editor' => ['blog.dashboard'], 'user' => []];

/**
 * Runs dashboard_require() in a separate process, on a migrated temporary database with one user of $role
 * (disabled if $disabled), logged in unless $role is null. Returns the HTTP status, the output and where it redirects.
 */
$require = static function (?string $role, ?string $permission, bool $disabled = false): array {
    $db = tempnam(sys_get_temp_dir(), 'peirce-test-db-');
    try {
        $result = test_php(
            'require "bootstrap.php"; require "lib/migrate.php";'
            . ' register_shutdown_function(static function (): void { fwrite(STDERR, "status=" . (http_response_code() ?: 200)); });'
            . ' $pdo = db_connect(' . var_export($db, true) . ');'
            . ' migrate_run($pdo, migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)));'
            . ' db_run("INSERT INTO users (email, password_hash, role, disabled_at, created_at, updated_at) VALUES (?, ?, ?, ?, 1, 1)",'
            . ' ["ada@example.com", "x", ' . var_export($role ?? 'user', true) . ', ' . ($disabled ? '1' : 'null') . '], $pdo);'
            . ' $session = sess_load(null, time(), $pdo);'
            . ($role === null ? '' : ' sess_set($session, AUTH_SESSION_KEY, 1);')
            . ' $user = dashboard_require($session, "/blog/dashboard", ' . var_export($permission, true) . ', $pdo);'
            . ' echo "page ran for " . $user["email"];',
        );
    } finally {
        unlink($db);
    }
    preg_match('/status=(\d+)/', $result['stderr'], $status);
    return ['status' => (int) ($status[1] ?? 0), 'stdout' => $result['stdout'], 'stderr' => $result['stderr']];
};

return [
    'dashboard_permission is <module>.dashboard' => static function (): void {
        test_assert_same('blog.dashboard', dashboard_permission('blog'));
    },

    'dashboard_links lists the modules after auth and the dashboard, in order' => static function () use ($policy): void {
        test_assert_same([
            ['label' => 'Blog', 'url' => '/blog/dashboard', 'current' => false],
            ['label' => 'Photo gallery', 'url' => '/photo-gallery/dashboard', 'current' => false],
        ], dashboard_links(['auth', 'dashboard', 'blog', 'photo-gallery'], '/dashboard', $policy, 'admin'));
    },

    'dashboard_links shows only the sections the role may open' => static function () use ($policy): void {
        $labels = static fn(?string $role): array => array_column(dashboard_links(['auth', 'dashboard', 'blog', 'shop'], '/dashboard', $policy, $role), 'label');
        test_assert_same(['Blog', 'Shop'], $labels('admin'));
        test_assert_same(['Blog'], $labels('editor'));
        test_assert_same([], $labels('user'));
        test_assert_same([], $labels(null));
        test_assert_same([], $labels('unknown'));
    },

    'dashboard_links is empty with only auth and the dashboard' => static function () use ($policy): void {
        test_assert_same([], dashboard_links(['auth', 'dashboard'], '/dashboard', $policy, 'admin'));
    },

    'dashboard_links marks the current section, its subpages included' => static function () use ($policy): void {
        $current = static fn(string $route): array => array_column(dashboard_links(['auth', 'dashboard', 'blog', 'shop'], $route, $policy, 'admin'), 'current', 'label');
        test_assert_same(['Blog' => true, 'Shop' => false], $current('/blog/dashboard'));
        test_assert_same(['Blog' => true, 'Shop' => false], $current('/blog/dashboard/posts/3'));
        test_assert_same(['Blog' => false, 'Shop' => false], $current('/blog'), 'the public blog is not a section');
        test_assert_same(['Blog' => false, 'Shop' => false], $current('/blog/dashboardx'));
    },

    'dashboard_require sends an anonymous visitor to the login' => static function () use ($require): void {
        $result = $require(null, null);
        test_assert_same(303, $result['status']);
        test_assert_same('', $result['stdout']);
    },

    'dashboard_require sends a disabled account to the login' => static function () use ($require): void {
        test_assert_same(303, $require('admin', null, disabled: true)['status']);
    },

    'dashboard_require without a permission lets every logged-in user in' => static function () use ($require): void {
        $result = $require('user', null);
        test_assert_same(200, $result['status']);
        test_assert_same('page ran for ada@example.com', $result['stdout']);
    },

    'dashboard_require with a permission: 403 for a basic user, the admin goes on' => static function () use ($require): void {
        $denied = $require('user', 'blog.dashboard');
        test_assert_same(403, $denied['status']);
        test_assert_true(!str_contains($denied['stdout'], 'page ran'), 'the page stops');
        test_assert_contains('"event":"authz.denied"', $denied['stderr']);
        test_assert_contains('"user":1', $denied['stderr']);
        test_assert_same('page ran for ada@example.com', $require('admin', 'blog.dashboard')['stdout']);
    },
];
