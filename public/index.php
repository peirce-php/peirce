<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

// Contract with pages and modules: see docs/structure.md, "Contract between front controller and pages".
$g_viewDir = dirname(__DIR__) . '/views/';
$g_layout = $g_viewDir . '_layout.php';
$g_route = http_path($_SERVER['REQUEST_URI'] ?? '/');
$g_hxRequest = http_wants_fragment($_SERVER);

// The same URL answers with the whole page or with the fragment: caches must tell them apart.
header('Vary: HX-Request-Type');

ob_start();
switch (http_segment($g_route)) {
    // Modules receive their whole prefix, e.g.: case 'blog': require dirname(__DIR__) . '/modules/blog/index.php'; break;

    default:
        // Core pages answer only to their exact path.
        $g_page = match ($g_route) {
            '/' => 'home.php',
            '/about' => 'about.php',
            '/styleguide' => 'styleguide.php',
            '/htmx' => 'hello.php',
            default => null,
        };
        if ($g_page === null) {
            http_response_code(404);
            $g_page = '404.php';
        }
        require $g_viewDir . $g_page;
}
$g_content = ob_get_clean();

if ($g_hxRequest) {
    echo $g_content;
} else {
    require $g_layout;
}
