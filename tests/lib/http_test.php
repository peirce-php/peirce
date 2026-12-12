<?php

declare(strict_types=1);

return [
    'http_path drops the query string and the fragment' => static function (): void {
        test_assert_same('/about', http_path('/about?x=1#top'));
        test_assert_same('/', http_path('/?x=1'));
        test_assert_same('/', http_path(''));
        test_assert_same('/blog/2026/post', http_path('/blog/2026/post'));
    },

    'http_segment returns the first segment' => static function (): void {
        test_assert_same('', http_segment('/'));
        test_assert_same('about', http_segment('/about'));
        test_assert_same('blog', http_segment('/blog/2026/post'));
        test_assert_same('blog', http_segment('/blog/'));
    },

    'http_method is uppercase, GET by default' => static function (): void {
        test_assert_same('POST', http_method(['REQUEST_METHOD' => 'post']));
        test_assert_same('GET', http_method([]));
    },

    'http_wants_fragment only with HX-Request-Type: partial (htmx 4)' => static function (): void {
        test_assert_true(http_wants_fragment(['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_REQUEST_TYPE' => 'partial']));
        test_assert_true(!http_wants_fragment(['HTTP_HX_REQUEST' => 'true', 'HTTP_HX_REQUEST_TYPE' => 'full']), 'boost');
        test_assert_true(!http_wants_fragment(['HTTP_HX_REQUEST' => 'true']), 'no type');
        test_assert_true(!http_wants_fragment(['HTTP_HX_REQUEST_TYPE' => 'partial']), 'no HX-Request');
        test_assert_true(!http_wants_fragment([]), 'plain request');
    },

    'http_is_local_path accepts only same-site paths' => static function (): void {
        foreach (['/', '/about', '/blog?page=2', '/a//b'] as $ok) {
            test_assert_true(http_is_local_path($ok), $ok);
        }
        foreach (['//evil.example', '/\\evil.example', 'https://evil.example', 'about', '', "/a\r\nSet-Cookie: x", "/\t/evil"] as $bad) {
            test_assert_true(!http_is_local_path($bad), test_export($bad));
        }
    },

    'http_redirect rejects external targets before sending headers' => static function (): void {
        test_assert_throws(InvalidArgumentException::class, static fn() => http_redirect('https://evil.example'));
    },

    'http_client_ip returns REMOTE_ADDR and rejects anything else' => static function (): void {
        test_assert_same('203.0.113.7', http_client_ip(['REMOTE_ADDR' => '203.0.113.7']));
        test_assert_same('2001:db8::1', http_client_ip(['REMOTE_ADDR' => '2001:db8::1']));
        test_assert_throws(UnexpectedValueException::class, static fn() => http_client_ip([]));
        test_assert_throws(UnexpectedValueException::class, static fn() => http_client_ip(['REMOTE_ADDR' => 'unknown']));
    },
];
