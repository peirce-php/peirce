<?php

declare(strict_types=1);

/*
 * Registration (D28): only the email is asked here. The password is chosen from the link sent by email,
 * so the account belongs to whoever reads that mailbox, and the page answers the same whether or not
 * the address already has an account.
 */

$g_title = 'Create an account';
$g_description = 'Create an account with your email address.';
$heading = 'Create an account';
$intro = 'Enter your email address: we will send you a link to choose your password.';
$button = 'Send the link';

require __DIR__ . '/_link.php';
?>
<p>Already have an account? <a href="/auth/login">Log in</a>.</p>
