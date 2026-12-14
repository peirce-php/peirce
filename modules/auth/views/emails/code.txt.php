<?php

declare(strict_types=1);

/*
 * Text of the email with a login code (auth_challenge_send()). Variables: $code, $minutes.
 */
?>
Someone, hopefully you, entered your password on <?= view_site_name() ?>. To finish logging in, enter this code
within <?= $minutes ?> minutes:

<?= $code ?>


If it was not you, someone knows your password: change it from your profile.
