<?php

declare(strict_types=1);

$g_title = 'About';
$g_description = 'About this site.';

foreach (db_all('SELECT id, name FROM example_table ORDER BY id') as $row) {
    echo '<p>' . e($row['id'] . ' - ' . $row['name']) . '</p>';
}
