<?php

declare(strict_types=1);

/*
 * Blog module (D33): posts written in the dashboard (permission blog.dashboard), read in public at /blog,
 * optional comments (BLOG_COMMENTS) with moderation and server-side anti-spam. Depends on auth and dashboard.
 */

const BLOG_POST_STATUSES = ['draft', 'published'];

/** Posts per page of /blog. */
const BLOG_PER_PAGE = 10;

/** Posts in the Atom feed, the latest published ones. */
const BLOG_FEED_SIZE = 20;

/** Slugs that would clash with the module's own pages under /blog. */
const BLOG_RESERVED_SLUGS = ['dashboard'];

/** Values of BLOG_COMMENTS: no comments, registered users only, everyone (anonymous comments are moderated). */
const BLOG_COMMENT_MODES = ['off', 'users', 'everyone'];

const BLOG_COMMENT_NAME_MAX_LENGTH = 60;
const BLOG_COMMENT_MAX_LENGTH = 2000;

/** A comment with more links than this waits for moderation, whoever wrote it. */
const BLOG_COMMENT_MAX_LINKS = 2;

/** A comment sent sooner than this after the form was shown is a bot's: discarded. */
const BLOG_COMMENT_MIN_SECONDS = 3;

/** Comment rate limits, [hits, window in seconds], counting every comment sent. */
const BLOG_COMMENT_LIMITS = ['ip' => [5, 600], 'user' => [5, 600]];

/** Session key of the time the comment form was shown. */
const BLOG_FORM_SESSION_KEY = '_blog_form_at';

/** Name of the honeypot field: hidden from people, filled in by bots. */
const BLOG_HONEYPOT_FIELD = 'website';

/** Who may comment, from BLOG_COMMENTS (default off). Any other value is a mistake: it throws. */
function blog_comments_mode(): string
{
    $mode = config_get('BLOG_COMMENTS', 'off');
    if (!in_array($mode, BLOG_COMMENT_MODES, true)) {
        throw new UnexpectedValueException('BLOG_COMMENTS must be one of: ' . implode(', ', BLOG_COMMENT_MODES));
    }
    return $mode;
}

/**
 * true if $user (null: anonymous) may comment with $mode.
 *
 * @param array{id: int, email: string, role: ?string, second_factor: ?string}|null $user
 */
function blog_can_comment(string $mode, ?array $user): bool
{
    return match ($mode) {
        'everyone' => true,
        'users' => $user !== null,
        default => false,
    };
}

/** The address of a post from its title: lowercase ASCII letters and digits separated by single dashes. */
function blog_slugify(string $title): string
{
    $ascii = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $title);
    $slug = trim(preg_replace('/[^a-z0-9]+/', '-', is_string($ascii) ? $ascii : ''), '-');
    return rtrim(substr($slug, 0, 100), '-');
}

/**
 * Errors of a post's fields (validate_input() shape), empty if it can be saved. $id is the post being edited
 * (null for a new one), so its own slug is not a duplicate.
 *
 * @param array<string, mixed> $input
 * @return array<string, string>
 */
function blog_post_errors(array $input, ?int $id, ?PDO $pdo = null): array
{
    $errors = validate_input($input, [
        'title' => [validate_required(...), validate_length(?, max: 200)],
        'slug' => [
            validate_required(...),
            validate_length(?, max: 100),
            validate_pattern(?, '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'Use lowercase letters, digits and single dashes.'),
        ],
        'summary' => [validate_required(...), validate_length(?, max: 300)],
        'body' => [validate_required(...)],
        'status' => [validate_required(...), validate_in(?, BLOG_POST_STATUSES)],
    ]);
    $slug = validate_string($input, 'slug');
    if (!isset($errors['slug'])) {
        if (in_array($slug, BLOG_RESERVED_SLUGS, true)) {
            $errors['slug'] = 'This address is reserved.';
        } elseif (db_value('SELECT id FROM posts WHERE slug = ? AND id IS NOT ?', [$slug, $id], $pdo) !== null) {
            $errors['slug'] = 'Another post already uses this address.';
        }
    }
    return $errors;
}

/**
 * Creates ($id null) or updates a post and returns its id. published_at is set the first time it is published
 * and kept afterwards, also if it goes back to draft. Call it only with fields without blog_post_errors().
 *
 * @param array{title: string, slug: string, summary: string, body: string, status: string} $fields
 */
function blog_post_save(array $fields, ?int $id, int $now, ?PDO $pdo = null): int
{
    $values = [
        'title' => $fields['title'],
        'slug' => $fields['slug'],
        'summary' => $fields['summary'],
        'body' => $fields['body'],
        'status' => $fields['status'],
        'published' => $fields['status'] === 'published' ? $now : null,
        'now' => $now,
    ];
    if ($id === null) {
        db_run(
            'INSERT INTO posts (title, slug, summary, body, status, published_at, created_at, updated_at)
             VALUES (:title, :slug, :summary, :body, :status, :published, :now, :now)',
            $values,
            $pdo,
        );
        return db_last_id($pdo);
    }
    db_run(
        'UPDATE posts SET title = :title, slug = :slug, summary = :summary, body = :body, status = :status,
             published_at = coalesce(published_at, :published), updated_at = :now
         WHERE id = :id',
        [...$values, 'id' => $id],
        $pdo,
    );
    return $id;
}

/**
 * A post by id, any status, or null.
 *
 * @return array{id: int, slug: string, title: string, summary: string, body: string, status: string, published_at: ?int, created_at: int, updated_at: int}|null
 */
function blog_post(int $id, ?PDO $pdo = null): ?array
{
    return db_one('SELECT * FROM posts WHERE id = ?', [$id], $pdo);
}

/**
 * A published post by slug, or null: drafts are not public.
 *
 * @return array{id: int, slug: string, title: string, summary: string, body: string, status: string, published_at: ?int, created_at: int, updated_at: int}|null
 */
function blog_published_post(string $slug, ?PDO $pdo = null): ?array
{
    return db_one("SELECT * FROM posts WHERE slug = ? AND status = 'published'", [$slug], $pdo);
}

/**
 * A page of published posts, newest first, and the number of pages (at least 1).
 *
 * @return array{posts: list<array{id: int, slug: string, title: string, summary: string, published_at: int}>, pages: int}
 */
function blog_published_posts(int $page, ?PDO $pdo = null): array
{
    $total = db_value("SELECT count(*) FROM posts WHERE status = 'published'", [], $pdo);
    return [
        'posts' => db_all(
            "SELECT id, slug, title, summary, published_at FROM posts WHERE status = 'published'
             ORDER BY published_at DESC, id DESC LIMIT ? OFFSET ?",
            [BLOG_PER_PAGE, (max(1, $page) - 1) * BLOG_PER_PAGE],
            $pdo,
        ),
        'pages' => max(1, intdiv($total + BLOG_PER_PAGE - 1, BLOG_PER_PAGE)),
    ];
}

/**
 * The latest BLOG_FEED_SIZE published posts, newest first, with their body: the entries of the Atom feed.
 *
 * @return list<array{id: int, slug: string, title: string, summary: string, body: string, published_at: int, created_at: int, updated_at: int}>
 */
function blog_feed_posts(?PDO $pdo = null): array
{
    return db_all(
        "SELECT id, slug, title, summary, body, published_at, created_at, updated_at FROM posts WHERE status = 'published'
         ORDER BY published_at DESC, id DESC LIMIT ?",
        [BLOG_FEED_SIZE],
        $pdo,
    );
}

/**
 * The Atom feed (RFC 4287) of $posts, with absolute URLs built from $baseUrl (APP_URL). Each entry's id is a tag URI
 * made from the host, the day the post was created and its id, so it survives a change of slug or title.
 * The body is the HTML of blog_markdown(); xml:base lets readers resolve its local links.
 * Without posts, the feed is $now old.
 *
 * @param list<array{id: int, slug: string, title: string, summary: string, body: string, published_at: int, created_at: int, updated_at: int}> $posts
 */
function blog_feed_xml(array $posts, string $baseUrl, string $siteName, int $now): string
{
    $base = rtrim($baseUrl, '/');
    $host = (string) parse_url($base, PHP_URL_HOST);
    $date = static fn(int $time): string => gmdate('Y-m-d\TH:i:s\Z', $time);
    $updated = $posts === [] ? $now : max(array_map(static fn(array $p): int => max($p['updated_at'], $p['published_at']), $posts));

    $xml = xmlwriter_open_memory();
    xmlwriter_set_indent($xml, true);
    xmlwriter_start_document($xml, '1.0', 'UTF-8');
    xmlwriter_start_element($xml, 'feed');
    xmlwriter_write_attribute($xml, 'xmlns', 'http://www.w3.org/2005/Atom');
    xmlwriter_write_attribute($xml, 'xml:base', $base . '/');
    xmlwriter_write_element($xml, 'id', $base . '/blog');
    xmlwriter_write_element($xml, 'title', $siteName . ' · Blog');
    xmlwriter_write_element($xml, 'updated', $date($updated));
    xmlwriter_start_element($xml, 'author');
    xmlwriter_write_element($xml, 'name', $siteName);
    xmlwriter_end_element($xml);
    foreach ([['self', 'application/atom+xml', '/blog/feed.xml'], ['alternate', 'text/html', '/blog']] as [$rel, $type, $path]) {
        xmlwriter_start_element($xml, 'link');
        xmlwriter_write_attribute($xml, 'rel', $rel);
        xmlwriter_write_attribute($xml, 'type', $type);
        xmlwriter_write_attribute($xml, 'href', $base . $path);
        xmlwriter_end_element($xml);
    }
    foreach ($posts as $post) {
        xmlwriter_start_element($xml, 'entry');
        xmlwriter_write_element($xml, 'id', 'tag:' . $host . ',' . gmdate('Y-m-d', $post['created_at']) . ':blog/' . $post['id']);
        xmlwriter_write_element($xml, 'title', $post['title']);
        xmlwriter_start_element($xml, 'link');
        xmlwriter_write_attribute($xml, 'rel', 'alternate');
        xmlwriter_write_attribute($xml, 'type', 'text/html');
        xmlwriter_write_attribute($xml, 'href', $base . '/blog/' . $post['slug']);
        xmlwriter_end_element($xml);
        xmlwriter_write_element($xml, 'published', $date($post['published_at']));
        xmlwriter_write_element($xml, 'updated', $date(max($post['updated_at'], $post['published_at'])));
        xmlwriter_write_element($xml, 'summary', $post['summary']);
        xmlwriter_start_element($xml, 'content');
        xmlwriter_write_attribute($xml, 'type', 'html');
        xmlwriter_text($xml, blog_markdown($post['body']));
        xmlwriter_end_element($xml);
        xmlwriter_end_element($xml);
    }
    xmlwriter_end_element($xml);
    xmlwriter_end_document($xml);
    return xmlwriter_output_memory($xml);
}

/**
 * The blog's entries of /sitemap.xml (D41): /blog, updated with its latest post, and every published post.
 *
 * @return list<array{path: string, updated: ?int}>
 */
function blog_sitemap(?PDO $pdo = null): array
{
    $posts = db_all(
        "SELECT slug, max(updated_at, published_at) AS updated FROM posts WHERE status = 'published'
         ORDER BY published_at DESC, id DESC",
        [],
        $pdo,
    );
    $latest = $posts === [] ? null : max(array_column($posts, 'updated'));
    return [
        ['path' => '/blog', 'updated' => $latest],
        ...array_map(static fn(array $p): array => ['path' => '/blog/' . $p['slug'], 'updated' => $p['updated']], $posts),
    ];
}

/**
 * Every post, for the dashboard: newest first, with the number of published and pending comments.
 *
 * @return list<array{id: int, slug: string, title: string, status: string, published_at: ?int, updated_at: int, comments: int, pending: int}>
 */
function blog_all_posts(?PDO $pdo = null): array
{
    return db_all(
        "SELECT p.id, p.slug, p.title, p.status, p.published_at, p.updated_at,
                count(c.id) FILTER (WHERE c.status = 'published') AS comments,
                count(c.id) FILTER (WHERE c.status = 'pending') AS pending
         FROM posts p LEFT JOIN comments c ON c.post_id = p.id
         GROUP BY p.id ORDER BY p.updated_at DESC, p.id DESC",
        [],
        $pdo,
    );
}

/** Deletes a post and its comments. */
function blog_post_delete(int $id, ?PDO $pdo = null): void
{
    db_run('DELETE FROM posts WHERE id = ?', [$id], $pdo);
}

/**
 * HTML of a post body written in the reduced Markdown (D33). Everything is escaped first; then:
 * headings (# … ######, relative: the highest one used becomes h2, since the page title is the h1, and the others
 * follow it, so levels are never skipped after the title), paragraphs, "- " or "* " lists,
 * "1. " lists, "> " quotes, ``` code blocks, and inside text **bold**, *italic*, `code`, [links](url).
 * Raw HTML is never passed through; links only to http(s), mailto, local paths and anchors.
 */
function blog_markdown(string $text): string
{
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $text));
    $count = count($lines);
    $blocks = [];
    $headings = []; // index in $blocks => [level written, inner HTML]: their tags wait for the highest level used
    $i = 0;
    while ($i < $count) {
        $line = $lines[$i];
        if (trim($line) === '') {
            $i++;
        } elseif (str_starts_with($line, '```')) {
            $code = [];
            for ($i++; $i < $count && rtrim($lines[$i]) !== '```'; $i++) {
                $code[] = $lines[$i];
            }
            $i++; // the closing fence (or the end of the text)
            $blocks[] = '<pre><code>' . e(implode("\n", $code)) . '</code></pre>';
        } elseif (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $line, $m) === 1) {
            $headings[count($blocks)] = [strlen($m[1]), blog_markdown_inline($m[2])];
            $blocks[] = '';
            $i++;
        } elseif (str_starts_with($line, '>')) {
            $quote = [];
            for (; $i < $count && str_starts_with($lines[$i], '>'); $i++) {
                $quote[] = preg_replace('/^> ?/', '', $lines[$i]);
            }
            $blocks[] = '<blockquote>' . blog_markdown(implode("\n", $quote)) . '</blockquote>';
        } elseif (preg_match('/^\s*(?:[-*]|\d+[.)])\s+/', $line) === 1) {
            $ordered = preg_match('/^\s*\d+[.)]\s+/', $line) === 1;
            $pattern = $ordered ? '/^\s*\d+[.)]\s+(.*)$/' : '/^\s*[-*]\s+(.*)$/';
            $items = [];
            for (; $i < $count && preg_match($pattern, $lines[$i], $m) === 1; $i++) {
                $items[] = '<li>' . blog_markdown_inline($m[1]) . '</li>';
            }
            $tag = $ordered ? 'ol' : 'ul';
            $blocks[] = "<$tag>" . implode('', $items) . "</$tag>";
        } else {
            $paragraph = [];
            for (; $i < $count && trim($lines[$i]) !== '' && ($paragraph === [] || !blog_markdown_starts_block($lines[$i])); $i++) {
                $paragraph[] = trim($lines[$i]);
            }
            $blocks[] = '<p>' . blog_markdown_inline(implode("\n", $paragraph)) . '</p>';
        }
    }
    $shift = $headings === [] ? 0 : 2 - min(array_column($headings, 0));
    foreach ($headings as $index => [$written, $html]) {
        $level = min($written + $shift, 6);
        $blocks[$index] = "<h$level>$html</h$level>";
    }
    return implode("\n", $blocks);
}

/** true if $line starts a block other than a paragraph (it ends the paragraph before it). */
function blog_markdown_starts_block(string $line): bool
{
    return str_starts_with($line, '```')
        || str_starts_with($line, '>')
        || preg_match('/^(?:#{1,6}\s|\s*(?:[-*]|\d+[.)])\s+)/', $line) === 1;
}

/**
 * HTML of a line of Markdown text: `code`, [links](url), **bold**, *italic*. The text is escaped before anything else;
 * code spans and links are set aside first, so their content and URLs are never touched by the other rules.
 */
function blog_markdown_inline(string $text): string
{
    $aside = [];
    $keep = static function (string $html) use (&$aside): string {
        $aside[] = $html;
        return "\x00" . (count($aside) - 1) . "\x00";
    };
    $html = str_replace("\x00", '', $text)
        |> (static fn(string $s): string => preg_replace_callback('/`([^`]+)`/', static fn(array $m): string => $keep('<code>' . e($m[1]) . '</code>'), $s))
        |> e(...)
        |> (static fn(string $s): string => preg_replace_callback(
            '/\[([^\]]+)\]\(([^)\s]+)\)/',
            static function (array $m) use ($keep): string {
                $url = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                return blog_markdown_url_allowed($url)
                    ? $keep('<a href="' . e($url) . '">' . blog_markdown_emphasis($m[1]) . '</a>')
                    : $m[0];
            },
            $s,
        ))
        |> blog_markdown_emphasis(...);
    // Links may contain code spans: restore until nothing is left aside.
    while (str_contains($html, "\x00")) {
        $html = preg_replace_callback('/\x00(\d+)\x00/', static fn(array $m): string => $aside[(int) $m[1]], $html);
    }
    return $html;
}

/** **bold** and *italic* in text that is already escaped. */
function blog_markdown_emphasis(string $html): string
{
    return preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/s', '<strong>$1</strong>', $html)
        |> (static fn(string $s): string => preg_replace('/(?<![*\w])\*(?=\S)(.+?)(?<=\S)\*(?![*\w])/s', '<em>$1</em>', $s));
}

/** true for the link targets allowed in posts: http(s), mailto, local paths and anchors. Never javascript: or data:. */
function blog_markdown_url_allowed(string $url): bool
{
    return preg_match('#^(?:https?://|mailto:|/|\#)#i', $url) === 1 && preg_match('/[\x00-\x20\x7F]/', $url) !== 1;
}

/** HTML of a comment: plain text, escaped, paragraphs on blank lines and line breaks kept. Links are not clickable. */
function blog_comment_html(string $text): string
{
    $paragraphs = preg_split('/\n\s*\n/', trim(str_replace(["\r\n", "\r"], "\n", $text)));
    return implode("\n", array_map(
        static fn(string $p): string => '<p>' . nl2br(e(trim($p)), false) . '</p>',
        array_filter($paragraphs, static fn(string $p): bool => trim($p) !== ''),
    ));
}

/** Number of links in a comment's text (http://, https://, www.). */
function blog_comment_link_count(string $text): int
{
    return preg_match_all('#https?://|www\.#i', $text);
}

/**
 * true if a comment was sent by a bot: the honeypot field is filled in, or the form was never shown in this session
 * ($formAt null), or it was sent less than BLOG_COMMENT_MIN_SECONDS after it was shown.
 *
 * @param array<string, mixed> $input
 */
function blog_comment_is_spam(array $input, ?int $formAt, int $now): bool
{
    return validate_string($input, BLOG_HONEYPOT_FIELD) !== ''
        || $formAt === null
        || $now - $formAt < BLOG_COMMENT_MIN_SECONDS;
}

/**
 * Status of a new comment: anonymous comments, and comments with too many links, wait for moderation.
 *
 * @param array{id: int, email: string, role: ?string, second_factor: ?string}|null $user
 */
function blog_comment_status(?array $user, string $body): string
{
    return $user === null || blog_comment_link_count($body) > BLOG_COMMENT_MAX_LINKS ? 'pending' : 'published';
}

/** Errors of a comment's fields (validate_input() shape). @return array<string, string> */
function blog_comment_errors(array $input): array
{
    return validate_input($input, [
        'name' => [validate_required(...), validate_length(?, max: BLOG_COMMENT_NAME_MAX_LENGTH)],
        'body' => [validate_required(...), validate_length(?, max: BLOG_COMMENT_MAX_LENGTH)],
    ]);
}

/** Stores a comment and returns its id. */
function blog_comment_add(int $postId, ?int $userId, string $name, string $body, string $status, int $now, ?PDO $pdo = null): int
{
    db_run(
        'INSERT INTO comments (post_id, user_id, author_name, body, status, created_at) VALUES (?, ?, ?, ?, ?, ?)',
        [$postId, $userId, trim($name), trim($body), $status, $now],
        $pdo,
    );
    return db_last_id($pdo);
}

/**
 * A comment by id, or null.
 *
 * @return array{id: int, post_id: int, user_id: ?int, author_name: string, body: string, status: string, created_at: int}|null
 */
function blog_comment(int $id, ?PDO $pdo = null): ?array
{
    return db_one('SELECT * FROM comments WHERE id = ?', [$id], $pdo);
}

/**
 * The published comments of a post, oldest first.
 *
 * @return list<array{id: int, user_id: ?int, author_name: string, body: string, created_at: int}>
 */
function blog_comments(int $postId, ?PDO $pdo = null): array
{
    return db_all(
        "SELECT id, user_id, author_name, body, created_at FROM comments
         WHERE post_id = ? AND status = 'published' ORDER BY created_at, id",
        [$postId],
        $pdo,
    );
}

/**
 * Comments for moderation: every pending one, then the latest $recent published ones, newest first, with their post.
 *
 * @return list<array{id: int, post_id: int, author_name: string, body: string, status: string, created_at: int, slug: string, title: string}>
 */
function blog_comments_for_moderation(int $recent = 50, ?PDO $pdo = null): array
{
    $select = 'SELECT c.id, c.post_id, c.author_name, c.body, c.status, c.created_at, p.slug, p.title
               FROM comments c JOIN posts p ON p.id = c.post_id';
    return [
        ...db_all("$select WHERE c.status = 'pending' ORDER BY c.created_at DESC, c.id DESC", [], $pdo),
        ...db_all("$select WHERE c.status = 'published' ORDER BY c.created_at DESC, c.id DESC LIMIT ?", [$recent], $pdo),
    ];
}

/** Publishes a pending comment. */
function blog_comment_approve(int $id, ?PDO $pdo = null): void
{
    db_run("UPDATE comments SET status = 'published' WHERE id = ?", [$id], $pdo);
}

/** Deletes a comment. */
function blog_comment_delete(int $id, ?PDO $pdo = null): void
{
    db_run('DELETE FROM comments WHERE id = ?', [$id], $pdo);
}

/**
 * The rate limits of a comment (BLOG_COMMENT_LIMITS): per IP and, for a registered user, per account.
 *
 * @return array<string, array{key: string, limit: int, window: int}>
 */
function blog_comment_limits(string $ip, ?int $userId): array
{
    $keys = ['ip' => 'blog-comment:ip:' . ratelimit_ip($ip)];
    if ($userId !== null) {
        $keys['user'] = "blog-comment:user:$userId";
    }
    return auth_limits($keys, BLOG_COMMENT_LIMITS);
}
