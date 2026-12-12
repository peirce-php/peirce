<?php

declare(strict_types=1);

if (!isset($g_content)) {
    $g_content = '<p>no content</p>';
}
?>
<!DOCTYPE html>
<html lang="en"<?= csrf_htmx_attribute($g_session ?? ['data' => []]) ?>>

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e(view_title($g_title ?? null)) ?></title>
    <meta name="description" content="<?= e(view_description($g_description ?? null)) ?>">
    <link rel="stylesheet" href="/css/style.css?v=<?= filemtime(dirname(__DIR__) . '/public/css/style.css') ?>">
    <script src="/js/htmx.min.js"></script>
    <?php if (isset($_SERVER['FRANKENPHP_HOT_RELOAD'])): /* development only, D14 */ ?>
    <meta name="frankenphp-hot-reload:url" content="<?= htmlspecialchars($_SERVER['FRANKENPHP_HOT_RELOAD']) ?>">
    <script type="module" src="/_dev/hot-reload/index.js"></script>
    <?php endif ?>
</head>

<body>
    <header>
        <nav>
            <a href="/">Home</a>
            <a href="/about" hx-boost>About</a>
            <a href="/styleguide">Styleguide</a>
        </nav>
    </header>

    <main>
        <?php if (isset($g_session)): /* error pages are rendered without a session */ ?>
        <?= flash_render($g_session) ?>
        <?php endif ?>
        <?php echo $g_content; ?>
    </main>

    <footer>
        <p>&copy; <?= e(view_site_name()) ?> - <?= date('Y') ?></p>
    </footer>
</body>

</html>