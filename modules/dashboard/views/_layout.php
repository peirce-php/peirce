<?php

declare(strict_types=1);

/*
 * Layout of the reserved area (D30), assigned by its pages: $g_layout = DASHBOARD_LAYOUT.
 * Same <head> as the core layout (views/_head.php); the header always shows the account links, the sidebar
 * the profile and the sections found in PEIRCE_MODULES that the user's role may open (D32).
 * The user is logged in: every page called dashboard_require().
 */

// Before the <head>: auth_nav() creates the CSRF token that _head.php puts on <html> for htmx.
$g_accountNav = auth_nav($g_session);
// Only the sections the user's role may open (D32).
$g_sections = dashboard_links(PEIRCE_MODULES, $g_route, AUTH_POLICY, auth_user($g_session)['role'] ?? null);
require config_root() . '/views/_head.php';
?>

<body>
    <header>
        <nav>
            <a href="/"><?= e(view_site_name()) ?></a>
            <?= $g_accountNav ?>
        </nav>
    </header>

    <aside>
        <nav aria-label="Dashboard">
            <a href="/dashboard"<?= $g_route === '/dashboard' ? ' aria-current="page"' : '' ?>>Overview</a>
            <a href="/dashboard/profile"<?= $g_route === '/dashboard/profile' ? ' aria-current="page"' : '' ?>>Profile</a>
            <?php foreach ($g_sections as $g_link): ?>
            <a href="<?= e($g_link['url']) ?>"<?= $g_link['current'] ? ' aria-current="page"' : '' ?>><?= e($g_link['label']) ?></a>
            <?php endforeach ?>
        </nav>
    </aside>

    <main>
        <?= flash_render($g_session) ?>
        <?= $g_content ?>
    </main>

    <footer>
        <p>&copy; <?= e(view_site_name()) ?> - <?= date('Y') ?></p>
    </footer>
</body>

</html>
