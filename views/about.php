<?php

declare(strict_types=1);

$stmt = db_connection()->prepare('SELECT id, name FROM example_table ORDER BY id');
$stmt->execute();

foreach ($stmt->fetchAll() as $row) {
    echo '<p>' . htmlspecialchars($row['id'] . ' - ' . $row['name']) . '</p>';
}
