<?php

declare(strict_types=1);

/*
 * A published post and its comments (D33). The same page handles the comment form (POST) and the deletion of a comment
 * by its author or by whoever manages the blog (POST with action=delete_comment).
 */

$post = blog_published_post($blogSlug);
if ($post === null) {
    http_response_code(404);
    require $g_viewDir . '404.php';
    return;
}

$g_title = $post['title'];
$g_description = $post['summary'];

/** The Atom feed, for browsers and feed readers (D41). */
$g_alternates[] = ['type' => 'application/atom+xml', 'href' => '/blog/feed.xml', 'title' => view_site_name() . ' · Blog'];

$mode = blog_comments_mode();
$user = auth_user($g_session);
$commentErrors = [];
$commentMessage = null;
$commentInput = ['name' => '', 'body' => ''];

if (http_method() === 'POST') {
    $back = '/blog/' . $post['slug'] . '#comments';

    if (validate_string($_POST, 'action') === 'delete_comment') {
        if ($user === null) {
            http_redirect('/auth/login?next=' . rawurlencode($g_route));
        }
        $comment = blog_comment((int) validate_string($_POST, 'comment_id'));
        if ($comment === null || $comment['post_id'] !== $post['id']) {
            http_redirect($back);
        }
        // Ownership is checked on the server: the button is only shown to the author, but that is not a protection.
        ($comment['user_id'] === $user['id'] || auth_can(AUTH_POLICY, $user['role'], dashboard_permission('blog'))) || auth_deny($user['id']);
        blog_comment_delete($comment['id']);
        flash_set($g_session, 'info', 'The comment has been deleted.');
        http_redirect($back);
    }

    if ($mode === 'off') {
        http_response_code(404);
        require $g_viewDir . '404.php';
        return;
    }
    if (!blog_can_comment($mode, $user)) {
        http_redirect('/auth/login?next=' . rawurlencode($g_route));
    }

    $now = time();
    $limits = blog_comment_limits(http_client_ip($_SERVER), $user['id'] ?? null);
    $retryAfter = auth_limits_retry_after($limits, $now);
    if ($retryAfter > 0) {
        ratelimit_deny($retryAfter);
    }
    auth_limits_hit($limits, $now);

    $commentInput = ['name' => validate_string($_POST, 'name'), 'body' => validate_string($_POST, 'body')];
    $commentErrors = blog_comment_errors($_POST);
    if ($commentErrors === []) {
        $formAt = sess_get($g_session, BLOG_FORM_SESSION_KEY);
        // A bot gets the same answer as a moderated comment, so it learns nothing.
        $status = blog_comment_is_spam($_POST, is_int($formAt) ? $formAt : null, $now) ? null : blog_comment_status($user, $commentInput['body']);
        if ($status !== null) {
            blog_comment_add($post['id'], $user['id'] ?? null, $commentInput['name'], $commentInput['body'], $status, $now);
        }
        $commentMessage = $status === 'published'
            ? 'Your comment has been published.'
            : 'Thank you: your comment will appear after moderation.';
        $commentInput = ['name' => $commentInput['name'], 'body' => ''];
        // Without htmx: Post/Redirect/Get. With htmx the page is answered directly and the comments section is swapped.
        if (($_SERVER['HTTP_HX_REQUEST'] ?? '') !== 'true') {
            flash_set($g_session, $status === 'published' ? 'success' : 'info', $commentMessage);
            http_redirect($back);
        }
    } else {
        http_response_code(422);
    }
}

$comments = $mode === 'off' ? [] : blog_comments($post['id']);
?>
<article>
    <header>
        <h1><?= e($post['title']) ?></h1>
        <time datetime="<?= e(date('Y-m-d', $post['published_at'])) ?>"><?= e(date('j F Y', $post['published_at'])) ?></time>
    </header>
    <?= blog_markdown($post['body']) ?>
</article>

<?php if ($mode !== 'off'): ?>
<?php require __DIR__ . '/_comments.php'; ?>
<?php endif ?>

<p><a href="/blog">All posts</a></p>
