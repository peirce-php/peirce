<?php

declare(strict_types=1);

/*
 * Text of the email with the link to choose a password (auth_send_link()).
 * Variables: $kind (reset, create or invite: AUTH_LINK_SUBJECTS), $url, $minutes.
 */
?>
<?php if ($kind === 'reset'): ?>
Someone, hopefully you, asked to set a new password for your account on <?= view_site_name() ?>.
<?php elseif ($kind === 'create'): ?>
Someone, hopefully you, asked to create an account on <?= view_site_name() ?> with this email address.
<?php else: ?>
An account on <?= view_site_name() ?> has been created for this email address.
<?php endif ?>

To choose your password, open this link within <?= $minutes ?> minutes:

<?= $url ?>


<?php if ($kind === 'invite'): ?>
If you did not expect it, ignore this email: nobody can log in until a password is chosen.
<?php else: ?>
If it was not you, ignore this email: nothing changes.
<?php endif ?>
