<?php

declare(strict_types=1);

/*
 * The blog's section of the dashboard (permission blog.dashboard): every post, drafts included.
 */

dashboard_require($g_session, $g_route, dashboard_permission('blog'));
$g_layout = DASHBOARD_LAYOUT;
$g_title = 'Blog posts';
$g_description = 'Write and manage the posts of the blog.';

$posts = blog_all_posts();
$pending = array_sum(array_column($posts, 'pending'));
?>
<h1>Blog posts</h1>

<p>
    <a href="/blog/dashboard/new" role="button">New post</a>
    <a href="/blog/dashboard/comments">Comments<?= $pending > 0 ? " ($pending to moderate)" : '' ?></a>
</p>

<?php if ($posts === []): ?>
<p>No posts yet.</p>
<?php else: ?>
<figure>
    <table>
        <thead>
            <tr><th scope="col">Title</th><th scope="col">Status</th><th scope="col">Published</th><th scope="col">Comments</th></tr>
        </thead>
        <tbody>
            <?php foreach ($posts as $post): ?>
            <tr>
                <td><a href="/blog/dashboard/posts/<?= $post['id'] ?>"><?= e($post['title']) ?></a></td>
                <td><?= e($post['status']) ?></td>
                <td>
                    <?php if ($post['status'] === 'published'): ?>
                    <a href="/blog/<?= e($post['slug']) ?>"><?= e(date('j F Y', $post['published_at'])) ?></a>
                    <?php else: ?>
                    —
                    <?php endif ?>
                </td>
                <td><?= $post['comments'] ?><?= $post['pending'] > 0 ? ' + ' . $post['pending'] . ' pending' : '' ?></td>
            </tr>
            <?php endforeach ?>
        </tbody>
    </table>
</figure>
<?php endif ?>
