<?php

declare(strict_types=1);

/*
 * /blog/feed.xml: the Atom feed of the latest published posts (D41), without the layout.
 */

$g_layout = null;
header('Content-Type: application/atom+xml; charset=utf-8');
echo blog_feed_xml(blog_feed_posts(), config_get('APP_URL'), view_site_name(), time());
