<?php

declare(strict_types=1);

/*
 * Profile (D32): every logged-in user sees their account and can change their password.
 * The current password is required (ASVS) and a wrong one counts as a failed login (AUTH_LOGIN_LIMITS).
 * After the change every other session of the user ends and this one gets a new token.
 */

$user = dashboard_require($g_session, $g_route);
$g_layout = DASHBOARD_LAYOUT;
$g_title = 'Profile';
$g_description = 'Your account and your password.';

$errors = [];
if (http_method() === 'POST') {
    $now = time();
    $limits = auth_login_limits($user['email'], http_client_ip($_SERVER));
    $retryAfter = auth_limits_retry_after($limits, $now);
    if ($retryAfter > 0) {
        ratelimit_deny($retryAfter);
    }
    if (auth_attempt($user['email'], validate_string($_POST, 'current_password'), $now) === null) {
        auth_limits_hit($limits, $now);
        log_security('auth.reauthentication.failed', ['user' => $user['id']]);
        $errors = ['current_password' => 'This is not your current password.'];
    } else {
        $password = validate_string($_POST, 'password');
        $errors = auth_password_errors($password, validate_string($_POST, 'password_confirm'), $user['email']);
        if ($errors === []) {
            auth_login($g_session, auth_set_password($user['email'], $password, $now));
            log_security('auth.password.changed', ['user' => $user['id']]);
            flash_set($g_session, 'success', 'Your password has been changed. Your other sessions have been logged out.');
            http_redirect('/dashboard/profile');
        }
    }
    http_response_code(422);
}

/** Attributes of an input with an error, linked to its message. */
$invalid = static fn(string $field): string =>
    isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="' . $field . '-error"' : '';
?>
<h1>Profile</h1>

<dl>
    <dt>Email</dt>
    <dd><?= e($user['email']) ?></dd>
    <dt>Role</dt>
    <dd><?= e($user['role'] ?? 'none') ?></dd>
</dl>

<h2>Change your password</h2>

<form method="post" action="/dashboard/profile">
    <?= csrf_field($g_session) ?>
    <input type="email" autocomplete="username" value="<?= e($user['email']) ?>" readonly hidden>

    <label for="current_password">Current password</label>
    <input id="current_password" name="current_password" type="password" autocomplete="current-password" required<?= $invalid('current_password') ?>>
    <?php if (isset($errors['current_password'])): ?>
    <small id="current_password-error"><?= e($errors['current_password']) ?></small>
    <?php endif ?>

    <label for="password">New password</label>
    <input id="password" name="password" type="password" autocomplete="new-password" required minlength="<?= AUTH_PASSWORD_MIN_LENGTH ?>" maxlength="<?= AUTH_PASSWORD_MAX_LENGTH ?>"<?= $invalid('password') ?>>
    <?php if (isset($errors['password'])): ?>
    <small id="password-error"><?= e($errors['password']) ?></small>
    <?php else: ?>
    <small>At least <?= AUTH_PASSWORD_MIN_LENGTH ?> characters.</small>
    <?php endif ?>

    <label for="password_confirm">Repeat the new password</label>
    <input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required<?= $invalid('password_confirm') ?>>
    <?php if (isset($errors['password_confirm'])): ?>
    <small id="password_confirm-error"><?= e($errors['password_confirm']) ?></small>
    <?php endif ?>

    <button>Change the password</button>
</form>
