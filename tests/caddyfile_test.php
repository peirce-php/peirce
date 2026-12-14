<?php

declare(strict_types=1);

/*
 * The Caddyfiles (D13, D43): both import the shared rules; production adds HTTPS on APP_DOMAIN, HSTS and the www
 * redirect. The development one is also exercised by every HTTP test, which runs on it.
 */

/** The JSON configuration Caddy makes of $file, or null if it refuses it. */
$adapt = static function (string $file, array $env): ?array {
    $process = proc_open(
        [PHP_BINARY, 'adapt', '--config', $file], // PHP_BINARY is frankenphp
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        config_root(),
        [...array_diff_key(getenv(), ['APP_DOMAIN' => true]), ...$env],
    );
    $json = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($process) === 0 ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;
};

return [
    'both Caddyfiles import the shared rules' => static function (): void {
        foreach (['Caddyfile', 'Caddyfile.dev'] as $file) {
            test_assert_contains('import Caddyfile.common', (string) file_get_contents(config_root() . '/' . $file), $file);
        }
        $common = (string) file_get_contents(config_root() . '/Caddyfile.common');
        test_assert_contains('Content-Security-Policy', $common);
        test_assert_contains("base-uri 'none'", $common);
        test_assert_contains('immutable', $common);
    },

    'production: the domain, HSTS, the www redirect, the shared headers, no admin API' => static function () use ($adapt): void {
        $config = $adapt('Caddyfile', ['APP_DOMAIN' => 'example.com']);
        test_assert_true($config !== null, 'Caddy accepts it');
        test_assert_same(true, $config['admin']['disabled'] ?? null);
        test_assert_same(['display_errors' => '0', 'display_startup_errors' => '0', 'expose_php' => '0'], $config['apps']['frankenphp']['php_ini'] ?? null, 'no PHP error details');
        $json = json_encode($config, JSON_UNESCAPED_SLASHES);
        test_assert_contains('"host":["www.example.com"]', $json);
        test_assert_contains('"Location":["https://example.com{http.request.uri}"]', $json);
        test_assert_contains('"host":["example.com"]', $json);
        test_assert_same(2, substr_count($json, '"Strict-Transport-Security":["max-age=31536000; includeSubDomains"]'), 'on the www redirect too');
        test_assert_contains("default-src 'self'", $json);
        test_assert_true(!str_contains($json, 'mercure') && !str_contains($json, 'hot_reload') && !str_contains($json, 'hot-reload'), 'no development tools');
    },

    'production without APP_DOMAIN is refused' => static function () use ($adapt): void {
        test_assert_same(null, $adapt('Caddyfile', []));
    },

    'development: localhost, the shared headers, no HSTS' => static function () use ($adapt): void {
        $json = json_encode($adapt('Caddyfile.dev', []), JSON_UNESCAPED_SLASHES);
        test_assert_contains('"host":["localhost"]', $json);
        test_assert_contains("default-src 'self'", $json);
        test_assert_true(!str_contains($json, 'Strict-Transport-Security'), 'HSTS would stick to all of localhost');
    },
];
