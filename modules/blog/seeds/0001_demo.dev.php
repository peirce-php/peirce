<?php

declare(strict_types=1);

/*
 * Demo content for development (D37): three published posts a day apart, a draft and a few comments, one of them
 * waiting for moderation. Pages with content to look at and to measure with Lighthouse. Never run in production.
 */

return static function (PDO $pdo): void {
    $now = time();
    $posts = [
        [
            'title' => 'Hello, world',
            'summary' => 'The first post of the blog, with a little of every element the reduced Markdown knows.',
            'body' => "This blog runs on **Peirce**: plain PHP, SQLite and htmx.\n\n"
                . "## What you can write\n\n- *emphasis* and **strong** text\n- `inline code`\n- [links](https://example.com)\n\n"
                . "> A quotation, for good measure.",
        ],
        [
            'title' => 'Writing posts',
            'summary' => 'Posts are written in the dashboard by administrators, saved as drafts and published when ready.',
            'body' => "Open the dashboard, choose **Blog** and write.\n\nUse the preview before publishing: what you see is what readers get.",
        ],
        [
            'title' => 'Comments',
            'summary' => 'Comments can be off, open to registered users or open to everyone, with moderation and anti-spam.',
            'body' => "Set `BLOG_COMMENTS` to `off`, `users` or `everyone`.\n\nAnonymous comments, and comments with too many links, wait for moderation.",
        ],
    ];
    $ids = [];
    foreach ($posts as $i => $post) {
        $ids[] = blog_post_save(
            [...$post, 'slug' => blog_slugify($post['title']), 'status' => 'published'],
            null,
            $now - (count($posts) - $i) * 86400,
            $pdo,
        );
    }
    blog_post_save([
        'title' => 'A draft',
        'slug' => 'a-draft',
        'summary' => 'Not published yet: only the dashboard shows it.',
        'body' => 'Still writing this one.',
        'status' => 'draft',
    ], null, $now, $pdo);

    blog_comment_add($ids[0], null, 'Ada', 'Nice to see a blog without a single line of custom JavaScript.', 'published', $now - 3600, $pdo);
    blog_comment_add($ids[0], null, 'Charles', 'Does it work without htmx too?', 'published', $now - 1800, $pdo);
    blog_comment_add($ids[2], null, 'Grace', 'More on moderation at https://example.com', 'pending', $now - 600, $pdo);
};
