<?php

declare(strict_types=1);

/*
 * Home of the reserved area: the profile and the sections the user's role may open.
 */

$user = dashboard_require($g_session, $g_route);
$g_layout = DASHBOARD_LAYOUT;
$g_title = 'Dashboard';
$g_description = 'Your reserved area.';

$sections = dashboard_links(PEIRCE_MODULES, $g_route, AUTH_POLICY, $user['role']);
?>
<h1>Dashboard</h1>

<ul>
    <li><a href="/dashboard/profile">Profile</a>: your account and your password</li>
    <?php foreach ($sections as $section): ?>
    <li><a href="<?= e($section['url']) ?>"><?= e($section['label']) ?></a></li>
    <?php endforeach ?>
</ul>
