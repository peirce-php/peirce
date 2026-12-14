<?php

declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';

// The whole response stays buffered until the end: the session cookie is sent at shutdown (D21).
ob_start();

// Contract with pages and modules: see docs/structure.md, "Contract between front controller and pages".
$g_viewDir = dirname(__DIR__) . '/views/';
$g_layout = $g_viewDir . '_layout.php'; // null: the output is sent as it is (a feed, a sitemap)
$g_route = http_path($_SERVER['REQUEST_URI'] ?? '/');
$g_hxRequest = http_wants_fragment($_SERVER);
$g_title = null;       // every page shown with the layout sets both (view_title(), view_description())
$g_description = null;
$g_alternates = [];    // other versions of the page for the <head>: [['type' => …, 'href' => …, 'title' => …]]
$g_module = null;      // set below when a module serves the request
$g_session = sess_load($_COOKIE[SESS_COOKIE] ?? null, time());

// Saved even when a page ends with http_redirect(), which exits.
register_shutdown_function(static function () use (&$g_session): void {
    sess_respond($g_session, time());
});

// The same URL answers with the whole page or with the fragment: caches must tell them apart.
header('Vary: HX-Request-Type');

ob_start();
if (!csrf_request_valid($g_session, $_SERVER, $_POST)) {
    // Deny by default (D22): the page never runs.
    log_security('csrf.denied', ['sec_fetch_site' => $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null]);
    http_response_code(403);
    require $g_viewDir . '403.php';
} else {
    // A module receives every request under its prefix, the module's name (D29). The path is built from the entry of
    // PEIRCE_MODULES, written by hand: the URL only selects one of its entries, it never becomes part of the path.
    $g_module = array_find(PEIRCE_MODULES, static fn(string $name): bool => $name === http_segment($g_route));
    if ($g_module !== null) {
        require dirname(__DIR__) . '/modules/' . $g_module . '/index.php';
    } else {
        // Core pages answer only to their exact path: PEIRCE_PAGES in app.php (D35).
        $g_page = PEIRCE_PAGES[$g_route] ?? null;
        // The sitemap of the whole site, with the URLs of the modules (D41).
        if ($g_route === '/sitemap.xml') {
            $g_page = 'sitemap.php';
        }
        // Development only (D31): the styleguide and the htmx demo are not part of the site.
        if ($g_page === null && config_is_development()) {
            $g_page = match ($g_route) {
                '/styleguide' => 'styleguide.php',
                '/htmx' => 'hello.php',
                default => null,
            };
        }
        if ($g_page === null) {
            http_response_code(404);
            $g_page = '404.php';
        }
        require $g_viewDir . $g_page;
    }
}
$g_content = ob_get_clean();

if ($g_hxRequest || $g_layout === null) {
    echo $g_content;
} else {
    require $g_layout;
}
