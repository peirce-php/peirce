<?php

declare(strict_types=1);

/*
 * HTML of the email with the link to choose a password (auth_send_link()), wrapped in views/_email.php.
 * Variables: $kind (reset, create or invite: AUTH_LINK_SUBJECTS), $url, $minutes.
 */
?>
<?php if ($kind === 'reset'): ?>
<p>Someone, hopefully you, asked to set a new password for your account on <?= e(view_site_name()) ?>.</p>
<?php elseif ($kind === 'create'): ?>
<p>Someone, hopefully you, asked to create an account on <?= e(view_site_name()) ?> with this email address.</p>
<?php else: ?>
<p>An account on <?= e(view_site_name()) ?> has been created for this email address.</p>
<?php endif ?>
<p>To choose your password, open this link within <?= e($minutes) ?> minutes:</p>
<p><a href="<?= e($url) ?>" style="display:inline-block;padding:12px 20px;border-radius:8px;background:#2563eb;color:#ffffff;text-decoration:none;font-weight:600">Choose your password</a></p>
<p style="color:#6b7280;font-size:13px;word-break:break-all">Or copy this address into your browser: <?= e($url) ?></p>
<?php if ($kind === 'invite'): ?>
<p>If you did not expect it, ignore this email: nobody can log in until a password is chosen.</p>
<?php else: ?>
<p>If it was not you, ignore this email: nothing changes.</p>
<?php endif ?>
