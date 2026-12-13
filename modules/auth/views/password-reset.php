<?php

declare(strict_types=1);

/*
 * Password reset (D28): the same flow as the registration, with other words. The answer is the same
 * whether or not the address has an account.
 */

$g_title = 'Reset your password';
$g_description = 'Get a link to choose a new password.';
$heading = 'Reset your password';
$intro = 'Enter the email address of your account: we will send you a link to choose a new password.';
$button = 'Send the link';

require __DIR__ . '/_link.php';
?>
<p>Remembered it? <a href="/auth/login">Log in</a>.</p>
