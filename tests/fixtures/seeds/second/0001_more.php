<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    db_run('INSERT INTO tags (name) VALUES (?)', ['second'], $pdo);
};
