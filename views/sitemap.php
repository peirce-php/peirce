<?php

declare(strict_types=1);

/*
 * /sitemap.xml (D41): the core pages and the URLs of the modules, without the layout. A framework file.
 */

$g_layout = null;
header('Content-Type: application/xml; charset=utf-8');
echo sitemap_xml(sitemap_entries(PEIRCE_PAGES, PEIRCE_MODULES), config_get('APP_URL'));
