<?php

declare(strict_types=1);

// Inserts a row, then fails: the row must be rolled back and the seed not recorded.
return static function (PDO $pdo): void {
    db_run('INSERT INTO tags (name) VALUES (?)', ['half'], $pdo);
    throw new RuntimeException('Seed failed on purpose');
};
