<?php

declare(strict_types=1);

/*
 * Logout (D28): only with POST, so it is protected by the CSRF check and a link cannot log anyone out.
 * GET shows the button.
 */

$g_title = 'Log out';
$g_description = 'Log out of your account.';

if (auth_user_id($g_session) === null) {
    http_redirect('/');
}

if (http_method() === 'POST') {
    auth_logout($g_session);
    flash_set($g_session, 'info', 'You have been logged out.');
    http_redirect('/');
}
?>
<h1>Log out</h1>

<form method="post" action="/auth/logout">
    <?= csrf_field($g_session) ?>
    <button>Log out</button>
</form>
