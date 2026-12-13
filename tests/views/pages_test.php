<?php

declare(strict_types=1);

/*
 * The application's core pages (PEIRCE_PAGES in app.php): each one answers 200 with the layout, its own title and a
 * description. An application file: `peirce new` copies it, and the project keeps it in step with its pages.
 */

return [
    'every page of PEIRCE_PAGES answers with the layout, a title and a description' => static function (): void {
        foreach (array_keys(PEIRCE_PAGES) as $path) {
            $response = test_http('GET', $path);
            test_assert_same(200, $response['status'], $path);
            test_assert_contains('<!DOCTYPE html>', $response['body'], $path);
            test_assert_true(preg_match('#<title>[^<]+ · [^<]+</title>#', $response['body']) === 1, "$path has a title");
            test_assert_true(preg_match('#<meta name="description" content="[^"]+">#', $response['body']) === 1, "$path has a description");
        }
    },

    'an unknown page is a 404 with the layout' => static function (): void {
        $response = test_http('GET', '/no-such-page');
        test_assert_same(404, $response['status']);
        test_assert_contains('<!DOCTYPE html>', $response['body']);
    },
];
