<?php

declare(strict_types=1);

/*
 * Moderation of the comments (permission blog.dashboard): the pending ones first, then the latest published ones.
 */

dashboard_require($g_session, $g_route, dashboard_permission('blog'));
$g_layout = DASHBOARD_LAYOUT;
$g_title = 'Comments';
$g_description = 'Moderate the comments of the blog.';

if (http_method() === 'POST') {
    $comment = blog_comment((int) validate_string($_POST, 'comment_id'));
    if ($comment !== null) {
        match (validate_string($_POST, 'action')) {
            'approve' => blog_comment_approve($comment['id']),
            'delete' => blog_comment_delete($comment['id']),
            default => null,
        };
    }
    http_redirect('/blog/dashboard/comments');
}

$comments = blog_comments_for_moderation();
$mode = blog_comments_mode();
?>
<h1>Comments</h1>

<?php if ($mode === 'off'): ?>
<p role="status" data-variant="info">Comments are turned off (BLOG_COMMENTS=off): readers do not see them.</p>
<?php endif ?>

<?php if ($comments === []): ?>
<p>No comments.</p>
<?php endif ?>

<?php foreach ($comments as $comment): ?>
<article id="comment-<?= $comment['id'] ?>">
    <header>
        <strong><?= e($comment['author_name']) ?></strong>
        on <a href="/blog/<?= e($comment['slug']) ?>"><?= e($comment['title']) ?></a>,
        <time datetime="<?= e(date('c', $comment['created_at'])) ?>"><?= e(date('j F Y, H:i', $comment['created_at'])) ?></time>
        <?= $comment['status'] === 'pending' ? '<mark>pending</mark>' : '' ?>
    </header>
    <?= blog_comment_html($comment['body']) ?>
    <footer>
        <form method="post" action="/blog/dashboard/comments">
            <?= csrf_field($g_session) ?>
            <input type="hidden" name="comment_id" value="<?= $comment['id'] ?>">
            <?php if ($comment['status'] === 'pending'): ?>
            <button name="action" value="approve">Approve</button>
            <?php endif ?>
            <button name="action" value="delete" data-variant="secondary outline">Delete</button>
        </form>
    </footer>
</article>
<?php endforeach ?>
