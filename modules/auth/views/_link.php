<?php

declare(strict_types=1);

/*
 * Shared by register.php and password-reset.php, which set $heading, $intro and $button and require it:
 * the form that asks for an email and sends it a link to choose a password (auth_send_link()).
 * Every request counts towards AUTH_LINK_LIMITS, so nobody can flood a mailbox.
 */

$email = '';
$errors = [];
if (http_method() === 'POST') {
    $errors = validate_input($_POST, ['email' => [validate_required(...), validate_email(...)]]);
    $email = validate_string($_POST, 'email');
    if ($errors === []) {
        $now = time();
        $limits = auth_link_limits($email, http_client_ip($_SERVER));
        $retryAfter = auth_limits_retry_after($limits, $now);
        if ($retryAfter > 0) {
            ratelimit_deny($retryAfter);
        }
        auth_limits_hit($limits, $now);
        auth_send_link($email, $now);
        log_security('auth.link.requested', ['account' => log_account($email)]);
        flash_set($g_session, 'info', sprintf(
            'We sent an email to %s with a link to choose your password. It is valid for %d minutes.',
            $email,
            intdiv(AUTH_TOKEN_LIFETIME, 60),
        ));
        http_redirect($g_route);
    }
    http_response_code(422);
}
?>
<h1><?= e($heading) ?></h1>
<p><?= e($intro) ?></p>

<form method="post" action="<?= e($g_route) ?>">
    <?= csrf_field($g_session) ?>

    <label for="email">Email</label>
    <input id="email" name="email" type="email" autocomplete="email" required value="<?= e($email) ?>"<?php if (isset($errors['email'])): ?> aria-invalid="true" aria-describedby="email-error"<?php endif ?>>
    <?php if (isset($errors['email'])): ?>
    <small id="email-error"><?= e($errors['email']) ?></small>
    <?php endif ?>

    <button><?= e($button) ?></button>
</form>
