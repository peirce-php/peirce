<?php

declare(strict_types=1);

/*
 * Pages of the blog module over HTTP (D33). The test server runs with BLOG_COMMENTS=everyone;
 * the other modes run public/index.php in a separate process (test_php()).
 */

$db = static fn(): PDO => db_connect(test_http_server()['db']);
$form = ['Content-Type' => 'application/x-www-form-urlencoded'];

/** Every test starts with no posts, comments, users or rate limit counters. */
$clean = static function () use ($db): void {
    $db()->exec('DELETE FROM comments; DELETE FROM posts; DELETE FROM users; DELETE FROM rate_limits;');
};

/** Creates a post and returns its id. */
$post = static function (string $slug, string $status = 'published', string $body = 'Some **text**.') use ($db): int {
    return blog_post_save(['title' => "Post $slug", 'slug' => $slug, 'summary' => "About $slug", 'body' => $body, 'status' => $status], null, time(), $db());
};

$cookieOf = static function (array $response): ?string {
    return preg_match('/__Host-sid=([A-Za-z0-9_-]{43})/', $response['headers']['set-cookie'] ?? '', $m) === 1 ? $m[1] : null;
};

/** A logged-in session cookie for a new user with $role. */
$login = static function (string $email, string $role = 'user') use ($db, $form, $cookieOf): string {
    db_run(
        'INSERT INTO users (email, password_hash, role, created_at, updated_at) VALUES (?, ?, ?, 1, 1)',
        [$email, auth_password_hash('a quiet morning by the river'), $role],
        $db(),
    );
    $page = test_http('GET', '/auth/login');
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $page['body'], $csrf);
    $response = test_http('POST', '/auth/login', [...$form, 'Cookie' => '__Host-sid=' . $cookieOf($page)],
        http_build_query(['_csrf' => $csrf[1] ?? '', 'email' => $email, 'password' => 'a quiet morning by the river']));
    return $cookieOf($response) ?? '';
};

/**
 * GET of a page: its session (cookie kept or new) and CSRF token.
 *
 * @return array{cookie: string, csrf: string, body: string, status: int}
 */
$open = static function (string $path, ?string $cookie = null) use ($cookieOf): array {
    $response = test_http('GET', $path, $cookie === null ? [] : ['Cookie' => "__Host-sid=$cookie"]);
    preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $response['body'], $csrf);
    return ['cookie' => $cookieOf($response) ?? $cookie ?? '', 'csrf' => $csrf[1] ?? '', 'body' => $response['body'], 'status' => $response['status']];
};

/** POST of a form in the session of $page. */
$send = static function (string $path, array $page, array $fields, array $headers = []) use ($form): array {
    return test_http('POST', $path, [...$form, 'Cookie' => '__Host-sid=' . $page['cookie'], ...$headers],
        http_build_query(['_csrf' => $page['csrf'], ...$fields]));
};

/** Moves the time the comment form was shown back, as if the reader took a minute to write. */
$wait = static function (array $page) use ($db): void {
    db_run("UPDATE sessions SET data = json_set(data, '$." . BLOG_FORM_SESSION_KEY . "', 0) WHERE id = ?", [sess_key($page['cookie'])], $db());
};

/** Opens a post, waits, and sends a comment. */
$comment = static function (string $slug, array $fields, ?string $cookie = null, array $headers = []) use ($open, $send, $wait): array {
    $page = $open("/blog/$slug", $cookie);
    $wait($page);
    return $send("/blog/$slug", $page, $fields, $headers);
};

/** Runs public/index.php for a GET in a process with other environment variables. */
$runPage = static function (string $path, array $env): array {
    $result = test_php(
        'register_shutdown_function(static function (): void { fwrite(STDERR, "status=" . (http_response_code() ?: 200)); });'
        . ' $_SERVER["REQUEST_URI"] = ' . var_export($path, true) . '; $_SERVER["REQUEST_METHOD"] = "GET";'
        . ' require "public/index.php";',
        ['DB_PATH' => test_http_server()['db'], ...$env],
    );
    preg_match('/status=(\d+)/', $result['stderr'], $m);
    return ['status' => (int) ($m[1] ?? 0), 'body' => $result['stdout']];
};

return [
    'the blog lists published posts only, newest first' => static function () use ($clean, $post): void {
        $clean();
        test_assert_contains('No posts yet.', test_http('GET', '/blog')['body']);
        $post('older');
        $post('draft-one', 'draft');
        $post('newer');
        $body = test_http('GET', '/blog')['body'];
        test_assert_contains('<title>' . e(view_title('Blog')) . '</title>', $body);
        test_assert_true(strpos($body, '/blog/newer') < strpos($body, '/blog/older'), 'newest first');
        test_assert_true(!str_contains($body, 'draft-one'), 'drafts are not public');
    },

    'pages of the list: past the last one, or not a number, is 404' => static function () use ($clean, $post): void {
        $clean();
        $post('only');
        test_assert_same(200, test_http('GET', '/blog?page=1')['status']);
        test_assert_same(404, test_http('GET', '/blog?page=2')['status']);
        test_assert_same(404, test_http('GET', '/blog?page=x')['status']);
        test_assert_same(404, test_http('GET', '/blog?page=0')['status']);
    },

    'a post: title, summary as description, Markdown rendered and escaped' => static function () use ($clean, $post): void {
        $clean();
        $post('hello', 'published', "## Part\n\n**bold** <script>x</script>");
        $response = test_http('GET', '/blog/hello');
        test_assert_same(200, $response['status']);
        test_assert_contains('<title>' . e(view_title('Post hello')) . '</title>', $response['body']);
        test_assert_contains('<meta name="description" content="About hello">', $response['body']);
        test_assert_contains('<h2>Part</h2>', $response['body']);
        test_assert_contains('<p><strong>bold</strong> &lt;script&gt;x&lt;/script&gt;</p>', $response['body']);
    },

    'drafts, unknown slugs and odd paths are 404' => static function () use ($clean, $post): void {
        $clean();
        $post('secret', 'draft');
        foreach (['/blog/secret', '/blog/nope', '/blog/Hello', '/blog/a/b', '/blog/', '/blog/dashboard/posts/0', '/blog/dashboard/posts/x'] as $path) {
            test_assert_same(404, test_http('GET', $path)['status'], $path);
        }
    },

    'an anonymous comment waits for moderation' => static function () use ($clean, $post, $comment, $db): void {
        $clean();
        $id = $post('hello');
        $response = $comment('hello', ['name' => 'Visitor', 'body' => 'Nice post']);
        test_assert_same(303, $response['status']);
        test_assert_same('/blog/hello#comments', $response['headers']['location'] ?? null);
        test_assert_same('pending', db_value('SELECT status FROM comments WHERE post_id = ?', [$id], $db()));
        test_assert_same(null, db_value('SELECT user_id FROM comments WHERE post_id = ?', [$id], $db()));
        test_assert_true(!str_contains(test_http('GET', '/blog/hello')['body'], 'Nice post'), 'not shown yet');
    },

    'bots get the same answer and nothing is stored' => static function () use ($clean, $post, $comment, $open, $send, $db): void {
        $clean();
        $post('hello');
        $honeypot = $comment('hello', ['name' => 'Bot', 'body' => 'Buy', BLOG_HONEYPOT_FIELD => 'http://spam.example']);
        $page = $open('/blog/hello');
        // Too fast whatever the machine's load: the form counts as shown a minute from now.
        db_run("UPDATE sessions SET data = json_set(data, '$." . BLOG_FORM_SESSION_KEY . "', ?) WHERE id = ?", [time() + 60, sess_key($page['cookie'])], $db());
        $tooFast = $send('/blog/hello', $page, ['name' => 'Bot', 'body' => 'Buy']);
        foreach ([$honeypot, $tooFast] as $response) {
            test_assert_same(303, $response['status']);
            test_assert_same('/blog/hello#comments', $response['headers']['location'] ?? null);
        }
        test_assert_same(0, db_value('SELECT count(*) FROM comments', [], $db()));
    },

    'a registered user comments at once, and may delete only their own comments' => static function () use ($clean, $post, $comment, $login, $open, $send, $db): void {
        $clean();
        $post('hello');
        $ada = $login('ada@example.com');
        test_assert_same(303, $comment('hello', ['name' => 'Ada', 'body' => 'First!'], $ada)['status']);
        $page = $open('/blog/hello', $ada);
        test_assert_contains('First!', $page['body']);
        test_assert_contains('value="delete_comment"', $page['body'], 'the author sees the delete button');
        $commentId = db_value('SELECT id FROM comments', [], $db());

        $bob = $open('/blog/hello', $login('bob@example.com'));
        test_assert_true(!str_contains($bob['body'], 'value="delete_comment"'), 'others do not');
        test_assert_same(403, $send('/blog/hello', $bob, ['action' => 'delete_comment', 'comment_id' => $commentId])['status'], 'and cannot');

        test_assert_same(303, $send('/blog/hello', $page, ['action' => 'delete_comment', 'comment_id' => $commentId])['status']);
        test_assert_same(0, db_value('SELECT count(*) FROM comments', [], $db()));
    },

    'too many links send even a registered user to moderation' => static function () use ($clean, $post, $comment, $login, $db): void {
        $clean();
        $post('hello');
        $comment('hello', ['name' => 'Ada', 'body' => 'https://a.example https://b.example https://c.example'], $login('ada@example.com'));
        test_assert_same('pending', db_value('SELECT status FROM comments', [], $db()));
    },

    'an invalid comment is refused next to its field' => static function () use ($clean, $post, $comment): void {
        $clean();
        $post('hello');
        $response = $comment('hello', ['name' => 'Ada', 'body' => '']);
        test_assert_same(422, $response['status']);
        test_assert_contains('<small id="comment-body-error">This field is required.</small>', $response['body']);
        test_assert_contains('value="Ada"', $response['body'], 'the name is kept');
    },

    'with htmx the comments section comes back with the message, no redirect' => static function () use ($clean, $post, $comment, $login): void {
        $clean();
        $post('hello');
        $response = $comment('hello', ['name' => 'Ada', 'body' => 'Via htmx'], $login('ada@example.com'), ['HX-Request' => 'true', 'HX-Request-Type' => 'full']);
        test_assert_same(200, $response['status']);
        test_assert_contains('<section id="comments">', $response['body']);
        test_assert_contains('Your comment has been published.', $response['body']);
        test_assert_contains('Via htmx', $response['body']);
        test_assert_contains('hx-select="#comments"', $response['body']);
    },

    'at most 5 comments per IP in 10 minutes' => static function () use ($clean, $post, $comment): void {
        $clean();
        $post('hello');
        foreach (range(1, BLOG_COMMENT_LIMITS['ip'][0]) as $i) {
            test_assert_same(303, $comment('hello', ['name' => 'Ada', 'body' => "Comment $i"])['status']);
        }
        test_assert_same(429, $comment('hello', ['name' => 'Ada', 'body' => 'One more'])['status']);
    },

    'BLOG_COMMENTS=off: no comments section' => static function () use ($clean, $post, $runPage): void {
        $clean();
        $post('hello');
        $page = $runPage('/blog/hello', ['BLOG_COMMENTS' => 'off']);
        test_assert_same(200, $page['status']);
        test_assert_true(!str_contains($page['body'], 'id="comments"'), 'no section');
    },

    'BLOG_COMMENTS=users: anonymous readers are invited to log in' => static function () use ($clean, $post, $runPage): void {
        $clean();
        $post('hello');
        $body = $runPage('/blog/hello', ['BLOG_COMMENTS' => 'users'])['body'];
        test_assert_contains('<a href="/auth/login?next=%2Fblog%2Fhello">Log in</a> to leave a comment.', $body);
        test_assert_true(!str_contains($body, 'name="body"'), 'no form');
    },

    'the blog section of the dashboard is for its permission only' => static function () use ($clean, $login): void {
        $clean();
        test_assert_same(303, test_http('GET', '/blog/dashboard')['status'], 'anonymous: login');
        $user = $login('user@example.com');
        test_assert_same(403, test_http('GET', '/blog/dashboard', ['Cookie' => "__Host-sid=$user"])['status']);
        test_assert_same(403, test_http('GET', '/blog/dashboard/new', ['Cookie' => "__Host-sid=$user"])['status']);
        test_assert_true(!str_contains(test_http('GET', '/dashboard', ['Cookie' => "__Host-sid=$user"])['body'], '/blog/dashboard'), 'no link for a basic user');
        $admin = $login('admin@example.com', 'admin');
        test_assert_same(200, test_http('GET', '/blog/dashboard', ['Cookie' => "__Host-sid=$admin"])['status']);
        test_assert_contains('<a href="/blog/dashboard">Blog</a>', test_http('GET', '/dashboard', ['Cookie' => "__Host-sid=$admin"])['body']);
    },

    'the admin writes, previews, publishes and deletes a post' => static function () use ($clean, $login, $open, $send, $db): void {
        $clean();
        $admin = $login('admin@example.com', 'admin');
        $page = $open('/blog/dashboard/new', $admin);
        $fields = ['title' => 'Caffè già pronto', 'slug' => '', 'summary' => 'Coffee', 'body' => '**strong**', 'status' => 'draft'];

        $preview = $send('/blog/dashboard/new', $page, [...$fields, 'action' => 'preview']);
        test_assert_contains('<strong>strong</strong>', $preview['body']);
        test_assert_same(0, db_value('SELECT count(*) FROM posts', [], $db()), 'a preview saves nothing');

        $reserved = $send('/blog/dashboard/new', $page, [...$fields, 'slug' => 'dashboard', 'action' => 'save']);
        test_assert_same(422, $reserved['status']);
        test_assert_contains('This address is reserved.', $reserved['body']);

        $saved = $send('/blog/dashboard/new', $page, [...$fields, 'action' => 'save']);
        test_assert_same(303, $saved['status']);
        $id = db_value("SELECT id FROM posts WHERE slug = 'caffe-gia-pronto'", [], $db());
        test_assert_same("/blog/dashboard/posts/$id", $saved['headers']['location'] ?? null);
        test_assert_same(404, test_http('GET', '/blog/caffe-gia-pronto')['status'], 'a draft');

        $edit = $open("/blog/dashboard/posts/$id", $admin);
        $send("/blog/dashboard/posts/$id", $edit, [...$fields, 'slug' => 'caffe-gia-pronto', 'status' => 'published', 'action' => 'save']);
        test_assert_same(200, test_http('GET', '/blog/caffe-gia-pronto')['status'], 'published');

        test_assert_same(303, $send("/blog/dashboard/posts/$id", $edit, ['action' => 'delete'])['status']);
        test_assert_same(0, db_value('SELECT count(*) FROM posts', [], $db()));
        test_assert_same(404, test_http('GET', "/blog/dashboard/posts/$id", ['Cookie' => "__Host-sid=$admin"])['status']);
    },

    'the admin approves and deletes comments' => static function () use ($clean, $post, $comment, $login, $open, $send, $db): void {
        $clean();
        $post('hello');
        $comment('hello', ['name' => 'Visitor', 'body' => 'Please approve']);
        $comment('hello', ['name' => 'Spammer', 'body' => 'Rubbish']);
        [$approve, $delete] = array_column(db_all('SELECT id FROM comments ORDER BY id', [], $db()), 'id');
        $admin = $login('admin@example.com', 'admin');

        $page = $open('/blog/dashboard/comments', $admin);
        test_assert_contains('<mark>pending</mark>', $page['body']);
        $send('/blog/dashboard/comments', $page, ['action' => 'approve', 'comment_id' => $approve]);
        $send('/blog/dashboard/comments', $page, ['action' => 'delete', 'comment_id' => $delete]);

        $public = test_http('GET', '/blog/hello')['body'];
        test_assert_contains('Please approve', $public);
        test_assert_same(1, db_value('SELECT count(*) FROM comments', [], $db()));
        test_assert_contains('value="delete_comment"', $open('/blog/hello', $admin)['body'], 'the admin may delete any comment');
    },

    'the Atom feed is served without the layout and announced by the blog pages' => static function () use ($clean, $post): void {
        $clean();
        $post('public');
        $post('secret', 'draft');
        $response = test_http('GET', '/blog/feed.xml');
        test_assert_same(200, $response['status']);
        test_assert_contains('application/atom+xml', $response['headers']['content-type'] ?? '');
        test_assert_true(str_starts_with($response['body'], '<?xml'), 'no layout around the XML');
        test_assert_contains('<title>Post public</title>', $response['body']);
        test_assert_true(!str_contains($response['body'], 'secret'), 'no drafts');
        test_assert_contains(test_http_server()['url'] . '/blog/public', $response['body'], 'absolute links from APP_URL');
        $alternate = '<link rel="alternate" type="application/atom+xml" href="/blog/feed.xml"';
        test_assert_contains($alternate, test_http('GET', '/blog')['body']);
        test_assert_contains($alternate, test_http('GET', '/blog/public')['body']);
        test_assert_true(!str_contains(test_http('GET', '/')['body'], 'application/atom+xml'), 'not on the other pages');
    },

    'the sitemap has the core pages, /blog and the published posts' => static function () use ($clean, $post): void {
        $clean();
        $post('public');
        $post('secret', 'draft');
        $response = test_http('GET', '/sitemap.xml');
        test_assert_same(200, $response['status']);
        test_assert_contains('application/xml', $response['headers']['content-type'] ?? '');
        $base = test_http_server()['url'];
        foreach (['/', '/about', '/blog', '/blog/public'] as $path) {
            test_assert_contains("<loc>$base$path</loc>", $response['body'], $path);
        }
        test_assert_true(!str_contains($response['body'], 'secret'), 'no drafts');
        test_assert_true(!str_contains($response['body'], '/auth/') && !str_contains($response['body'], '/dashboard'), 'no reserved pages');
    },
];
