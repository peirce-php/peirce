<?php

declare(strict_types=1);

/*
 * The first administrator (D37): ADMIN_EMAIL gets the admin role and, for a new account, an email with a link
 * to choose the password. It runs in production too: deploy with ADMIN_EMAIL set, then `peirce seed`.
 * Without ADMIN_EMAIL it throws and is not recorded, so the next `peirce seed` tries again.
 */

return static function (PDO $pdo): void {
    auth_invite(config_get('ADMIN_EMAIL'), 'admin', time(), $pdo);
};
