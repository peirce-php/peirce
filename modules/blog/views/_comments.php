<?php

declare(strict_types=1);

/*
 * The comments section of post.php, which requires it (same scope): $post, $comments, $mode, $user,
 * $commentErrors, $commentMessage, $commentInput. With htmx the form swaps only this section (hx-select).
 */

$canComment = blog_can_comment($mode, $user);
$canModerate = $user !== null && auth_can(AUTH_POLICY, $user['role'], dashboard_permission('blog'));
if ($canComment) {
    // Anti-spam: when the form was shown (BLOG_COMMENT_MIN_SECONDS).
    sess_set($g_session, BLOG_FORM_SESSION_KEY, time());
}
$invalid = static fn(string $field): string =>
    isset($commentErrors[$field]) ? ' aria-invalid="true" aria-describedby="comment-' . $field . '-error"' : '';
?>
<section id="comments">
    <h2>Comments</h2>

    <?php if ($comments === []): ?>
    <p>No comments yet.</p>
    <?php endif ?>

    <?php foreach ($comments as $comment): ?>
    <article id="comment-<?= $comment['id'] ?>">
        <header>
            <strong><?= e($comment['author_name']) ?></strong>
            <time datetime="<?= e(date('c', $comment['created_at'])) ?>"><?= e(date('j F Y, H:i', $comment['created_at'])) ?></time>
        </header>
        <?= blog_comment_html($comment['body']) ?>
        <?php if ($user !== null && ($comment['user_id'] === $user['id'] || $canModerate)): ?>
        <footer>
            <form method="post" action="/blog/<?= e($post['slug']) ?>">
                <?= csrf_field($g_session) ?>
                <input type="hidden" name="action" value="delete_comment">
                <input type="hidden" name="comment_id" value="<?= $comment['id'] ?>">
                <button data-variant="secondary outline">Delete</button>
            </form>
        </footer>
        <?php endif ?>
    </article>
    <?php endforeach ?>

    <?php if ($commentMessage !== null): ?>
    <p role="status" data-variant="success"><?= e($commentMessage) ?></p>
    <?php endif ?>

    <?php if ($canComment): ?>
    <h3>Leave a comment</h3>
    <?php if ($user === null): ?>
    <p>Comments from visitors without an account appear after moderation.</p>
    <?php endif ?>
    <form method="post" action="/blog/<?= e($post['slug']) ?>"
        hx-post="/blog/<?= e($post['slug']) ?>" hx-select="#comments" hx-target="#comments" hx-swap="outerHTML">
        <?= csrf_field($g_session) ?>

        <label for="comment-name">Name</label>
        <input id="comment-name" name="name" required maxlength="<?= BLOG_COMMENT_NAME_MAX_LENGTH ?>" autocomplete="nickname" value="<?= e($commentInput['name']) ?>"<?= $invalid('name') ?>>
        <?php if (isset($commentErrors['name'])): ?>
        <small id="comment-name-error"><?= e($commentErrors['name']) ?></small>
        <?php endif ?>

        <label for="comment-body">Comment</label>
        <textarea id="comment-body" name="body" rows="5" required maxlength="<?= BLOG_COMMENT_MAX_LENGTH ?>"<?= $invalid('body') ?>><?= e($commentInput['body']) ?></textarea>
        <?php if (isset($commentErrors['body'])): ?>
        <small id="comment-body-error"><?= e($commentErrors['body']) ?></small>
        <?php else: ?>
        <small>Plain text; links are not clickable.</small>
        <?php endif ?>

        <?php /* Honeypot: hidden from people and from screen readers, filled in by bots. */ ?>
        <div class="sr-only" aria-hidden="true">
            <label for="comment-<?= BLOG_HONEYPOT_FIELD ?>">Leave this field empty</label>
            <input id="comment-<?= BLOG_HONEYPOT_FIELD ?>" name="<?= BLOG_HONEYPOT_FIELD ?>" tabindex="-1" autocomplete="off">
        </div>

        <button>Send the comment</button>
    </form>
    <?php else: ?>
    <p><a href="/auth/login?next=<?= e(rawurlencode('/blog/' . $post['slug'])) ?>">Log in</a> to leave a comment.</p>
    <?php endif ?>
</section>
