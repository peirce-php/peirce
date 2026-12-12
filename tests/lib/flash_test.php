<?php

declare(strict_types=1);

/** An empty session on a fresh, migrated in-memory database. */
$session = static function (): array {
    $pdo = db_connect(':memory:');
    migrate_run($pdo, migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)));
    return sess_load(null, 1_800_000_000, $pdo);
};

/** The default layout rendered with $g_session, as the front controller does; returns the HTML and the session after. */
$layout = static function (array $g_session): array {
    $g_content = '<p>page</p>';
    $g_title = 'Page';
    $g_description = 'A page.';
    ob_start();
    require config_root() . '/views/_layout.php';
    return ['html' => ob_get_clean(), 'session' => $g_session];
};

return [
    'messages are kept in order until taken, then removed' => static function () use ($session): void {
        $state = $session();
        flash_set($state, 'success', 'Saved.');
        flash_set($state, 'danger', 'But not published.');
        $expected = [['type' => 'success', 'message' => 'Saved.'], ['type' => 'danger', 'message' => 'But not published.']];
        test_assert_same($expected, flash_peek($state));
        test_assert_same($expected, flash_take($state));
        test_assert_same([], flash_take($state));
        test_assert_true(!array_key_exists('_flash', $state['data']), 'the key is gone, so an otherwise empty session is deleted');
    },

    'taking from an empty session changes nothing' => static function () use ($session): void {
        $state = $session();
        test_assert_same([], flash_take($state));
        test_assert_same([], $state['data']);
    },

    'an unknown type is a programming error' => static function () use ($session): void {
        $state = $session();
        test_assert_throws(InvalidArgumentException::class, static function () use (&$state): void {
            flash_set($state, 'warning', 'x');
        });
    },

    'flash_render escapes the messages' => static function () use ($session): void {
        $state = $session();
        flash_set($state, 'info', '<script>alert(1)</script>');
        test_assert_same(
            '<p role="status" data-variant="info">&lt;script&gt;alert(1)&lt;/script&gt;</p>',
            flash_render($state),
        );
        test_assert_same('', flash_render($state));
    },

    'the layout shows the messages once' => static function () use ($session, $layout): void {
        $state = $session();
        flash_set($state, 'success', 'Your password was changed.');
        $first = $layout($state);
        test_assert_contains('<p role="status" data-variant="success">Your password was changed.</p>', $first['html']);
        test_assert_same([], flash_peek($first['session']));
        test_assert_true(!str_contains($layout($first['session'])['html'], 'role="status"'));
    },
];
