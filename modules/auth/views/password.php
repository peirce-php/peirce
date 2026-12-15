<?php

declare(strict_types=1);

/*
 * Choose a password (D28), from the link sent by email: it creates the account (registration) or replaces
 * the password (reset). The token is used up only when the password is saved; then every other session
 * of the user ends and this one is logged in. A user with an authenticator app (D45) still enters its code: a reset
 * never bypasses it (ASVS 6.4.3). An email code is not asked: the link just proved the same thing.
 */

$g_title = 'Choose a password';
$g_description = 'Choose the password of your account.';

$token = validate_string(http_method() === 'POST' ? $_POST : $_GET, 'token');
$email = auth_token_email($token, time());

if ($email === null) {
    http_response_code(400);
    ?>
<h1>This link does not work</h1>
<p>The link is not valid or it has expired. <a href="/auth/password-reset">Ask for a new one</a>.</p>
    <?php
    return;
}

$errors = [];
if (http_method() === 'POST') {
    $password = validate_string($_POST, 'password');
    $errors = auth_password_errors($password, validate_string($_POST, 'password_confirm'), $email);
    if ($errors === []) {
        $now = time();
        $userId = auth_set_password($email, $password, $now);
        log_security('auth.password.set', ['user' => $userId]);
        $target = auth_login_or_challenge($g_session, $userId, auth_home(), $now, $_SERVER, emailProven: true);
        flash_set($g_session, 'success', $target === auth_home()
            ? 'Your password has been saved and you are logged in.'
            : 'Your password has been saved. Enter the code of your authenticator app to log in.');
        http_redirect($target);
    }
    http_response_code(422);
}

/** Attributes of an input with an error, linked to its message. */
$invalid = static fn(string $field): string =>
    isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="' . $field . '-error"' : '';
?>
<h1>Choose a password</h1>
<p>Use at least <?= AUTH_PASSWORD_MIN_LENGTH ?> characters. A long sentence is easy to remember and hard to guess.</p>

<form method="post" action="/auth/password">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="token" value="<?= e($token) ?>">

    <label for="email">Email</label>
    <input id="email" type="email" autocomplete="username" value="<?= e($email) ?>" readonly>

    <label for="password">New password</label>
    <input id="password" name="password" type="password" autocomplete="new-password" required minlength="<?= AUTH_PASSWORD_MIN_LENGTH ?>" maxlength="<?= AUTH_PASSWORD_MAX_LENGTH ?>"<?= $invalid('password') ?>>
    <?php if (isset($errors['password'])): ?>
    <small id="password-error"><?= e($errors['password']) ?></small>
    <?php endif ?>

    <label for="password_confirm">Repeat the password</label>
    <input id="password_confirm" name="password_confirm" type="password" autocomplete="new-password" required<?= $invalid('password_confirm') ?>>
    <?php if (isset($errors['password_confirm'])): ?>
    <small id="password_confirm-error"><?= e($errors['password_confirm']) ?></small>
    <?php endif ?>

    <button>Save the password</button>
</form>
