<?php

declare(strict_types=1);

/*
 * HTML of the email with a login code (auth_challenge_send()), wrapped in views/_email.php. Variables: $code, $minutes.
 */
?>
<p>Someone, hopefully you, entered your password on <?= e(view_site_name()) ?>. To finish logging in, enter this code within <?= e($minutes) ?> minutes:</p>
<p style="font-size:28px;font-weight:700;letter-spacing:6px;font-family:monospace"><?= e($code) ?></p>
<p>If it was not you, someone knows your password: change it from your profile.</p>
