<?php

declare(strict_types=1);

/** A fresh, migrated in-memory database. */
$db = static function (): PDO {
    $pdo = db_connect(':memory:');
    migrate_run($pdo, migrate_files(migrate_sources(config_root(), PEIRCE_MODULES)));
    return $pdo;
};

/** Creates a post and returns its id. */
$post = static function (PDO $pdo, string $slug, string $status = 'published', int $now = 1_000): int {
    return blog_post_save(['title' => ucfirst($slug), 'slug' => $slug, 'summary' => 'About ' . $slug, 'body' => 'Text', 'status' => $status], null, $now, $pdo);
};

$fields = ['title' => 'Hello', 'slug' => 'hello', 'summary' => 'A post', 'body' => 'Text', 'status' => 'draft'];

return [
    'blog_comments_mode: off by default, a wrong value throws' => static function (): void {
        $mode = static fn(string $value): array => test_php('require "bootstrap.php"; echo blog_comments_mode();', ['BLOG_COMMENTS' => $value]);
        test_assert_same('off', $mode('')['stdout']);
        test_assert_same('users', $mode('users')['stdout']);
        test_assert_same('everyone', $mode('everyone')['stdout']);
        test_assert_same(1, $mode('true')['code']);
    },

    'blog_can_comment for each mode' => static function (): void {
        $user = ['id' => 1, 'email' => 'ada@example.com', 'role' => 'user'];
        test_assert_same([false, false], [blog_can_comment('off', null), blog_can_comment('off', $user)]);
        test_assert_same([false, true], [blog_can_comment('users', null), blog_can_comment('users', $user)]);
        test_assert_same([true, true], [blog_can_comment('everyone', null), blog_can_comment('everyone', $user)]);
    },

    'blog_slugify makes an ASCII address from the title' => static function (): void {
        test_assert_same('caffe-gia-pronto', blog_slugify('Caffè già pronto!'));
        test_assert_same('hello-world-2026', blog_slugify('  Hello, World — 2026  '));
        test_assert_same('', blog_slugify('!!!'));
        test_assert_same(100, strlen(blog_slugify(str_repeat('ab ', 80))));
        test_assert_true(!str_ends_with(blog_slugify(str_repeat('a ', 80)), '-'));
    },

    'markdown: everything is escaped, raw HTML never passes' => static function (): void {
        test_assert_same('<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp; &quot;x&quot;</p>', blog_markdown('<script>alert(1)</script> & "x"'));
        test_assert_same('<pre><code>&lt;b&gt;**not bold**&lt;/b&gt;</code></pre>', blog_markdown("```\n<b>**not bold**</b>\n```"));
    },

    'markdown: blocks' => static function (): void {
        test_assert_same('<h2>Title</h2>', blog_markdown('# Title'));
        test_assert_same('<h2>Deep</h2>', blog_markdown('### Deep ###'), 'the highest heading used becomes h2');
        test_assert_same("<h2>A</h2>\n<h3>B</h3>\n<h2>C</h2>", blog_markdown("## A\n### B\n## C"), 'the others follow it');
        test_assert_same("<h2>A</h2>\n<h4>B</h4>", blog_markdown("# A\n### B"), 'a level skipped by the author stays skipped');
        test_assert_same("<h2>A</h2>\n<h6>F</h6>", blog_markdown("# A\n###### F"), 'h6 at most');
        test_assert_same("<pre><code># not a heading</code></pre>\n<h2>B</h2>", blog_markdown("```\n# not a heading\n```\n### B"), 'code is not counted');
        test_assert_same("<p>One\ntwo</p>\n<p>Three</p>", blog_markdown("One\ntwo\n\nThree"));
        test_assert_same('<ul><li>a</li><li>b</li></ul>', blog_markdown("- a\n* b"));
        test_assert_same('<ol><li>a</li><li>b</li></ol>', blog_markdown("1. a\n2) b"));
        test_assert_same("<blockquote><p>quoted\n<em>text</em></p></blockquote>", blog_markdown("> quoted\n> *text*"));
        test_assert_same("<p>Intro</p>\n<ul><li>item</li></ul>", blog_markdown("Intro\n- item"), 'a list right after a paragraph');
        test_assert_same("<pre><code>open</code></pre>", blog_markdown("```\nopen"), 'an unclosed fence ends with the text');
    },

    'markdown: inline formatting' => static function (): void {
        test_assert_same('<p><strong>b</strong> <em>i</em> <code>a &lt; b</code></p>', blog_markdown('**b** *i* `a < b`'));
        test_assert_same('<p><code>**x**</code></p>', blog_markdown('`**x**`'), 'nothing is formatted inside code');
        test_assert_same('<p>2 * 3 * 4</p>', blog_markdown('2 * 3 * 4'), 'lone asterisks stay');
        test_assert_same('<p><strong><a href="#top">up</a></strong></p>', blog_markdown('**[up](#top)**'));
    },

    'markdown: links only to safe targets' => static function (): void {
        test_assert_same('<p><a href="https://example.com/?a=1&amp;b=2">x</a></p>', blog_markdown('[x](https://example.com/?a=1&b=2)'));
        test_assert_same('<p><a href="/about">x</a> <a href="mailto:a@b.c">m</a></p>', blog_markdown('[x](/about) [m](mailto:a@b.c)'));
        test_assert_same('<p>[x](javascript:alert(1))</p>', blog_markdown('[x](javascript:alert(1))'));
        test_assert_same('<p>[x](data:text/html,hi)</p>', blog_markdown('[x](data:text/html,hi)'));
        test_assert_same('<p><a href="https://a.b/*x*"><em>y</em></a></p>', blog_markdown('[*y*](https://a.b/*x*)'), 'the text is formatted, the URL never');
        test_assert_true(!str_contains(blog_markdown('[x](https://a.b/"onclick="x)'), '"onclick'), 'quotes cannot leave the attribute');
    },

    'comments are plain text, links not clickable' => static function (): void {
        test_assert_same("<p>Hi &lt;b&gt;<br>\nthere</p>\n<p>https://x.y</p>", blog_comment_html("Hi <b>\nthere\n\n\n https://x.y "));
        test_assert_same(3, blog_comment_link_count('http://a https://b www.c'));
        test_assert_same(0, blog_comment_link_count('no links here'));
    },

    'blog_comment_is_spam: honeypot, form never shown, too fast' => static function (): void {
        test_assert_true(blog_comment_is_spam([BLOG_HONEYPOT_FIELD => 'http://spam'], 100, 200), 'honeypot');
        test_assert_true(blog_comment_is_spam([], null, 200), 'no form shown');
        test_assert_true(blog_comment_is_spam([], 200, 200 + BLOG_COMMENT_MIN_SECONDS - 1), 'too fast');
        test_assert_true(!blog_comment_is_spam([BLOG_HONEYPOT_FIELD => ''], 200, 200 + BLOG_COMMENT_MIN_SECONDS));
    },

    'blog_comment_status: anonymous and link-heavy comments wait' => static function (): void {
        $user = ['id' => 1, 'email' => 'ada@example.com', 'role' => 'user'];
        test_assert_same('pending', blog_comment_status(null, 'hello'));
        test_assert_same('published', blog_comment_status($user, 'see https://a and https://b'));
        test_assert_same('pending', blog_comment_status($user, 'https://a https://b https://c'));
    },

    'blog_comment_errors' => static function (): void {
        test_assert_same([], blog_comment_errors(['name' => 'Ada', 'body' => 'Nice']));
        test_assert_same(['name' => 'This field is required.', 'body' => 'This field is required.'], blog_comment_errors([]));
        test_assert_contains('at most', blog_comment_errors(['name' => 'Ada', 'body' => str_repeat('x', BLOG_COMMENT_MAX_LENGTH + 1)])['body'] ?? '');
    },

    'blog_post_errors: required fields, slug format, reserved and duplicate slugs' => static function () use ($db, $post, $fields): void {
        $pdo = $db();
        test_assert_same([], blog_post_errors($fields, null, $pdo));
        test_assert_same(['title', 'slug', 'summary', 'body', 'status'], array_keys(blog_post_errors([], null, $pdo)));
        test_assert_contains('lowercase', blog_post_errors([...$fields, 'slug' => 'Hello World'], null, $pdo)['slug'] ?? '');
        test_assert_same('This address is reserved.', blog_post_errors([...$fields, 'slug' => 'dashboard'], null, $pdo)['slug'] ?? null);
        test_assert_same('Choose one of the options.', blog_post_errors([...$fields, 'status' => 'secret'], null, $pdo)['status'] ?? null);
        $id = $post($pdo, 'hello');
        test_assert_same('Another post already uses this address.', blog_post_errors($fields, null, $pdo)['slug'] ?? null);
        test_assert_same([], blog_post_errors($fields, $id, $pdo), 'its own slug');
    },

    'blog_post_save: published_at is set the first time and kept' => static function () use ($db, $fields): void {
        $pdo = $db();
        $id = blog_post_save($fields, null, 100, $pdo);
        test_assert_same(null, blog_post($id, $pdo)['published_at'], 'draft');
        blog_post_save([...$fields, 'status' => 'published'], $id, 200, $pdo);
        test_assert_same(200, blog_post($id, $pdo)['published_at']);
        blog_post_save([...$fields, 'status' => 'draft'], $id, 300, $pdo);
        blog_post_save([...$fields, 'status' => 'published', 'title' => 'Changed'], $id, 400, $pdo);
        $saved = blog_post($id, $pdo);
        test_assert_same([200, 400, 'Changed'], [$saved['published_at'], $saved['updated_at'], $saved['title']]);
    },

    'published posts: drafts excluded, newest first, paginated' => static function () use ($db, $post): void {
        $pdo = $db();
        foreach (range(1, BLOG_PER_PAGE + 2) as $i) {
            $post($pdo, "post-$i", 'published', $i);
        }
        $post($pdo, 'secret', 'draft', 999);
        $first = blog_published_posts(1, $pdo);
        test_assert_same(2, $first['pages']);
        test_assert_same(BLOG_PER_PAGE, count($first['posts']));
        test_assert_same('post-' . (BLOG_PER_PAGE + 2), $first['posts'][0]['slug']);
        test_assert_same(['post-2', 'post-1'], array_column(blog_published_posts(2, $pdo)['posts'], 'slug'));
        test_assert_same(null, blog_published_post('secret', $pdo));
        test_assert_same('post-1', blog_published_post('post-1', $pdo)['slug'] ?? null);
        test_assert_same(1, blog_published_posts(1, $db())['pages'], 'no posts: one empty page');
    },

    'comments: published ones per post, counts and moderation list' => static function () use ($db, $post): void {
        $pdo = $db();
        $a = $post($pdo, 'a');
        $b = $post($pdo, 'b');
        blog_comment_add($a, null, ' Ada ', ' First ', 'published', 10, $pdo);
        $pending = blog_comment_add($a, null, 'Bob', 'Wait', 'pending', 20, $pdo);
        blog_comment_add($b, null, 'Cy', 'Other', 'published', 30, $pdo);
        test_assert_same([['Ada', 'First']], array_map(static fn(array $c): array => [$c['author_name'], $c['body']], blog_comments($a, $pdo)), 'trimmed, pending hidden');
        $counts = array_column(blog_all_posts($pdo), null, 'slug');
        test_assert_same([1, 1], [$counts['a']['comments'], $counts['a']['pending']]);
        test_assert_same(['Bob', 'Cy', 'Ada'], array_column(blog_comments_for_moderation(50, $pdo), 'author_name'), 'pending first');
        blog_comment_approve($pending, $pdo);
        test_assert_same(2, count(blog_comments($a, $pdo)));
        blog_comment_delete($pending, $pdo);
        test_assert_same(null, blog_comment($pending, $pdo));
    },

    'deleting a post deletes its comments' => static function () use ($db, $post): void {
        $pdo = $db();
        $id = $post($pdo, 'gone');
        blog_comment_add($id, null, 'Ada', 'Hi', 'published', 1, $pdo);
        blog_post_delete($id, $pdo);
        test_assert_same(0, db_value('SELECT count(*) FROM comments', [], $pdo));
    },

    'a deleted account keeps its comments, signed "Deleted user"' => static function () use ($db, $post): void {
        $pdo = $db();
        db_run("INSERT INTO users (email, password_hash, created_at, updated_at) VALUES ('ada@example.com', 'x', 1, 1)", [], $pdo);
        $comment = blog_comment_add($post($pdo, 'p'), db_last_id($pdo), 'Ada', 'Hi', 'published', 1, $pdo);
        db_run("DELETE FROM users WHERE email = 'ada@example.com'", [], $pdo);
        $row = blog_comment($comment, $pdo);
        test_assert_same([null, 'Deleted user', 'Hi'], [$row['user_id'], $row['author_name'], $row['body']]);
    },

    'blog_comment_limits: per IP, and per account for registered users' => static function (): void {
        test_assert_same(['ip'], array_keys(blog_comment_limits('192.0.2.1', null)));
        $limits = blog_comment_limits('2001:db8::1', 7);
        test_assert_same('blog-comment:ip:2001:db8::/64', $limits['ip']['key']);
        test_assert_same(['key' => 'blog-comment:user:7', 'limit' => 5, 'window' => 600], $limits['user']);
    },

    'blog_feed_xml: a valid Atom feed with stable ids, escaped text and HTML content' => static function () use ($db): void {
        $pdo = $db();
        blog_post_save(['title' => 'Fish & <chips>', 'slug' => 'fish', 'summary' => 'S & S', 'body' => "# Part\n\n[About](/about)", 'status' => 'published'], null, 86_400, $pdo);
        blog_post_save(['title' => 'Draft', 'slug' => 'draft', 'summary' => 'S', 'body' => 'B', 'status' => 'draft'], null, 90_000, $pdo);
        $posts = blog_feed_posts($pdo);
        test_assert_same(['fish'], array_column($posts, 'slug'), 'published posts only');
        $xml = blog_feed_xml($posts, 'https://example.com/', 'My Site', 1_000_000);
        $feed = simplexml_load_string($xml);
        test_assert_true($feed !== false, 'well-formed XML');
        test_assert_same('http://www.w3.org/2005/Atom', $feed->getNamespaces()[''] ?? null);
        test_assert_contains('xml:base="https://example.com/"', $xml);
        test_assert_same('My Site · Blog', (string) $feed->title);
        test_assert_same('1970-01-02T00:00:00Z', (string) $feed->updated, 'the latest post, not $now');
        test_assert_same('tag:example.com,1970-01-02:blog/1', (string) $feed->entry->id);
        test_assert_same('Fish & <chips>', (string) $feed->entry->title, 'escaped, read back as text');
        test_assert_same('https://example.com/blog/fish', (string) $feed->entry->link['href']);
        test_assert_same("<h2>Part</h2>\n<p><a href=\"/about\">About</a></p>", (string) $feed->entry->content);
        test_assert_same('https://example.com/blog/feed.xml', (string) $feed->link[0]['href']);
        test_assert_same('1970-01-12T13:46:40Z', (string) simplexml_load_string(blog_feed_xml([], 'https://example.com', 'S', 1_000_000))->updated, 'empty feed: $now');
    },

    'blog_feed_posts gives the latest BLOG_FEED_SIZE posts, newest first' => static function () use ($db, $post): void {
        $pdo = $db();
        foreach (range(1, BLOG_FEED_SIZE + 2) as $n) {
            $post($pdo, "post-$n", 'published', 1_000 + $n);
        }
        $slugs = array_column(blog_feed_posts($pdo), 'slug');
        test_assert_same(BLOG_FEED_SIZE, count($slugs));
        test_assert_same('post-' . (BLOG_FEED_SIZE + 2), $slugs[0]);
    },

    'blog_sitemap lists /blog and every published post with its last change' => static function () use ($db, $post): void {
        $pdo = $db();
        test_assert_same([['path' => '/blog', 'updated' => null]], blog_sitemap($pdo));
        $id = $post($pdo, 'old', 'published', 1_000);
        $post($pdo, 'new', 'published', 2_000);
        $post($pdo, 'hidden', 'draft', 3_000);
        blog_post_save(['title' => 'Old', 'slug' => 'old', 'summary' => 'S', 'body' => 'Edited', 'status' => 'published'], $id, 5_000, $pdo);
        test_assert_same([
            ['path' => '/blog', 'updated' => 5_000],
            ['path' => '/blog/new', 'updated' => 2_000],
            ['path' => '/blog/old', 'updated' => 5_000],
        ], blog_sitemap($pdo));
    },
];
