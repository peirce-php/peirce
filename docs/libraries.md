# Libraries

The libraries in `lib/` only define functions, each with its library's prefix.
`bootstrap.php` loads them; `lib/test.php` and `lib/cli.php` are loaded only by the CLI.
Errors are never hidden: functions throw exceptions, which reach the global handler.

## config

Configuration from environment variables (12-factor).

### `config_get(string $name, ?string $default = null): string`

Value of the variable `$name`. Looks in `$_SERVER` first (where FrankenPHP puts the variables
of the Caddyfile's `env` directive), then in the process environment. An empty string counts as missing.
With no value and no default it throws `RuntimeException`: missing configuration is never hidden.

```php
$path = config_get('DB_PATH', config_root() . '/database.sqlite');
$key = config_get('APP_KEY'); // required
```

### `config_root(): string`

Project root (the directory that contains `bootstrap.php`).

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

## errors

Handlers registered by `bootstrap.php`; there is no need to call them. Users only get a generic page,
the details go to the logs.

| Function | Role |
|----------|------|
| `errors_handle_error()` | turns warnings and notices into `ErrorException`, respecting `error_reporting()` and `@` |
| `errors_handle_exception()` | logs; over HTTP a 500 page, from the CLI a message on stderr and exit 1 |
| `errors_handle_shutdown()` | fatal errors → log and 500 page; over HTTP it logs the outcome of every request |
| `errors_respond_500()` | discards the output produced so far, sets status 500 and prints `errors_page()` |
| `errors_page(): string` | `views/500.php` inside the default layout |

## db

SQLite connection.

### `db_connection(): PDO`

The process's connection, opened on the first call and then reused. The file comes from `DB_PATH`
(default `database.sqlite` in the project root).

### `db_connect(string $path): PDO`

Opens a new connection with the framework's settings: exceptions on errors, associative fetch,
native prepared statements, `journal_mode=WAL`, `foreign_keys=ON`, `busy_timeout=5000`.
Use it when you need a connection other than the process's (tests, CLI).

```php
$stmt = db_connection()->prepare('SELECT id, title FROM posts WHERE id = ?');
$stmt->execute([$id]);
$post = $stmt->fetch(); // ['id' => …, 'title' => …] or false
```

Always use prepared queries: never concatenate values into SQL.
