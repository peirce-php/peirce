<?php

declare(strict_types=1);

foreach (db_all('SELECT id, name FROM example_table ORDER BY id') as $row) {
    echo '<p>' . htmlspecialchars($row['id'] . ' - ' . $row['name']) . '</p>';
}
