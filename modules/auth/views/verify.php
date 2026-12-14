<?php

declare(strict_types=1);

/*
 * The second step of a login (D45): the code of the authenticator app (or a recovery code), or the code sent by
 * email. Only a session that has just passed the password gets here (auth_challenge_start()); without a pending
 * challenge, or once its time is over, the login starts again. Wrong codes count per user (AUTH_CHALLENGE_LIMITS).
 */

$g_title = 'Enter your code';
$g_description = 'The second step of logging in.';

$now = time();
$challenge = auth_challenge($g_session, $now);
if ($challenge === null) {
    sess_forget($g_session, '_challenge');
    flash_set($g_session, 'info', 'Log in again: the time to enter the code is over.');
    http_redirect('/auth/login');
}

$error = null;
if (http_method() === 'POST') {
    $limits = auth_challenge_limits($challenge['user']);
    $retryAfter = auth_limits_retry_after($limits, $now);
    if ($retryAfter > 0) {
        ratelimit_deny($retryAfter);
    }
    if (validate_string($_POST, 'action') === 'resend' && $challenge['factor'] === 'email') {
        $user = db_one('SELECT email FROM users WHERE id = ?', [$challenge['user']]);
        $linkLimits = auth_link_limits((string) ($user['email'] ?? ''), http_client_ip($_SERVER));
        $retryAfter = auth_limits_retry_after($linkLimits, $now);
        if ($retryAfter > 0) {
            ratelimit_deny($retryAfter);
        }
        auth_limits_hit($linkLimits, $now);
        auth_challenge_send($g_session, (string) ($user['email'] ?? ''), $now);
        flash_set($g_session, 'info', 'We sent you a new code.');
        http_redirect('/auth/verify');
    }
    $userId = auth_challenge_verify($g_session, validate_string($_POST, 'code'), $now);
    if ($userId !== null) {
        auth_login($g_session, $userId, $now, $_SERVER);
        log_security('auth.login.succeeded', ['user' => $userId, 'factor' => $challenge['factor']]);
        if ($challenge['factor'] === 'totp' && strlen(validate_string($_POST, 'code')) > 7) {
            $left = auth_recovery_codes_left($userId);
            flash_set($g_session, 'info', "You used a recovery code: $left left. Make new ones from your profile.");
        }
        http_redirect($challenge['next']);
    }
    auth_limits_hit($limits, $now);
    if (auth_challenge($g_session, $now) === null) {
        flash_set($g_session, 'danger', 'Too many wrong codes: log in again.');
        http_redirect('/auth/login');
    }
    $error = 'This code is not right. Check it and try again.';
    http_response_code(422);
}
?>
<h1>Enter your code</h1>

<?php if ($challenge['factor'] === 'email'): ?>
<p>We sent a 6-digit code to your email address. It is valid for <?= intdiv(AUTH_CHALLENGE_LIFETIME, 60) ?> minutes.</p>
<?php else: ?>
<p>Open your authenticator app and enter the 6-digit code it shows for this site. Lost your phone? Enter one of your recovery codes instead.</p>
<?php endif ?>

<form method="post" action="/auth/verify">
    <?= csrf_field($g_session) ?>

    <label for="code"><?= $challenge['factor'] === 'email' ? 'Code' : 'Code or recovery code' ?></label>
    <input id="code" name="code" autocomplete="one-time-code" autocapitalize="off" spellcheck="false" required
        <?= $challenge['factor'] === 'email' ? 'inputmode="numeric" pattern="\s*[0-9]{6}\s*" maxlength="8"' : 'maxlength="40"' ?>
        <?= $error === null ? '' : 'aria-invalid="true" aria-describedby="code-error"' ?>>
    <?php if ($error !== null): ?>
    <small id="code-error"><?= e($error) ?></small>
    <?php endif ?>

    <button>Log in</button>
</form>

<?php if ($challenge['factor'] === 'email'): ?>
<form method="post" action="/auth/verify">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="action" value="resend">
    <button data-variant="secondary">Send a new code</button>
</form>
<?php endif ?>

<p><a href="/auth/login">Start again</a></p>
