<?php

declare(strict_types=1);

$conn = db_connection();

if ($conn) {
    $stmt = $conn->prepare('SELECT * FROM example_table');
    $stmt->execute();
    $result = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($result as $row) {
        echo '<p>' . htmlspecialchars($row['id'] . ' - ' . $row['name']) . '</p>';
    }
} else {
    echo 'Failed to establish a connection to the local SQLite database.' . PHP_EOL;
}
