<?php

declare(strict_types=1);

/*
 * The sitemap of the site (D41), served by the front controller at /sitemap.xml: the core pages of PEIRCE_PAGES,
 * then the URLs each module gives with its own <module>_sitemap() function, if it has one.
 */

/**
 * The entries of the sitemap: every core page, then the entries of each module that defines <module>_sitemap()
 * (dashes of the name become underscores: photo-gallery → photo_gallery_sitemap()). Such a function returns
 * a list of ['path' => local path, 'updated' => Unix time or null]. A path that is not local throws.
 *
 * @param array<string, string> $pages PEIRCE_PAGES
 * @param list<string> $modules PEIRCE_MODULES
 * @return list<array{path: string, updated: ?int}>
 */
function sitemap_entries(array $pages, array $modules, ?PDO $pdo = null): array
{
    $entries = array_map(static fn(string $path): array => ['path' => $path, 'updated' => null], array_keys($pages));
    foreach ($modules as $module) {
        $function = str_replace('-', '_', $module) . '_sitemap';
        if (function_exists($function)) {
            $entries = [...$entries, ...$function($pdo)];
        }
    }
    foreach ($entries as $entry) {
        if (!http_is_local_path($entry['path'])) {
            throw new UnexpectedValueException('A sitemap entry must be a local path: ' . $entry['path']);
        }
    }
    return $entries;
}

/**
 * The sitemap XML of $entries, with absolute URLs built from $baseUrl (APP_URL, never the Host header).
 *
 * @param list<array{path: string, updated: ?int}> $entries
 */
function sitemap_xml(array $entries, string $baseUrl): string
{
    $xml = xmlwriter_open_memory();
    xmlwriter_set_indent($xml, true);
    xmlwriter_start_document($xml, '1.0', 'UTF-8');
    xmlwriter_start_element($xml, 'urlset');
    xmlwriter_write_attribute($xml, 'xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
    foreach ($entries as $entry) {
        xmlwriter_start_element($xml, 'url');
        xmlwriter_write_element($xml, 'loc', rtrim($baseUrl, '/') . $entry['path']);
        if ($entry['updated'] !== null) {
            xmlwriter_write_element($xml, 'lastmod', gmdate('Y-m-d\TH:i:s\Z', $entry['updated']));
        }
        xmlwriter_end_element($xml);
    }
    xmlwriter_end_element($xml);
    xmlwriter_end_document($xml);
    return xmlwriter_output_memory($xml);
}
