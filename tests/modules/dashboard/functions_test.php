<?php

declare(strict_types=1);

return [
    'dashboard_links lists every module except auth and the dashboard, in order' => static function (): void {
        test_assert_same([
            ['label' => 'Blog', 'url' => '/blog/dashboard', 'current' => false],
            ['label' => 'Photo gallery', 'url' => '/photo-gallery/dashboard', 'current' => false],
        ], dashboard_links(['auth', 'dashboard', 'blog', 'photo-gallery'], '/dashboard'));
    },

    'dashboard_links is empty with only auth and the dashboard' => static function (): void {
        test_assert_same([], dashboard_links(['auth', 'dashboard'], '/dashboard'));
        test_assert_same([], dashboard_links(PEIRCE_MODULES, '/dashboard'));
    },

    'dashboard_links marks the current section, its subpages included' => static function (): void {
        $current = static fn(string $route): array => array_column(dashboard_links(['auth', 'dashboard', 'blog', 'shop'], $route), 'current', 'label');
        test_assert_same(['Blog' => true, 'Shop' => false], $current('/blog/dashboard'));
        test_assert_same(['Blog' => true, 'Shop' => false], $current('/blog/dashboard/posts/3'));
        test_assert_same(['Blog' => false, 'Shop' => false], $current('/blog'), 'the public blog is not a section');
        test_assert_same(['Blog' => false, 'Shop' => false], $current('/blog/dashboardx'));
    },

    'dashboard_require redirects an anonymous visitor to the login, coming back afterwards' => static function (): void {
        $result = test_php(
            'require "bootstrap.php";'
            . ' register_shutdown_function(static function (): void { fwrite(STDERR, "status=" . http_response_code()); });'
            . ' $session = sess_load(null, time(), db_connect(":memory:"));'
            . ' dashboard_require($session, "/dashboard"); echo "page ran";',
        );
        test_assert_same('', $result['stdout']);
        test_assert_contains('status=303', $result['stderr']);
    },
];
