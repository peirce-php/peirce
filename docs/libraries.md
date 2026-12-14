# Libraries

The libraries in `lib/` only define functions, each with its library's prefix.
`bootstrap.php` loads them; `lib/cli.php`, `lib/migrate.php` and `lib/test.php` are loaded only by the CLI.
Errors are never hidden: functions throw exceptions, which reach the global handler.

## config

Configuration from environment variables (12-factor).

### `config_get(string $name, ?string $default = null): string`

Value of the variable `$name`. Looks in `$_SERVER` first (where FrankenPHP puts the variables
of the Caddyfile's `env` directive), then in the process environment. An empty string counts as missing.
With no value and no default it throws `RuntimeException`: missing configuration is never hidden.

```php
$path = config_get('DB_PATH', config_root() . '/' . PEIRCE_APP . '.sqlite');
$key = config_get('APP_KEY'); // required
```

### `config_root(): string`

Project root (the directory that contains `bootstrap.php` and `app.php`).

### `config_app(string $name): string`

Returns `$name` (`PEIRCE_APP`) after checking it: lowercase letters, digits and dashes, starting with a letter, since it
names the database file. Otherwise it throws `LogicException`. The bootstrap calls it.

### `config_pages(array $pages, array $modules): array`

Returns `$pages` (`PEIRCE_PAGES`: path => file in `views/`) after checking it: each path is `/` or lowercase segments
(`/legal/privacy`), each file a `.php` name directly in `views/`, and no path starts with the name of a module in
`$modules`, which would take it. Otherwise it throws `LogicException`. The bootstrap calls it.

### `config_is_development(): bool`

`true` only with `APP_ENV=development` (the development `.env` sets it, D39). Without `APP_ENV` the environment is production, so a
forgotten variable never exposes development pages; any value other than `development` or `production` throws.

```php
if (config_is_development()) { /* the styleguide, debugging aids… */ }
```


### `config_env_parse(string $text): array`

The variables of an env file, name => value (D39): one `NAME=value` per line, `#` comment lines, an optional `export `
prefix, a value optionally in single or double quotes. No interpolation, no escapes, no multi-line values, no comment
after a value, no spaces around `=`. A malformed line or a repeated name throws, with the line number but not the value.
Only the CLI uses it, to read `.env`.

```php
config_env_parse("APP_ENV=development\nMAIL_FROM='Blog <noreply@example.com>'\n");
// ['APP_ENV' => 'development', 'MAIL_FROM' => 'Blog <noreply@example.com>']
```

### `config_module(string $root, string $name): array`

The manifest of a module, `modules/<name>/module.php` (D38): `['requires' => [...], 'test_env' => [...]]`, both keys
optional. A missing file or a wrong value throws. Read by the CLI and the test server, never by requests.

### `config_module_order(array $modules, callable $manifest): array`

`$modules` with every module they require, each after the modules it needs: the order of `PEIRCE_MODULES`.
`$manifest` gives the manifest of a module (usually `fn($m) => config_module($root, $m)`). A cycle throws.

```php
config_module_order(['blog'], static fn(string $m): array => config_module(config_root(), $m));
// ['auth', 'dashboard', 'blog']
```
### `config_modules(array $modules): array`

Returns `$modules` (the `PEIRCE_MODULES` list) after checking it: each name is lowercase letters, digits and dashes,
starting with a letter, and appears once, since the names become directories and URL prefixes (D29).
Otherwise it throws `LogicException`. The bootstrap calls it before loading the modules.

```php
foreach (config_modules(PEIRCE_MODULES) as $module) { /* … */ }
```

## log

Logs as a stream: JSON on stderr through `frankenphp_log`, both in the server and from the CLI. Never log files.

### `log_info(string $message, array $context = []): void`
### `log_warning(string $message, array $context = []): void`
### `log_error(string $message, array $context = []): void`

Write a log line at the given level; the keys of `$context` become fields of the JSON.

```php
log_info('Post published', ['post_id' => $id]);
// {"level":"info","msg":"Post published","post_id":42,...}
```

### `log_exception_context(Throwable $throwable): array`

Log fields for an exception: `exception` (class), `file`, `line` and, if present, `previous` with the cause.

### `log_security(string $event, array $context = []): void`

Logs a security event (ASVS 16.3): the message `Security event: <event>`, the field `event`, and over HTTP the client's
`ip`, the `method` and the `path` (never the query string). Events ending in `.failed` or `.denied` are at `warn`
level, the others at `info`. Name events `<area>.<what>[.<outcome>]`; the framework's are listed in
[Security](security.md#logging). Never put passwords, tokens or email addresses in `$context`: use a user id, or
`log_account()`.

```php
log_security('blog.post.deleted', ['user' => $userId, 'post' => $id]);
// {"level":"info","msg":"Security event: blog.post.deleted","event":"blog.post.deleted","ip":"203.0.113.9",...}
```

### `log_account(string $email): string`

A stable, short pseudonym of an email address for the log: the first 16 hexadecimal characters of the SHA-256 of the
trimmed, lowercase address. The same account always gives the same value, so failed logins can be correlated without
the address being in the log.

## http

HTTP request and response. Functions that read the request accept the values as a parameter,
so they can be tested without a server.

### `http_path(string $uri): string`

Path of the URI without query string or fragment; `"/"` if missing. `http_path('/about?x=1')` → `'/about'`.

### `http_segment(string $path): string`

First segment of the path: `''` for `/`, `'blog'` for `/blog/2026/post`. It is the value of the front controller's switch.

### `http_method(?array $server = null): string`

Request method, uppercase (default `GET`). With no argument it reads `$_SERVER`.

### `http_wants_fragment(array $server): bool`

`true` only if `HX-Request` is `true` and `HX-Request-Type` is `partial` (htmx 4).
`full` requests (boosted links, `hx-select`) and requests without the headers get the whole page.

### `http_is_local_path(string $url): bool`

`true` if `$url` is a path on the same site: it starts with `/` not followed by `/` or `\` and contains
no control characters. Blocks open redirects (`//evil.example`, `https://…`) and header injection.

### `http_redirect(string $path, int $status = 303, ?array $server = null): never`

Redirects to a local path and ends the request. Throws `InvalidArgumentException` if the path is not local.
The default `303` makes the browser follow up a POST with a GET.
For htmx requests it answers `204` with `HX-Location`, because a 3xx would be followed inside the AJAX request.

```php
if (http_method() === 'POST') {
    // … save …
    http_redirect('/dashboard');
}
```

### `http_client_ip(array $server): string`

The client's IP address: `REMOTE_ADDR`, the address of the connection FrankenPHP received.
Throws `UnexpectedValueException` if it is missing or not an IP (a CLI script has no client).

## errors

Handlers registered by `bootstrap.php`; there is no need to call them. Users only get a generic page,
the details go to the logs.

| Function | Role |
|----------|------|
| `errors_handle_error()` | turns warnings and notices into `ErrorException`, respecting `error_reporting()` and `@` |
| `errors_handle_exception()` | logs; over HTTP a 500 page, from the CLI a message on stderr and exit 1 |
| `errors_handle_shutdown()` | fatal errors → log and 500 page; over HTTP it logs the outcome of every request |
| `errors_respond_500()` | `errors_respond(500, '500.php')` |
| `errors_respond(int $status, string $view)` | discards the output produced so far, sets `$status` and prints `errors_page()` (only the fragment for a partial htmx request) |
| `errors_page(string $view = '500.php', bool $fragment = false): string` | a page of `views/` inside the default layout, or alone with `$fragment` |

## sess

Sessions in SQLite, without PHP's session extension (D21). The prefix is `sess_` because PHP's own
`session_*` functions already exist.

The front controller loads the session into `$g_session` before routing and saves it at the end of the request,
also when a page ends with `http_redirect()`. Pages read it and change it through these functions, which take it
by reference:

```php
if (http_method() === 'POST') {
    sess_set($g_session, 'theme', $_POST['theme'] === 'dark' ? 'dark' : 'light');
    http_redirect('/settings');
}

$theme = sess_get($g_session, 'theme', 'light');
```

How it works:

- the cookie is `__Host-sid` (`Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`), with a random 32-byte token;
  the database stores only its SHA-256;
- data is stored as JSON: only scalars, arrays and `null`;
- no cookie and no database row until something is stored;
- a session expires after `SESSION_IDLE_TIMEOUT` seconds without requests (default 7200) and in any case
  `SESSION_LIFETIME` seconds after it was created or regenerated (default 43200);
- expired sessions are deleted when they are used and, once every hundred requests, all together;
- a response that carries a session (a cookie sent, or data in it) gets `Cache-Control: no-store`, so no cache keeps
  a page with someone's data or CSRF token; pages without a session can be cached.

### `sess_get(array $session, string $key, mixed $default = null): mixed`

A value from the session, or `$default`.

### `sess_set(array &$session, string $key, mixed $value): void`

Stores a JSON-serializable value.

### `sess_forget(array &$session, string $key): void`

Removes a value.

### `sess_regenerate(array &$session): void`

Gives the session a new token, deletes the old one and drops the CSRF token; the absolute lifetime restarts.
Call it on login, logout and every privilege change (session fixation).

### `sess_destroy(array &$session): void`

Empties the session, deletes it and clears the cookie.

### Lower-level functions

Used by the front controller and the tests.

| Function | What it does |
|----------|--------------|
| `sess_load(?string $cookie, int $now, ?PDO $pdo = null): array` | the session of a cookie token, or an empty one |
| `sess_save(array $session, int $now, ?PDO $pdo = null): array` | writes it (or deletes it if empty) and returns it updated |
| `sess_cookie(array $session): ?string` | the `Set-Cookie` value the response needs, or `null` |
| `sess_respond(array $session, int $now): void` | save + cookie + occasional cleanup, at shutdown |
| `sess_gc(int $now, ?PDO $pdo = null): int` | deletes expired sessions |
| `sess_settings(): array` | `['idle' => …, 'lifetime' => …]` from the environment |
| `sess_new_token()`, `sess_token_valid()`, `sess_key()` | token generation, format check, database key (SHA-256) |

## security

Output escaping and CSRF protection (D22). The security headers are set by the Caddyfile.

### `e(string|int|float|null $value): string`

Escapes a value for HTML text and quoted attributes (`htmlspecialchars` with `ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5`).
It is the only function without a library prefix, because it is in every view. Escape everything you print:

```php
<h1><?= e($post['title']) ?></h1>
<a href="/blog/<?= e($post['slug']) ?>">Read</a>
```

### CSRF

Every request with a method other than GET, HEAD or OPTIONS is checked by the front controller before the page runs;
if the check fails the answer is 403. A request passes only if:

- it does not come from another site: when the browser sends `Sec-Fetch-Site`, it must be `same-origin`;
- it carries the session's token, in the `_csrf` field or in the `X-CSRF-Token` header.

In forms, print the field:

```php
<form method="post">
    <?= csrf_field($g_session) ?>
    …
</form>
```

For htmx there is nothing to do: once the session has a token, the layout adds
`hx-headers:inherited='{"X-CSRF-Token": "…"}'` to `<html>` and htmx sends it on every request.
A page that sends non-GET htmx requests but has no form must create the token once with `csrf_token($g_session)`.

| Function | What it does |
|----------|--------------|
| `csrf_token(array &$session): string` | the session's token, created on first use |
| `csrf_field(array &$session): string` | `<input type="hidden" name="_csrf" value="…">` |
| `csrf_htmx_attribute(array $session): string` | the `hx-headers:inherited` attribute for `<html>`, or `''` without a token |
| `csrf_request_valid(array $session, array $server, array $post): bool` | the check run by the front controller |

## validate

Input validation with pure functions. Bad input is not a bug: validation returns messages to show next to the fields,
it never throws.

A **rule** is a callable `(string $value): ?string` that returns an error message or `null`.
Every rule except `validate_required()` accepts the empty string, so a field is optional unless it is required.
Rules with parameters are bound with partial application (`validate_length(?, min: 15)`).

```php
$errors = [];
if (http_method() === 'POST') {
    $errors = validate_input($_POST, [
        'email' => [validate_required(...), validate_email(...)],
        'password' => [validate_required(...), validate_length(?, min: 15, max: 1024)],
        'slug' => [validate_pattern(?, '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'Use lowercase letters, digits and dashes.')],
    ]);
    if ($errors === []) {
        $email = validate_string($_POST, 'email');
        // … save, flash, redirect …
    }
}
```

In the form, mark the field and show its message (the styles are in `lib/css/peirce.css`):

```php
<input id="email" name="email" type="email" value="<?= e(validate_string($_POST, 'email')) ?>"
    <?= isset($errors['email']) ? 'aria-invalid="true" aria-describedby="email-error"' : '' ?>>
<?php if (isset($errors['email'])): ?>
<small id="email-error"><?= e($errors['email']) ?></small>
<?php endif ?>
```

### `validate_input(array $input, array $rules): array`

Validates `$input` (usually `$_POST`) against `$rules` (field => list of rules) and returns `field => message`
with the first error of each field; `[]` means valid. A missing field counts as `''`.
A value that is not a string (an array sent as `name[]`) or not valid UTF-8 gets `This value is not valid.` before any rule.

### `validate_string(array $input, string $field): string`

The field as a string, `''` if it is missing or not a string. Read values with it, so an array never reaches
code that expects a string.

### Rules

| Rule | Passes when |
|------|-------------|
| `validate_required(string $value)` | the value contains something other than whitespace |
| `validate_email(string $value)` | `FILTER_VALIDATE_EMAIL` accepts it and it is at most 254 characters |
| `validate_length(string $value, int $min = 0, ?int $max = null)` | it has between `$min` and `$max` characters (not bytes) |
| `validate_integer(string $value, ?int $min = null, ?int $max = null)` | it is a plain whole number (`42`, `-3`; not `4.2`, `+4`, `1e3`), in range |
| `validate_in(string $value, array $allowed)` | it is exactly one of `$allowed` |
| `validate_pattern(string $value, string $pattern, string $message = …)` | it matches the PCRE `$pattern` (anchor it with `^…$`) |

A rule of your own is any callable with the same shape:

```php
$notReserved = static fn(string $v): ?string => in_array($v, ['admin', 'root'], true) ? 'This name is reserved.' : null;
```

## flash

Messages that survive a redirect: a page stores them in the session, the next page shown with the layout prints them
once at the top of `<main>` and removes them. A partial htmx response has no layout, so it leaves them in place.

```php
if (http_method() === 'POST' && $errors === []) {
    // … save …
    flash_set($g_session, 'success', 'Your password was changed.');
    http_redirect('/account');
}
```

Each message becomes `<p role="status" data-variant="info | success | danger">`, escaped; screen readers announce it.

| Function | What it does |
|----------|--------------|
| `flash_set(array &$session, string $type, string $message): void` | adds a message; `$type` is `info`, `success` or `danger` (anything else throws) |
| `flash_take(array &$session): array` | the pending messages (`list<array{type, message}>`), removed from the session |
| `flash_peek(array $session): array` | the pending messages, left in place |
| `flash_render(array &$session): string` | the HTML of the pending messages, removed from the session; used by the layout |

## ratelimit

Rate limiting in SQLite (D25): a fixed-window counter per key, in the `rate_limits` table (core migration),
so every process sees the same counts. The page chooses the keys and what counts as a hit; keys are stored as their
SHA-256, so the table holds no email addresses or IPs.

Check before doing the work the limit protects, count after:

```php
$ip = 'login:ip:' . ratelimit_ip(http_client_ip($_SERVER));
$retryAfter = ratelimit_retry_after($ip, 50, time());
if ($retryAfter > 0) {
    ratelimit_deny($retryAfter); // 429 + Retry-After, the page stops
}
if (!auth_password_verify($password, $user['password_hash'] ?? null)) {
    ratelimit_hit($ip, 900, time()); // a failed attempt, window of 15 minutes
}
```

A window starts with the first hit and lasts `$window` seconds; when it ends the count starts again from zero.
The trade-off of fixed windows: a client can make up to twice the limit across the end of a window.

| Function | What it does |
|----------|--------------|
| `ratelimit_hit(string $key, int $window, int $now, ?PDO $pdo = null): int` | records a hit and returns the hits in the current window; also deletes every expired counter |
| `ratelimit_retry_after(string $key, int $limit, int $now, ?PDO $pdo = null): int` | `0` while the key has fewer than `$limit` hits, otherwise the seconds until its window ends |
| `ratelimit_clear(string $key, ?PDO $pdo = null): void` | forgets a key (e.g. an account's failures after a successful login) |
| `ratelimit_ip(string $ip): string` | the part of an address to limit: IPv4 as is, IPv6 as its `/64` network |
| `ratelimit_deny(int $retryAfter): never` | discards the output, sends `429` with `Retry-After` and `views/429.php` |
| `ratelimit_id(string $key): string` | the database id of a key (SHA-256) |

## view

Views are plain PHP files: there is no template engine. Every page shown with the layout sets two variables of the
front controller's contract, which the layout prints in `<head>` (Lighthouse SEO needs both on every page):

```php
<?php

declare(strict_types=1);

$g_title = 'About';                          // <title>About · My Blog</title>
$g_description = 'Who writes this blog.';    // <meta name="description" …>
?>
<h1>About</h1>
```

A page that forgets one of them makes the layout throw `LogicException` (a 500 with the details in the log):
the mistake shows up at once instead of becoming a page that fails Lighthouse quietly. Fragments sent to partial htmx
requests have no layout, so they need neither.

| Function | What it does |
|----------|--------------|
| `view_title(?string $title): string` | `"$title · site name"`; throws if the title is missing or blank |
| `view_description(?string $description): string` | the description; throws if it is missing or blank |
| `view_site_name(): string` | `APP_NAME`, or the project's name (`PEIRCE_APP`: `my-blog` → `My blog`) |
| `view_render(string $file, array $vars = []): string` | the output of a view file that sees only `$vars`, not the caller's variables |
| `view_asset(string $path): string` | `"$path?v=<mtime>"` for a file in `public/`; throws if the file is missing or the path leaves `public/` |

`view_asset()` is how a page links a static file. `Caddyfile.common` caches `/css/*` and `/js/*` for a year (`immutable`),
so their URLs must change when the files change: the version is the file's modification time.

```php
<link rel="stylesheet" href="<?= e(view_asset('/css/style.css')) ?>">
<script src="<?= e(view_asset('/js/htmx.min.js')) ?>" defer></script>
```

`view_render()` is for partials, such as a list row that is part of a page and also sent alone to htmx:

```php
<?php foreach ($posts as $post): ?>
<?= view_render(__DIR__ . '/views/post-row.php', ['post' => $post]) ?>
<?php endforeach ?>
```

The file cannot read or overwrite the page's variables (`$g_session` included); if it throws, its partial output is
discarded. Never build `$file` from request data.

## mail

Sending email with our own SMTP client on PHP streams (D26). The mail server is a backing service configured by `MAIL_URL`:

| `MAIL_URL` | Transport |
|------------|-----------|
| `smtp://user:password@host:587` | STARTTLS, required: a server that does not offer it gets nothing, credentials included |
| `smtp://localhost:1025` | clear text, allowed only to `localhost`, `127.0.0.0/8` and `::1` (Mailpit in development) |
| `smtps://user:password@host:465` | TLS from the start |
| `log://` | nothing is sent: recipient, subject and text go to the log. Development and CI only: never in production, where reset links would end up in the logs |

Certificates are always verified. Special characters in the user or password are percent-encoded (`@` → `%40`).
The sender is `MAIL_FROM` (an address), with `APP_NAME` as display name.

An email is made of views, like a page: the text version is required, the HTML version is optional and is wrapped in
`views/_email.php` (inline styles, since mail clients ignore stylesheets).

```php
$vars = ['name' => $user['name'], 'link' => $resetUrl];
mail_send(
    $user['email'],
    'Reset your password',
    view_render(__DIR__ . '/views/emails/reset.txt.php', $vars),   // plain text: no e()
    view_render(__DIR__ . '/views/emails/reset.html.php', $vars),  // HTML: e() on every value
);
```

### `mail_send(string $to, string $subject, string $text, ?string $html = null): void`

Builds the message and delivers it according to `MAIL_URL`. Throws if a variable is missing, an address is invalid,
the subject contains a line break, or the server refuses any step (the error carries the server's reply,
never the credentials).

### Lower-level functions

| Function | What it does |
|----------|--------------|
| `mail_config(string $url): array` | parses `MAIL_URL`: transport, TLS mode (`implicit`, `starttls`, `none`), host, port, credentials |
| `mail_message(string $from, string $fromName, string $to, string $subject, string $text, ?string $html, int $now): string` | the whole MIME message, CRLF line endings, base64 bodies, encoded headers |
| `mail_smtp_send(array $config, string $from, string $to, string $message): void` | the SMTP dialogue: EHLO, STARTTLS, AUTH PLAIN, envelope, data, QUIT |
| `mail_address(string $address): string` | the address if it is valid and has no line breaks (header injection), otherwise throws |
| `mail_is_loopback(string $host): bool` | `localhost`, `127.0.0.0/8` or `::1` |

## sitemap

The sitemap of the site, served by the front controller at `/sitemap.xml` (`views/sitemap.php`, D41): the core pages of
`PEIRCE_PAGES`, then the URLs of every module in `PEIRCE_MODULES` that defines `<module>_sitemap()` (dashes become
underscores: `photo-gallery` → `photo_gallery_sitemap()`). A module adds its public pages with such a function:

```php
/** @return list<array{path: string, updated: ?int}> */
function shop_sitemap(?PDO $pdo = null): array
{
    return array_map(static fn(array $p): array => ['path' => '/shop/' . $p['slug'], 'updated' => $p['updated_at']],
        db_all('SELECT slug, updated_at FROM products WHERE visible = 1', [], $pdo));
}
```

Pages behind login do not belong there. URLs are absolute, built from `APP_URL`. To announce the sitemap to
crawlers, add `Sitemap: https://your-domain/sitemap.xml` to `public/robots.txt` (an absolute URL, so it is not written
for you).

| Function | What it does |
|----------|--------------|
| `sitemap_entries(array $pages, array $modules, ?PDO $pdo = null): array` | the core pages, then the entries of the modules' sitemap functions; a path that is not local throws |
| `sitemap_xml(array $entries, string $baseUrl): string` | the sitemap XML: `<loc>` absolute, `<lastmod>` in UTC when known |


## qr

QR codes drawn on the server as SVG (`lib/qr.php`): no JavaScript, no image library, no external service. Byte mode,
error correction level M, versions 1 to 10, so up to 213 bytes: links and `otpauth://` URIs. The profile uses it for
authenticator apps (D45).

### `qr_svg(string $data, string $label): string`

An inline `<svg>` of the code, with a quiet zone of 4 modules and `role="img"` with `$label` as its accessible name.
It has no width or height: size it with CSS. Throws `LengthException` beyond 213 bytes.

```php
<figure class="max-w-56"><?= qr_svg('https://example.com/', 'QR code of our address') ?></figure>
```

### `qr_matrix(string $data, ?int $mask = null): array`

The modules, row by row (`true` is dark), without the quiet zone: the smallest version that fits, and the mask with
the lowest penalty unless `$mask` (0-7) is given. The lower-level steps are functions too (`qr_version()`,
`qr_codewords()`, `qr_reed_solomon()`, `qr_function_patterns()`, `qr_place()`, `qr_apply_mask()`, `qr_format()`,
`qr_penalty()`); the tests compare the result with an independent encoder.

## db

SQLite access: one connection per process, prepared queries only.

Every query function takes the SQL, its parameters and, optionally, the connection (default `db_connection()`).
Parameters are positional (`[1, 'x']` for `?`) or named (`['id' => 1]` for `:id`, with or without the colon).
Each value is bound with its type: `int` and `bool` as integers, `null` as NULL, everything else as text
(PDO has no float type: SQLite's type affinity still compares it correctly with `REAL` columns).
Values never end up inside the SQL: never concatenate them into it.

### `db_all(string $sql, array $params = [], ?PDO $pdo = null): array`

Every row, as a list of associative arrays.

```php
$posts = db_all('SELECT id, title FROM posts WHERE draft = ? ORDER BY id DESC LIMIT ?', [false, 10]);
```

### `db_one(string $sql, array $params = [], ?PDO $pdo = null): ?array`

The first row, or `null` if there is none.

```php
$post = db_one('SELECT * FROM posts WHERE id = :id', ['id' => $id]);
if ($post === null) {
    http_response_code(404);
}
```

### `db_value(string $sql, array $params = [], ?PDO $pdo = null): mixed`

The first column of the first row, or `null` if there is no row.

```php
$count = db_value('SELECT COUNT(*) FROM posts');
```

### `db_run(string $sql, array $params = [], ?PDO $pdo = null): int`

Runs a statement that changes data and returns the number of affected rows.

### `db_last_id(?PDO $pdo = null): int`

Id of the last row inserted on the connection.

```php
db_run('INSERT INTO posts (title) VALUES (?)', [$title]);
$id = db_last_id();
```

### `db_transaction(callable $fn, ?PDO $pdo = null): mixed`

Runs `$fn` inside a transaction and returns its result: commit if it ends normally, rollback and rethrow if it throws.
`$fn` receives the connection. It starts with `BEGIN IMMEDIATE`, which takes the write lock up front:
with SQLite this avoids the deadlock of two transactions that both read first and then both try to write.
Nested transactions throw `LogicException`.

```php
$postId = db_transaction(static function (PDO $tx) use ($title, $tags): int {
    db_run('INSERT INTO posts (title) VALUES (?)', [$title], $tx);
    $id = db_last_id($tx);
    foreach ($tags as $tag) {
        db_run('INSERT INTO post_tags (post_id, tag) VALUES (?, ?)', [$id, $tag], $tx);
    }
    return $id;
});
```

### `db_backup(string $file, ?PDO $pdo = null): void`

Copies the database into the new file `$file` with `VACUUM INTO`: the copy is consistent even while other processes
write, and compacted. Throws if `$file` exists. `peirce backup` uses it (see [CLI](cli.md#peirce-backup)).

```php
db_backup('/srv/myblog/shared/backups/myblog-20261213T030000Z.sqlite');
```

### `db_query(string $sql, array $params = [], ?PDO $pdo = null): PDOStatement`

Prepares and executes a query with typed binding; the functions above are built on it.
Use it directly only when you need the statement itself (e.g. to iterate over a large result row by row).

### `db_connection(): PDO`

The process's connection, opened on the first call and then reused, to the file `db_path()` gives.

### `db_path(): string`

The database file: `DB_PATH`, or `<PEIRCE_APP>.sqlite` in the project root (`myblog.sqlite` for `peirce new myblog`).

### `db_connect(string $path): PDO`

Opens a new connection with the framework's settings: exceptions on errors, associative fetch,
native prepared statements, `journal_mode=WAL`, `foreign_keys=ON`, `busy_timeout=5000`.
Use it when you need a connection other than the process's (tests, CLI).
