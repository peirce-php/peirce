<?php

declare(strict_types=1);

if (!isset($g_content)) {
    $g_content = '<p>no content</p>';
}
?>
<?php require __DIR__ . '/_head.php'; ?>

<body>
    <header>
        <nav>
            <a href="/">Home</a>
            <a href="/about" hx-boost>About</a>
            <?php if (config_is_development()): /* development only, D31 */ ?>
            <a href="/styleguide">Styleguide</a>
            <?php endif ?>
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