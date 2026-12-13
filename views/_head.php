<?php

declare(strict_types=1);

/*
 * Start of every page: doctype, <html> with the htmx CSRF header and <head>. Required (not rendered with view_render())
 * by the layouts, so it sees their scope: $g_title, $g_description, $g_session.
 * A layout that creates the CSRF token (e.g. with auth_nav()) must do it before requiring this file.
 */
?>
<!DOCTYPE html>
<html lang="en"<?= csrf_htmx_attribute($g_session ?? ['data' => []]) ?>>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(view_title($g_title ?? null)) ?></title>
    <meta name="description" content="<?= e(view_description($g_description ?? null)) ?>">
    <link rel="icon" href="<?= e(view_asset('/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(view_asset('/css/style.css')) ?>">
    <script src="<?= e(view_asset('/js/htmx.min.js')) ?>" defer></script>
    <?php foreach ($g_alternates ?? [] as $alternate): ?>
    <link rel="alternate" type="<?= e($alternate['type']) ?>" href="<?= e($alternate['href']) ?>" title="<?= e($alternate['title']) ?>">
    <?php endforeach ?>
    <?php if (isset($_SERVER['FRANKENPHP_HOT_RELOAD'])): /* development only, D14 */ ?>
    <meta name="frankenphp-hot-reload:url" content="<?= htmlspecialchars($_SERVER['FRANKENPHP_HOT_RELOAD']) ?>">
    <script type="module" src="/_dev/hot-reload/index.js"></script>
    <?php endif ?>
</head>
