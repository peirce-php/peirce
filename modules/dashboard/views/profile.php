<?php

declare(strict_types=1);

/*
 * Profile (D32, D45): every logged-in user sees their account and their sessions, and changes their password, their
 * second factor (among the ones auth_second_factors() offers) and their sessions. Changes need a recent login
 * (auth_reauthenticated(), ASVS 7.5.1): otherwise /auth/confirm first. The password change also asks for the current
 * password (ASVS 6.2.3); a wrong one counts as a failed login (AUTH_LOGIN_LIMITS). After it every other session of
 * the user ends and this one gets a new token.
 * Every form posts an `action`; the page answers with a redirect (PRG), or with the page and its errors (422).
 */

$user = dashboard_require($g_session, $g_route);
$g_layout = DASHBOARD_LAYOUT;
$g_title = 'Profile';
$g_description = 'Your account, your password, your two-step verification and your sessions.';

$now = time();
$offered = auth_second_factors();
$confirmUrl = '/auth/confirm?next=' . rawurlencode('/dashboard/profile');
$errors = [];

if (http_method() === 'POST') {
    if (!auth_reauthenticated($g_session, $now)) {
        flash_set($g_session, 'info', 'Confirm it is you first: changes to your account need a recent login.');
        http_redirect($confirmUrl);
    }
    $done = static function (string $message) use (&$g_session): never {
        flash_set($g_session, 'success', $message);
        http_redirect('/dashboard/profile');
    };
    switch (validate_string($_POST, 'action') ?: 'password') {
        case 'password':
            $limits = auth_login_limits($user['email'], http_client_ip($_SERVER));
            $retryAfter = auth_limits_retry_after($limits, $now);
            if ($retryAfter > 0) {
                ratelimit_deny($retryAfter);
            }
            if (auth_attempt($user['email'], validate_string($_POST, 'current_password'), $now) === null) {
                auth_limits_hit($limits, $now);
                log_security('auth.reauthentication.failed', ['user' => $user['id']]);
                $errors = ['current_password' => 'This is not your current password.'];
                break;
            }
            $password = validate_string($_POST, 'password');
            $errors = auth_password_errors($password, validate_string($_POST, 'password_confirm'), $user['email']);
            if ($errors === []) {
                auth_login($g_session, auth_set_password($user['email'], $password, $now), $now, $_SERVER);
                log_security('auth.password.changed', ['user' => $user['id']]);
                $done('Your password has been changed. Your other sessions have been logged out.');
            }
            break;
        case 'totp-setup':
            in_array('totp', $offered, true) || auth_deny($user['id']);
            sess_set($g_session, '_totp_setup', auth_totp_secret());
            http_redirect('/dashboard/profile#two-step');
        case 'totp-cancel':
            sess_forget($g_session, '_totp_setup');
            http_redirect('/dashboard/profile#two-step');
        case 'totp-confirm':
            $secret = sess_get($g_session, '_totp_setup');
            if (!is_string($secret) || !in_array('totp', $offered, true)) {
                http_redirect('/dashboard/profile#two-step');
            }
            $codes = auth_totp_enable($user['id'], $secret, trim(validate_string($_POST, 'code')), $now);
            if ($codes === null) {
                $errors = ['code' => 'This code is not right: check the time of your phone and try the next one.'];
                break;
            }
            sess_forget($g_session, '_totp_setup');
            sess_set($g_session, '_recovery_codes', $codes);
            $done('Two-step verification is on: from now on you log in with your password and your authenticator app.');
        case 'email-on':
            in_array('email', $offered, true) || auth_deny($user['id']);
            auth_second_factor_set($user['id'], 'email', $now);
            $done('Two-step verification is on: from now on you log in with your password and a code sent by email.');
        case 'factor-off':
            auth_second_factor_set($user['id'], null, $now);
            $done('Two-step verification is off: you log in with your password only.');
        case 'recovery-codes':
            $user['second_factor'] === 'totp' || auth_deny($user['id']);
            sess_set($g_session, '_recovery_codes', auth_recovery_codes_create($user['id']));
            $done('You have new recovery codes: the old ones no longer work.');
        case 'sessions-end':
            $selected = $_POST['sessions'] ?? [];
            $current = sess_key((string) $g_session['token']);
            $ids = array_values(array_filter(
                is_array($selected) ? $selected : [],
                static fn(mixed $id): bool => is_string($id) && $id !== $current,
            ));
            if ($ids === []) {
                $errors = ['sessions' => 'Choose the sessions to log out.'];
                break;
            }
            $ended = auth_end_user_sessions($user['id'], $ids);
            $done($ended === 1 ? 'One session has been logged out.' : "$ended sessions have been logged out.");
        default:
            http_response_code(400);
            $errors = ['action' => 'Unknown action.'];
    }
    if (http_response_code() === 200) {
        http_response_code(422);
    }
}

$recent = auth_reauthenticated($g_session, $now);
$setup = sess_get($g_session, '_totp_setup');
$recoveryCodes = sess_get($g_session, '_recovery_codes');
sess_forget($g_session, '_recovery_codes'); // shown once
$sessions = auth_sessions($user['id'], $now);
$currentSession = sess_key((string) $g_session['token']);
$factorNames = ['totp' => 'Authenticator app', 'email' => 'Code by email'];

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
    <dt>Two-step verification</dt>
    <dd><?= e($factorNames[$user['second_factor'] ?? ''] ?? 'Off') ?></dd>
</dl>

<?php if (!$recent): ?>
<p>To change your password, your two-step verification or your sessions, <a href="<?= e($confirmUrl) ?>">confirm it is you</a>.</p>
<?php else: ?>

<h2>Change your password</h2>

<form method="post" action="/dashboard/profile">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="action" value="password">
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

<?php if ($offered !== [] || $user['second_factor'] !== null): ?>
<h2 id="two-step">Two-step verification</h2>

<?php if (is_array($recoveryCodes)): ?>
<p><strong>Your recovery codes.</strong> Each one logs you in once without your phone. Keep them somewhere safe, away from your phone: they are shown only now.</p>
<ul>
    <?php foreach ($recoveryCodes as $code): ?>
    <li><code><?= e($code) ?></code></li>
    <?php endforeach ?>
</ul>
<?php endif ?>

<?php if (is_string($setup)): ?>
<p>Scan this code with your authenticator app (Aegis, 1Password, Google Authenticator…), or enter the key by hand. Then enter the 6-digit code the app shows.</p>
<figure class="max-w-56">
    <?= qr_svg(auth_totp_uri($setup, $user['email']), 'QR code that adds ' . view_site_name() . ' to an authenticator app') ?>
    <figcaption>Key: <code><?= e(implode(' ', str_split($setup, 4))) ?></code></figcaption>
</figure>
<form method="post" action="/dashboard/profile#two-step">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="action" value="totp-confirm">
    <label for="code">Code from the app</label>
    <input id="code" name="code" inputmode="numeric" pattern="\s*[0-9]{6}\s*" maxlength="8" autocomplete="one-time-code" required<?= $invalid('code') ?>>
    <?php if (isset($errors['code'])): ?>
    <small id="code-error"><?= e($errors['code']) ?></small>
    <?php endif ?>
    <button>Turn on</button>
</form>
<form method="post" action="/dashboard/profile#two-step">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="action" value="totp-cancel">
    <button data-variant="secondary">Cancel</button>
</form>
<?php elseif ($user['second_factor'] === null): ?>
<p>Besides your password, ask for a code at every login: someone who learns your password still cannot get in.</p>
<?php foreach ($offered as $factor): ?>
<form method="post" action="/dashboard/profile#two-step">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="action" value="<?= $factor === 'totp' ? 'totp-setup' : 'email-on' ?>">
    <button<?= $factor === $offered[0] ? '' : ' data-variant="secondary"' ?>><?= $factor === 'totp' ? 'Use an authenticator app' : 'Use a code sent by email' ?></button>
</form>
<?php endforeach ?>
<?php else: ?>
<?php if ($user['second_factor'] === 'totp'): ?>
<p>You have <?= auth_recovery_codes_left($user['id']) ?> unused recovery codes.</p>
<form method="post" action="/dashboard/profile#two-step">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="action" value="recovery-codes">
    <button data-variant="secondary">Make new recovery codes</button>
</form>
<?php endif ?>
<form method="post" action="/dashboard/profile#two-step">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="action" value="factor-off">
    <button data-variant="secondary outline">Turn off two-step verification</button>
</form>
<?php endif ?>
<?php endif ?>
<?php endif ?>

<h2 id="sessions">Your sessions</h2>
<p>Where your account is logged in now. A session ends by itself after <?= intdiv(sess_settings()['idle'], 3600) ?> hours without use.</p>

<form method="post" action="/dashboard/profile#sessions">
    <?= csrf_field($g_session) ?>
    <input type="hidden" name="action" value="sessions-end">
    <table>
        <thead>
            <tr><th scope="col">Device</th><th scope="col">IP address</th><th scope="col">Logged in</th><th scope="col"><span class="sr-only">Log out</span></th></tr>
        </thead>
        <tbody>
            <?php foreach ($sessions as $session): ?>
            <tr>
                <td><?= e($session['device'] ?? 'Unknown') ?></td>
                <td><?= e($session['ip'] ?? 'Unknown') ?></td>
                <td><time datetime="<?= e(date('c', $session['created_at'])) ?>"><?= e(date('j F Y, H:i', $session['created_at'])) ?></time></td>
                <td>
                    <?php if ($session['id'] === $currentSession): ?>
                    This session
                    <?php elseif ($recent): ?>
                    <label><input type="checkbox" name="sessions[]" value="<?= e($session['id']) ?>"> Log out</label>
                    <?php endif ?>
                </td>
            </tr>
            <?php endforeach ?>
        </tbody>
    </table>
    <?php if (isset($errors['sessions'])): ?>
    <p role="status" data-variant="danger"><?= e($errors['sessions']) ?></p>
    <?php endif ?>
    <?php if ($recent && count($sessions) > 1): ?>
    <button>Log out the chosen sessions</button>
    <?php endif ?>
</form>
