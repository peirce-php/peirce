<?php

declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS tags (name TEXT NOT NULL) STRICT");
    db_run('INSERT INTO tags (name) VALUES (?)', ['first'], $pdo);
};
