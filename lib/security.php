<?php

declare(strict_types=1);

/*
 * Output escaping and CSRF protection (D22).
 * The security headers (CSP, nosniff…) are set by the Caddyfile, not here.
 */

/**
 * Escapes a value for HTML text and quoted attributes. The only function without a library prefix:
 * it appears in every view, `<?= e($title) ?>`.
 */
function e(string|int|float|null $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** Methods that never change state and therefore need no CSRF check. */
const CSRF_SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

/**
 * The session's CSRF token, created on first use.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function csrf_token(array &$session): string
{
    $token = sess_get($session, '_csrf');
    if (!is_string($token)) {
        $token = bin2hex(random_bytes(32));
        sess_set($session, '_csrf', $token);
    }
    return $token;
}

/**
 * Hidden form field with the CSRF token: print it inside every form that does not use GET.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function csrf_field(array &$session): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token($session)) . '">';
}

/**
 * The hx-headers attribute that makes htmx send the token on every request, for the layout's <html>.
 * Empty if the session has no token yet (the page has no forms and created none).
 */
function csrf_htmx_attribute(array $session): string
{
    $token = $session['data']['_csrf'] ?? null;
    if (!is_string($token)) {
        return '';
    }
    return " hx-headers:inherited='" . e(json_encode(['X-CSRF-Token' => $token], JSON_THROW_ON_ERROR)) . "'";
}

/**
 * true if the request may run: safe methods always; any other method only if it does not come from
 * another site (Sec-Fetch-Site, when the browser sends it) and carries the session's token.
 *
 * @param array<string, mixed> $server
 * @param array<string, mixed> $post
 */
function csrf_request_valid(array $session, array $server, array $post): bool
{
    if (in_array(http_method($server), CSRF_SAFE_METHODS, true)) {
        return true;
    }
    if (isset($server['HTTP_SEC_FETCH_SITE']) && $server['HTTP_SEC_FETCH_SITE'] !== 'same-origin') {
        return false;
    }
    $expected = $session['data']['_csrf'] ?? null;
    $sent = $post['_csrf'] ?? $server['HTTP_X_CSRF_TOKEN'] ?? null;
    return is_string($expected) && is_string($sent) && hash_equals($expected, $sent);
}
