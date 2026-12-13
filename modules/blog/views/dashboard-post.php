<?php

declare(strict_types=1);

/*
 * New post (/blog/dashboard/new) or edit (/blog/dashboard/posts/<id>), permission blog.dashboard.
 * Buttons: save, preview (renders the Markdown below the form without saving), delete (only when editing).
 */

dashboard_require($g_session, $g_route, dashboard_permission('blog'));
$g_layout = DASHBOARD_LAYOUT;

$post = $blogPostId === null ? null : blog_post($blogPostId);
if ($blogPostId !== null && $post === null) {
    http_response_code(404);
    require $g_viewDir . '404.php';
    return;
}

$g_title = $post === null ? 'New post' : 'Edit: ' . $post['title'];
$g_description = 'Write a post of the blog.';

$fields = [
    'title' => $post['title'] ?? '',
    'slug' => $post['slug'] ?? '',
    'summary' => $post['summary'] ?? '',
    'body' => $post['body'] ?? '',
    'status' => $post['status'] ?? 'draft',
];
$errors = [];
$preview = null;

if (http_method() === 'POST') {
    $action = validate_string($_POST, 'action');
    if ($action === 'delete' && $post !== null) {
        blog_post_delete($post['id']);
        flash_set($g_session, 'info', 'The post "' . $post['title'] . '" has been deleted.');
        http_redirect('/blog/dashboard');
    }

    $fields = array_map(static fn(string $name): string => trim(validate_string($_POST, $name)), array_combine(array_keys($fields), array_keys($fields)));
    if ($fields['slug'] === '') {
        $fields['slug'] = blog_slugify($fields['title']);
    }
    if ($action === 'preview') {
        $preview = blog_markdown($fields['body']);
    } else {
        $errors = blog_post_errors($fields, $post['id'] ?? null);
        if ($errors === []) {
            $id = blog_post_save($fields, $post['id'] ?? null, time());
            flash_set($g_session, 'success', 'The post has been saved.');
            http_redirect("/blog/dashboard/posts/$id");
        }
        http_response_code(422);
    }
}

$invalid = static fn(string $field): string =>
    isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="' . $field . '-error"' : '';
$error = static fn(string $field): string =>
    isset($errors[$field]) ? '<small id="' . $field . '-error">' . e($errors[$field]) . '</small>' : '';
?>
<h1><?= $post === null ? 'New post' : 'Edit the post' ?></h1>

<?php if ($post !== null && $post['status'] === 'published'): ?>
<p><a href="/blog/<?= e($post['slug']) ?>">View the published post</a></p>
<?php endif ?>

<form method="post" action="<?= e($g_route) ?>">
    <?= csrf_field($g_session) ?>

    <label for="title">Title</label>
    <input id="title" name="title" required maxlength="200" value="<?= e($fields['title']) ?>"<?= $invalid('title') ?>>
    <?= $error('title') ?>

    <label for="slug">Address</label>
    <input id="slug" name="slug" maxlength="100" pattern="[a-z0-9]+(-[a-z0-9]+)*" value="<?= e($fields['slug']) ?>"<?= $invalid('slug') ?>>
    <?= $error('slug') ?: '<small>/blog/… — leave it empty to make it from the title.</small>' ?>

    <label for="summary">Summary</label>
    <textarea id="summary" name="summary" rows="2" required maxlength="300"<?= $invalid('summary') ?>><?= e($fields['summary']) ?></textarea>
    <?= $error('summary') ?: '<small>Shown in the list of posts and used as the page description.</small>' ?>

    <label for="body">Text</label>
    <textarea id="body" name="body" rows="20" required<?= $invalid('body') ?>><?= e($fields['body']) ?></textarea>
    <?= $error('body') ?: '<small>Markdown: # headings, **bold**, *italic*, `code`, [links](https://…), - lists, 1. lists, &gt; quotes, ``` code blocks.</small>' ?>

    <label for="status">Status</label>
    <select id="status" name="status"<?= $invalid('status') ?>>
        <option value="draft"<?= $fields['status'] === 'draft' ? ' selected' : '' ?>>Draft: only in the dashboard</option>
        <option value="published"<?= $fields['status'] === 'published' ? ' selected' : '' ?>>Published</option>
    </select>
    <?= $error('status') ?>

    <button name="action" value="save">Save</button>
    <button name="action" value="preview" data-variant="secondary">Preview</button>
</form>

<?php if ($preview !== null): ?>
<section aria-label="Preview">
    <h2>Preview</h2>
    <article>
        <header><h1><?= e($fields['title']) ?></h1></header>
        <?= $preview ?>
    </article>
</section>
<?php endif ?>

<?php if ($post !== null): ?>
<details>
    <summary>Delete this post</summary>
    <form method="post" action="<?= e($g_route) ?>">
        <?= csrf_field($g_session) ?>
        <p>The post and its comments will be deleted. This cannot be undone.</p>
        <button name="action" value="delete" data-variant="contrast">Delete the post</button>
    </form>
</details>
<?php endif ?>

<p><a href="/blog/dashboard">All posts</a></p>
