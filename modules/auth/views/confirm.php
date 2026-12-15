<?php

declare(strict_types=1);

/*
 * Confirm it is you (D45, ASVS 7.5.1): a logged-in user logs in again, password and second factor, before the
 * profile lets them change the password, the second factor or the sessions (auth_reauthenticated()).
 * Wrong passwords count like failed logins (AUTH_LOGIN_LIMITS).
 */

$g_title = 'Confirm it is you';
$g_description = 'Enter your password again before changing your account.';

$user = auth_user($g_session);
if ($user === null) {
    http_redirect('/auth/login');
}
$next = validate_string(http_method() === 'POST' ? $_POST : $_GET, 'next');
$next = http_is_local_path($next) ? $next : auth_home();

$error = null;
if (http_method() === 'POST') {
    $now = time();
    $limits = auth_login_limits($user['email'], http_client_ip($_SERVER));
    $retryAfter = auth_limits_retry_after($limits, $now);
    if ($retryAfter > 0) {
        ratelimit_deny($retryAfter);
    }
    if (auth_attempt($user['email'], validate_string($_POST, 'password'), $now) !== null) {
        http_redirect(auth_login_or_challenge($g_session, $user['id'], $next, $now, $_SERVER));
    }
    auth_limits_hit($limits, $now);
    log_security('auth.reauthentication.failed', ['user' => $user['id']]);
    $error = 'This is not your password.';
    http_response_code(422);
}
?>
<h1>Confirm it is you</h1>
<p>Enter your password again<?= $user['second_factor'] === null ? '' : ', then your code' ?>: changes to your account need a recent login.</p>

<form method="post" action="/auth/confirm">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">
    <input type="email" autocomplete="username" value="<?= e($user['email']) ?>" readonly hidden>

    <label for="password">Password</label>
    <input id="password" name="password" type="password" autocomplete="current-password" required<?= $error === null ? '' : ' aria-invalid="true" aria-describedby="password-error"' ?>>
    <?php if ($error !== null): ?>
    <small id="password-error"><?= e($error) ?></small>
    <?php endif ?>

    <button>Confirm</button>
</form>
