<?php

declare(strict_types=1);

/*
 * HTTP request and response. Functions that read the request take the values they need
 * (e.g. $_SERVER) as a parameter, so they can be tested without a server.
 */

/** Path of the URI, without query string or fragment. A URI with no path becomes "/". */
function http_path(string $uri): string
{
    $path = parse_url($uri, PHP_URL_PATH);
    return is_string($path) && $path !== '' ? $path : '/';
}

/** First segment of the path: "" for "/", "blog" for "/blog/2026/post". The front controller's switch works on it. */
function http_segment(string $path): string
{
    return explode('/', ltrim($path, '/'), 2)[0];
}

/** HTTP method of the request, uppercase. */
function http_method(?array $server = null): string
{
    return strtoupper(($server ?? $_SERVER)['REQUEST_METHOD'] ?? 'GET');
}

/**
 * true if the request wants only the fragment, without the layout.
 * With htmx 4 this holds only for HX-Request-Type: partial; "full" (boosted links, hx-select,
 * body swaps) and a missing header get the whole page.
 *
 * @param array<string, mixed> $server
 */
function http_wants_fragment(array $server): bool
{
    return ($server['HTTP_HX_REQUEST'] ?? '') === 'true'
        && ($server['HTTP_HX_REQUEST_TYPE'] ?? '') === 'partial';
}

/**
 * true if $url is a local path (same site): "/" not followed by "/" or "\", with no control characters.
 * Prevents open redirects to other domains ("//evil.example", "https://…").
 */
function http_is_local_path(string $url): bool
{
    return preg_match('#^/(?![/\\\\])#', $url) === 1 && !preg_match('/[\x00-\x1F\x7F]/', $url);
}

/**
 * Redirects to a local path and ends the request. Default 303: after a POST the browser makes a GET.
 * With htmx a 3xx would be followed inside the AJAX request: htmx requests get HX-Location instead.
 *
 * @param array<string, mixed>|null $server
 */
function http_redirect(string $path, int $status = 303, ?array $server = null): never
{
    if (!http_is_local_path($path)) {
        throw new InvalidArgumentException('Redirects are only allowed to local paths');
    }
    if ((($server ?? $_SERVER)['HTTP_HX_REQUEST'] ?? '') === 'true') {
        header('HX-Location: ' . $path);
        http_response_code(204);
    } else {
        header('Location: ' . $path, true, $status);
    }
    exit;
}

/**
 * IP address of the client: REMOTE_ADDR, the address of the connection FrankenPHP received.
 * Throws if it is missing (a CLI script has no client).
 *
 * @param array<string, mixed> $server
 */
function http_client_ip(array $server): string
{
    $ip = $server['REMOTE_ADDR'] ?? null;
    if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
        throw new UnexpectedValueException('The request has no valid REMOTE_ADDR');
    }
    return $ip;
}
