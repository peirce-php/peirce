<?php

declare(strict_types=1);

/*
 * Pages of the blog module (D33). The front controller sends every request under /blog here.
 * Public: /blog (list), /blog/feed.xml (Atom feed), /blog/<slug> (post and comments). Reserved, in the dashboard (permission blog.dashboard):
 * /blog/dashboard (posts), /blog/dashboard/new, /blog/dashboard/posts/<id>, /blog/dashboard/comments.
 */

// Parameters of the two paths with a variable part: a post id in the dashboard, a slug in public.
$blogPostId = preg_match('#^/blog/dashboard/posts/([1-9][0-9]{0,17})$#', $g_route, $m) === 1 ? (int) $m[1] : null;
$blogSlug = preg_match('#^/blog/([a-z0-9]+(?:-[a-z0-9]+)*)$#', $g_route, $m) === 1 ? $m[1] : null;

$g_page = match (true) {
    $g_route === '/blog' => 'list.php',
    $g_route === '/blog/feed.xml' => 'feed.php',
    $g_route === '/blog/dashboard' => 'dashboard-posts.php',
    $g_route === '/blog/dashboard/new' => 'dashboard-post.php',
    $g_route === '/blog/dashboard/comments' => 'dashboard-comments.php',
    $blogPostId !== null => 'dashboard-post.php',
    $blogSlug !== null => 'post.php', // after /blog/dashboard: "dashboard" is a reserved slug
    default => null,
};

if ($g_page === null) {
    http_response_code(404);
    require $g_viewDir . '404.php';
} else {
    require __DIR__ . '/views/' . $g_page;
}
