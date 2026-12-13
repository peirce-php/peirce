<?php

declare(strict_types=1);

/*
 * Views: plain PHP files (no template engine). Every page shown with the layout sets $g_title and $g_description,
 * which the layout prints in <head> (Lighthouse SEO: a title and a meta description on every page).
 */

/** Name of the site, from APP_NAME, or the project's name (PEIRCE_APP: my-blog → My blog). It ends every page title and appears in the layout. */
function view_site_name(): string
{
    return config_get('APP_NAME', ucfirst(str_replace('-', ' ', PEIRCE_APP)));
}

/**
 * The <title> of a page: "$title · site name". A page that forgot its title is a bug: it throws.
 */
function view_title(?string $title): string
{
    if ($title === null || trim($title) === '') {
        throw new LogicException('Every page shown with the layout must set $g_title');
    }
    return $title . ' · ' . view_site_name();
}

/**
 * The meta description of a page. A page that forgot its description is a bug: it throws.
 */
function view_description(?string $description): string
{
    if ($description === null || trim($description) === '') {
        throw new LogicException('Every page shown with the layout must set $g_description');
    }
    return $description;
}

/**
 * Renders a view file and returns its output. The file sees only $vars (as variables) and not the caller's scope,
 * so a partial cannot read or overwrite the page's variables by accident. Never build $file from request data.
 *
 * @param array<string, mixed> $vars
 */
function view_render(string $file, array $vars = []): string
{
    if (!is_file($file)) {
        throw new InvalidArgumentException("View not found: $file");
    }
    ob_start();
    try {
        (static function (string $__file, array $__vars): void {
            extract($__vars, EXTR_SKIP);
            require $__file;
        })($file, $vars);
    } catch (Throwable $e) {
        ob_end_clean();
        throw $e;
    }
    return ob_get_clean();
}

/**
 * Versioned URL of a file in public/: "/js/htmx.min.js?v=<mtime>". The version changes when the file changes,
 * so assets can be cached forever (Caddyfile) and a deploy is still seen at once. A missing file is a bug: it throws.
 */
function view_asset(string $path): string
{
    if (!preg_match('#^/[A-Za-z0-9_-][A-Za-z0-9._/-]*$#', $path) || str_contains($path, '..') || str_contains($path, '//')) {
        throw new InvalidArgumentException("Not a path inside public/: $path");
    }
    $file = config_root() . '/public' . $path;
    if (!is_file($file)) {
        throw new InvalidArgumentException("Asset not found: $path");
    }
    return $path . '?v=' . filemtime($file);
}
