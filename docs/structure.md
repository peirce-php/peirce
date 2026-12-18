# Structure

```
app.php            the project's configuration: name, modules, core pages
public/index.php   front controller: the only HTTP entry point
bootstrap.php      loads the libraries, app.php and the modules' functions, registers the error handlers (HTTP and CLI)
lib/               framework libraries: function definitions only; lib/css/peirce.css the framework styles
input.css          Tailwind source of the application, which imports lib/css/peirce.css
modules/           modules (see modules.md): functions, pages, views, migrations
views/             core pages; _layout.php is the layout, _head.php the start of every page (shared by the layouts),
                   sitemap.php the /sitemap.xml of the site,
                   403.php, 404.php, 429.php and 500.php the error pages
peirce             project CLI
VERSION            the framework's version
peirce.lock        in a generated project: the framework's version and the SHA-256 of every framework file
migrations/        core database migrations (numbered SQL files)
seeds/             the application's seeds (see seeds.md)
tests/             tests, mirroring the structure of the code
docs/              this documentation
Caddyfile.common   the server rules shared by both configurations: compression, security headers and CSP, asset caching
Caddyfile.dev      development configuration: localhost, hot reload
Caddyfile          production configuration: APP_DOMAIN with automatic HTTPS, HSTS, www redirect, no admin API, PHP errors never displayed
```

## Project configuration: `app.php`

What the application is, written by `peirce new` and owned by the project (D35); what changes between deploys is in
environment variables instead (see [Configuration](#configuration)).

```php
const PEIRCE_APP = 'myblog';                             // database myblog.sqlite, site name "Myblog" without APP_NAME
const PEIRCE_MODULES = ['auth', 'dashboard', 'blog'];   // see Modules
const PEIRCE_PAGES = [                                   // core pages: exact path => file in views/
    '/' => 'home.php',
    '/about' => 'about.php',
];
```

To add a page, write `views/contact.php` and add `'/contact' => 'contact.php'`. A path cannot start with a module's
name (the module would take it): the bootstrap refuses it.

## Framework files and application files

A project has two kinds of files (D34, D35). *Framework files* are not edited in a project: a framework update
replaces them, as Composer replaces `vendor/`. *Application files* belong to the project and an update never
overwrites them.

| Framework | Application |
|-----------|-------------|
| `lib/` (with `lib/css/peirce.css`), `peirce`, `bootstrap.php` | `app.php` |
| `VERSION`, `public/index.php`, `public/js/htmx.min.js` | `modules/` (as starter kits are: copied, then the project's) |
| core `migrations/` | `views/home.php`, `about.php`, `_layout.php`, the error pages, `_email.php`, `seeds/` |
| `views/_head.php`, `views/styleguide.php`, `views/hello.php`, `views/sitemap.php` | `input.css`, `.github/workflows/ci.yml`, `public/favicon.svg`, `public/robots.txt` |
| `dev/hot-reload/`, `.githooks/`, `PEIRCE-LICENSE` (the framework's MIT license) | `Caddyfile`, `Caddyfile.common`, `Caddyfile.dev`, `tests/` |

To change a style, override it in `input.css`; to change a page, edit the application's views. If you need to change a
framework file, the framework probably needs a new option: say so upstream.

## Bootstrap

`bootstrap.php` is the only file with side effects. It loads the libraries in an explicit order
(`config`, `log`, `http`, `errors`, `db`, `sess`, `security`, `validate`, `flash`, `ratelimit`, `view`, `mail`), then `app.php`, checks its values (`config_app()`, `config_pages()`, `config_modules()`), loads the `functions.php`
of every module in `PEIRCE_MODULES` (see [Modules](modules.md)), and registers three handlers:

- **errors**: warnings and notices become `ErrorException` (the `@` operator is still respected);
- **uncaught exceptions**: details go to the log; over HTTP a generic 500 page inside the layout,
  with any output produced so far discarded; from the CLI a message on stderr and exit code 1;
- **shutdown**: catches fatal errors (which never reach the exception handler)
  and, over HTTP, logs the outcome of every request.

Both the front controller and the CLI use it, so it never assumes an HTTP request.

## Request lifecycle

1. `public/index.php` includes the bootstrap.
2. It opens an output buffer that holds the whole response until the end.
3. It computes `$g_route` (the path without query string) and `$g_hxRequest`, loads the session into `$g_session`
   and registers its saving at shutdown.
4. Requests other than GET, HEAD and OPTIONS must pass the CSRF check; otherwise the answer is 403 and no page runs.
5. It routes on the **first segment** of the path:
   - if it is the name of a module in `PEIRCE_MODULES`, that module's `index.php` receives the request
     (`/blog`, `/blog/…`), and `$g_module` holds its name (D29);
   - otherwise core pages answer, only to their exact path (`/about`, but not `/about/` or `/about/x`):
     `/` and `/about` always, `/styleguide` and `/htmx` only in development (D31);
   - anything else is a 404.
6. The page's output becomes `$g_content`.
7. For a partial htmx request only `$g_content` is sent, otherwise the layout that contains it.
8. At shutdown the session is saved and, if needed, its cookie is sent.

## Contract between front controller and pages

Pages and modules are included with `require` and share the front controller's scope.
Variables created by the front controller and shared with pages and modules have the `g_` prefix:
seeing one in a module means it is defined outside it. Use each one only as the table says (read, write,
or through functions); a module or page never creates `g_` variables of its own.

| Variable | Access | Content |
|----------|--------|---------|
| `$g_viewDir` | read | the `views/` directory, with a trailing `/` |
| `$g_route` | read | request path without query string, e.g. `/blog/2026/post` |
| `$g_module` | read | name of the module serving the request, `null` for core pages |
| `$g_hxRequest` | read | `true` if only the fragment must be sent |
| `$g_session` | through the `sess_*` and `csrf_*` functions | the session state (see [sess](libraries.md#sess)) |
| `$g_title` | write | page title, required with the layout (see [view](libraries.md#view)) |
| `$g_description` | write | meta description, required with the layout |
| `$g_layout` | read and write | layout to use; a module can replace it with its own; `null` sends the output as it is (a feed, a sitemap: set the `Content-Type` too) |
| `$g_alternates` | write (append) | other versions of the page, printed in `<head>` as `<link rel="alternate">`: `['type' => 'application/atom+xml', 'href' => '/blog/feed.xml', 'title' => '…']` |
| `$g_content` | (for the layout) | the page's output, printed by the layout |

A page handles every HTTP method it receives: a form and its handling live in the same file.

## htmx and the layout

With htmx 4 every request sends `HX-Request: true` and `HX-Request-Type`:

- `partial` (swap into a target) → the fragment only;
- `full` (boosted links, `hx-select`, body swaps) → the whole page with the layout;
- no header (a plain browser request) → the whole page.

The front controller always answers with `Vary: HX-Request-Type`, because the same URL has two possible
responses and a cache must not mix them up.

## Configuration

All configuration comes from environment variables (see [`config_get()`](libraries.md#config)).

In development they come from `.env` at the project's root (D39), which `peirce new` writes and `peirce dev` creates
when it is missing, with the development values (`APP_ENV`, `APP_URL`, `MAIL_URL`, `MAIL_FROM`, an empty
`ADMIN_EMAIL`). `./peirce` reads it at the start of every command except `test`, and passes it to the processes it
starts (FrankenPHP, Tailwind, Mailpit); a variable already set in the environment wins over the file. It is never
committed (`.gitignore`) and never read by requests on their own: `frankenphp run` without `peirce dev` does not see
it. In production the variables are the real ones of the server: you write them in `.env.production`, which
`peirce deploy` installs as the service's environment (see [Production](production.md)).

```sh
# .env — NAME=value per line, # comments, values optionally quoted
APP_ENV=development
ADMIN_EMAIL=me@example.com
```

| Variable | Default | Use |
|----------|---------|-----|
| `APP_NAME` | the project's name (`PEIRCE_APP`: `my-blog` → `My blog`) | site name, at the end of every page title and in the layout |
| `APP_ENV` | `production` | `development` shows the development pages (`/styleguide`, `/htmx`); `peirce dev` sets it, D31 |
| `APP_URL` | (required for links in emails) | public address of the site, e.g. `https://example.com`: absolute links are built from it, never from the `Host` header |
| `MAIL_URL` | (required to send) | mail server: `smtp://…`, `smtps://…` or `log://` (see [mail](libraries.md#mail)) |
| `MAIL_FROM` | (required to send) | sender address of every email |
| `DB_PATH` | `<PEIRCE_APP>.sqlite` in the project root | SQLite file (see `db_path()`) |
| `SESSION_IDLE_TIMEOUT` | `7200` | seconds without requests after which a session expires |
| `SESSION_LIFETIME` | `43200` | seconds after which a session expires however active |
| `ADMIN_EMAIL` | (required by `peirce seed` with the auth module) | the first administrator: gets the `admin` role and a link to choose the password (see [Seeds](seeds.md)) |
| `BLOG_COMMENTS` | `off` | blog module: `off`, `users` (registered users only) or `everyone` (see [Modules](modules.md#blog)) |
| `AUTH_PWNED_URL` | `https://api.pwnedpasswords.com/range/{prefix}` | auth module: where breached passwords are looked up (see [Modules](modules.md#auth)) |
| `APP_DOMAIN` | (required by the production `Caddyfile`) | the site's domain, e.g. `example.com`: Caddy gets its certificate and redirects `www.example.com` to it |
| `PEIRCE_GITHUB_API` | `https://api.github.com` | where `peirce harden` reads the FrankenPHP release and `peirce new` the latest Peirce release; the tests point it to files |
| `PEIRCE_GITHUB` | `https://github.com` | where `peirce new` downloads the archive of a release; the tests point it to files |
| `PEIRCE_ADDRESS` | `https://localhost:8443` | address in `Caddyfile.dev`; only `peirce test` changes it |
| `PEIRCE_ADMIN` | `localhost:2019` | Caddy's admin API; `peirce test` turns it `off` |
