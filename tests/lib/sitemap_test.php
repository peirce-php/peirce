<?php

declare(strict_types=1);

// A module of the tests only, with a sitemap function: sitemap_entries() finds it by its name.
if (!function_exists('sitemap_test_module_sitemap')) {
    function sitemap_test_module_sitemap(?PDO $pdo = null): array
    {
        return [['path' => '/sitemap-test-module', 'updated' => 1_000], ['path' => '/sitemap-test-module/a&b', 'updated' => null]];
    }
}
if (!function_exists('sitemap_test_bad_sitemap')) {
    function sitemap_test_bad_sitemap(?PDO $pdo = null): array
    {
        return [['path' => 'https://elsewhere.example/', 'updated' => null]];
    }
}

return [
    'sitemap_entries: core pages, then the modules that have a sitemap function' => static function (): void {
        test_assert_same([
            ['path' => '/', 'updated' => null],
            ['path' => '/about', 'updated' => null],
            ['path' => '/sitemap-test-module', 'updated' => 1_000],
            ['path' => '/sitemap-test-module/a&b', 'updated' => null],
        ], sitemap_entries(['/' => 'home.php', '/about' => 'about.php'], ['auth', 'sitemap-test-module']));
    },

    'sitemap_entries refuses a URL that is not a local path' => static function (): void {
        test_assert_throws(UnexpectedValueException::class, static fn() => sitemap_entries([], ['sitemap-test-bad']));
    },

    'sitemap_xml: absolute, escaped URLs and UTC dates' => static function (): void {
        $xml = sitemap_xml([['path' => '/', 'updated' => null], ['path' => '/a&b', 'updated' => 86_400]], 'https://example.com/');
        $urlset = simplexml_load_string($xml);
        test_assert_true($urlset !== false, 'well-formed XML');
        test_assert_same('http://www.sitemaps.org/schemas/sitemap/0.9', $urlset->getNamespaces()[''] ?? null);
        test_assert_same(['https://example.com/', 'https://example.com/a&b'], [(string) $urlset->url[0]->loc, (string) $urlset->url[1]->loc]);
        test_assert_contains('<loc>https://example.com/a&amp;b</loc>', $xml);
        test_assert_same(['', '1970-01-02T00:00:00Z'], [(string) $urlset->url[0]->lastmod, (string) $urlset->url[1]->lastmod]);
    },
];
