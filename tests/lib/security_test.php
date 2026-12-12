<?php

declare(strict_types=1);

$session = static fn(array $data = []): array =>
    ['token' => null, 'data' => $data, 'created_at' => null, 'had_cookie' => false, 'new_token' => false, 'stale' => []];

return [
    'e escapes HTML text and both kinds of quotes' => static function (): void {
        test_assert_same('&lt;a href=&quot;x&quot; title=&apos;y&apos;&gt;&amp;&lt;/a&gt;', e('<a href="x" title=\'y\'>&</a>'));
    },

    'e accepts numbers and null' => static function (): void {
        test_assert_same('42', e(42));
        test_assert_same('1.5', e(1.5));
        test_assert_same('', e(null));
    },

    'e replaces invalid UTF-8 instead of returning an empty string' => static function (): void {
        test_assert_same("a\u{FFFD}b", e("a\xC3b"));
    },

    'csrf_token is created once and kept in the session' => static function () use ($session): void {
        $s = $session();
        $token = csrf_token($s);
        test_assert_same(64, strlen($token));
        test_assert_same($token, csrf_token($s));
        test_assert_same($token, sess_get($s, '_csrf'));
    },

    'csrf_field is a hidden input with the token' => static function () use ($session): void {
        $s = $session();
        $field = csrf_field($s);
        test_assert_same('<input type="hidden" name="_csrf" value="' . sess_get($s, '_csrf') . '">', $field);
    },

    'csrf_htmx_attribute is empty without a token, JSON for htmx with one' => static function () use ($session): void {
        test_assert_same('', csrf_htmx_attribute($session()));
        test_assert_same(" hx-headers:inherited='{&quot;X-CSRF-Token&quot;:&quot;abc&quot;}'", csrf_htmx_attribute($session(['_csrf' => 'abc'])));
    },

    'safe methods never need a token' => static function () use ($session): void {
        foreach (['GET', 'HEAD', 'OPTIONS'] as $method) {
            test_assert_true(csrf_request_valid($session(), ['REQUEST_METHOD' => $method, 'HTTP_SEC_FETCH_SITE' => 'cross-site'], []), $method);
        }
    },

    'other methods need the session token, as field or header' => static function () use ($session): void {
        $s = $session(['_csrf' => 'secret']);
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            test_assert_true(csrf_request_valid($s, ['REQUEST_METHOD' => $method], ['_csrf' => 'secret']), "$method field");
            test_assert_true(csrf_request_valid($s, ['REQUEST_METHOD' => $method, 'HTTP_X_CSRF_TOKEN' => 'secret'], []), "$method header");
            test_assert_true(!csrf_request_valid($s, ['REQUEST_METHOD' => $method], []), "$method without token");
            test_assert_true(!csrf_request_valid($s, ['REQUEST_METHOD' => $method], ['_csrf' => 'wrong']), "$method wrong token");
        }
    },

    'a request without a session token is rejected even if it sends one' => static function () use ($session): void {
        test_assert_true(!csrf_request_valid($session(), ['REQUEST_METHOD' => 'POST'], ['_csrf' => '']));
        test_assert_true(!csrf_request_valid($session(), ['REQUEST_METHOD' => 'POST'], ['_csrf' => ['array']]));
    },

    'Sec-Fetch-Site other than same-origin is rejected even with the right token' => static function () use ($session): void {
        $s = $session(['_csrf' => 'secret']);
        test_assert_true(csrf_request_valid($s, ['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_SITE' => 'same-origin'], ['_csrf' => 'secret']));
        foreach (['same-site', 'cross-site', 'none'] as $site) {
            test_assert_true(!csrf_request_valid($s, ['REQUEST_METHOD' => 'POST', 'HTTP_SEC_FETCH_SITE' => $site], ['_csrf' => 'secret']), $site);
        }
    },
];
