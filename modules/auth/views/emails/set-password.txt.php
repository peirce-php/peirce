<?php

declare(strict_types=1);

/*
 * Text of the email with the link to choose a password (auth_send_link()).
 * Variables: $existing (the address has an account), $url, $minutes.
 */
?>
<?php if ($existing): ?>
Someone, hopefully you, asked to set a new password for your account on <?= view_site_name() ?>.
<?php else: ?>
Someone, hopefully you, asked to create an account on <?= view_site_name() ?> with this email address.
<?php endif ?>

To choose your password, open this link within <?= $minutes ?> minutes:

<?= $url ?>


If it was not you, ignore this email: nothing changes.
