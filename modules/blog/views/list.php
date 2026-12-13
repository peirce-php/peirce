<?php

declare(strict_types=1);

/*
 * The blog: published posts, newest first, BLOG_PER_PAGE per page (?page=2…). A page past the last one is a 404.
 */

$page = validate_input($_GET, ['page' => [validate_integer(?, min: 1)]]) === []
    ? max(1, (int) validate_string($_GET, 'page'))
    : 0;
$result = $page === 0 ? null : blog_published_posts($page);
if ($result === null || $page > $result['pages']) {
    http_response_code(404);
    require $g_viewDir . '404.php';
    return;
}

$g_title = $page === 1 ? 'Blog' : "Blog, page $page";
$g_description = 'The latest posts of ' . view_site_name() . '.';

/** The Atom feed, for browsers and feed readers (D41). */
$g_alternates[] = ['type' => 'application/atom+xml', 'href' => '/blog/feed.xml', 'title' => view_site_name() . ' · Blog'];
?>
<h1>Blog</h1>

<?php if ($result['posts'] === []): ?>
<p>No posts yet.</p>
<?php endif ?>

<?php foreach ($result['posts'] as $post): ?>
<article>
    <header>
        <h2><a href="/blog/<?= e($post['slug']) ?>"><?= e($post['title']) ?></a></h2>
        <time datetime="<?= e(date('Y-m-d', $post['published_at'])) ?>"><?= e(date('j F Y', $post['published_at'])) ?></time>
    </header>
    <p><?= e($post['summary']) ?></p>
</article>
<?php endforeach ?>

<?php if ($result['pages'] > 1): ?>
<nav aria-label="Pages">
    <?php if ($page > 1): ?>
    <a href="/blog<?= $page > 2 ? '?page=' . ($page - 1) : '' ?>" rel="prev">Newer posts</a>
    <?php endif ?>
    <span>Page <?= $page ?> of <?= $result['pages'] ?></span>
    <?php if ($page < $result['pages']): ?>
    <a href="/blog?page=<?= $page + 1 ?>" rel="next">Older posts</a>
    <?php endif ?>
</nav>
<?php endif ?>

<p><a href="/blog/feed.xml">Follow the blog with its Atom feed</a></p>
