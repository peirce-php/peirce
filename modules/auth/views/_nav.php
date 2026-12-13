<?php

declare(strict_types=1);

/*
 * Account links for a <nav>, rendered by auth_nav(). Variables: $email (null if anonymous), $csrf (the hidden field).
 */
?>
<?php if ($email === null): ?>
<a href="/auth/register">Register</a>
<a href="/auth/login">Log in</a>
<?php else: ?>
<span>Hello, <?= e($email) ?></span>
<form method="post" action="/auth/logout">
    <?= $csrf ?>
    <button data-variant="secondary outline">Log out</button>
</form>
<?php endif ?>
