<?php

declare(strict_types=1);

/** Writes a temporary view file and returns its path; the caller deletes it. */
$viewFile = static function (string $code): string {
    $file = tempnam(sys_get_temp_dir(), 'peirce-test-view-');
    file_put_contents($file, $code);
    return $file;
};

return [
    'view_title appends the site name' => static function (): void {
        test_assert_same('About · Peirce', view_title('About'));
        $run = test_php('require "bootstrap.php"; echo view_title("About");', ['APP_NAME' => 'My Blog']);
        test_assert_same('About · My Blog', $run['stdout'], $run['stderr']);
    },

    'view_asset versions a file of public/ with its modification time' => static function (): void {
        $file = config_root() . '/public/js/htmx.min.js';
        test_assert_same('/js/htmx.min.js?v=' . filemtime($file), view_asset('/js/htmx.min.js'));
        test_assert_same('/favicon.svg?v=' . filemtime(config_root() . '/public/favicon.svg'), view_asset('/favicon.svg'));
    },

    'view_asset refuses missing files and paths outside public/' => static function (): void {
        foreach (['/js/missing.js', 'js/htmx.min.js', '//evil.test/x.js', '/../app.php', '/js/../../app.php', 'https://evil.test/x.js', '/', '/js'] as $path) {
            test_assert_throws(InvalidArgumentException::class, static fn() => view_asset($path), $path);
        }
    },

    'a missing title or description is a bug' => static function (): void {
        foreach ([null, '', '   '] as $missing) {
            test_assert_throws(LogicException::class, static fn() => view_title($missing));
            test_assert_throws(LogicException::class, static fn() => view_description($missing));
        }
        test_assert_same('A page.', view_description('A page.'));
    },

    'every page in views/ shown with the layout sets its title and description' => static function (): void {
        foreach (glob(config_root() . '/views/*.php') as $file) {
            $code = file_get_contents($file);
            if (str_starts_with(basename($file), '_') || str_contains($code, '$g_layout = null;')) {
                continue; // partials and layouts; pages without the layout (the sitemap) have no <head>
            }
            test_assert_contains('$g_title = ', $code, basename($file));
            test_assert_contains('$g_description = ', $code, basename($file));
        }
    },

    'view_render passes only the given variables' => static function () use ($viewFile): void {
        $file = $viewFile('<p><?= e($name) ?>, <?= isset($secret) ? "leak" : "isolated" ?></p>');
        try {
            $secret = 'page variable';
            test_assert_same('<p>&lt;Ada&gt;, isolated</p>', view_render($file, ['name' => '<Ada>']));
        } finally {
            unlink($file);
        }
    },

    'view_render cannot change the caller\'s variables' => static function () use ($viewFile): void {
        $file = $viewFile('<?php $name = "changed";');
        try {
            $name = 'original';
            view_render($file, ['name' => 'x']);
            test_assert_same('original', $name);
        } finally {
            unlink($file);
        }
    },

    'view_render discards partial output when the view throws' => static function () use ($viewFile): void {
        $file = $viewFile('<p>half<?php throw new RuntimeException("broken");');
        $level = ob_get_level();
        try {
            test_assert_throws(RuntimeException::class, static fn() => view_render($file));
            test_assert_same($level, ob_get_level(), 'no buffer left open');
        } finally {
            unlink($file);
        }
    },

    'view_render rejects a missing file' => static function (): void {
        test_assert_throws(InvalidArgumentException::class, static fn() => view_render('/no/such/view.php'));
    },
];
