<?php

declare(strict_types=1);

/*
 * Login (D23, D28). Failed attempts count towards AUTH_LOGIN_LIMITS; the check comes before the password
 * verification, so a blocked client does not even get one. The error never says which of the two fields was wrong.
 * A user with a second factor (D45) goes on to /auth/verify before being logged in.
 */

$g_title = 'Log in';
$g_description = 'Log in to your account.';

// Where to go afterwards: ?next=/path (forms pass it on), only local paths (no open redirect); else auth_home().
$next = validate_string(http_method() === 'POST' ? $_POST : $_GET, 'next');
$next = http_is_local_path($next) ? $next : auth_home();

if (auth_user_id($g_session) !== null) {
    http_redirect($next);
}

$email = '';
$error = null;
if (http_method() === 'POST') {
    $email = validate_string($_POST, 'email');
    $password = validate_string($_POST, 'password');
    if ($email === '' || $password === '') {
        $error = 'Enter your email and your password.';
    } else {
        $now = time();
        $limits = auth_login_limits($email, http_client_ip($_SERVER));
        $retryAfter = auth_limits_retry_after($limits, $now);
        if ($retryAfter > 0) {
            ratelimit_deny($retryAfter);
        }
        $userId = auth_attempt($email, $password, $now);
        if ($userId !== null) {
            ratelimit_clear($limits['account_ip']['key']);
            // Logged in now, or after the second factor on /auth/verify.
            http_redirect(auth_login_or_challenge($g_session, $userId, $next, $now, $_SERVER));
        }
        auth_limits_hit($limits, $now);
        log_security('auth.login.failed', ['account' => log_account($email)]);
        $error = 'Incorrect email or password.';
    }
    http_response_code(422);
}
?>
<h1>Log in</h1>

<?php if ($error !== null): ?>
<p role="status" data-variant="danger"><?= e($error) ?></p>
<?php endif ?>

<form method="post" action="/auth/login">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="next" value="<?= e($next) ?>">

    <label for="email">Email</label>
    <input id="email" name="email" type="email" autocomplete="username" required value="<?= e($email) ?>">

    <label for="password">Password</label>
    <input id="password" name="password" type="password" autocomplete="current-password" required>

    <button>Log in</button>
</form>

<p><a href="/auth/password-reset">Forgot your password?</a></p>
<p>No account yet? <a href="/auth/register">Create one</a>.</p>
