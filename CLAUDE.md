# CLAUDE.md

The Pragmaticist Web Framework: a minimal, opinionated PHP framework. Read [PRD.md](PRD.md) for the goals and
[DECISIONS.md](DECISIONS.md) for why things are the way they are. Work status is in [TODO.md](TODO.md).

## Non-negotiable rules

- **Everything in the framework is written in English** (D17): code, identifiers, comments, user-facing and CLI messages,
  test descriptions, documentation in `docs/`, and the project documents (this file, PRD, DECISIONS, TODO).
  Only the conversation with the user happens in Italian.
- **No Composer** and no external PHP dependencies. htmx and Tailwind are not part of this rule:
  they are not PHP, they are stack choices, and they are included without a package manager (no npm).
- **No OOP**: `class`, `interface`, `trait`, `enum` with methods and anonymous classes are forbidden.
  PHP's built-in classes (`PDO`, exceptions, `DateTimeImmutable`) only when there is no procedural alternative.
- **Modern PHP 8.6**: `declare(strict_types=1)` in every PHP file with logic, types on parameters and returns,
  pipe operator `|>`, partial function application, `static fn`, `match`. Prefer pure functions on arrays.
- **No mutable global state** in libraries: no `global`; use parameters, or `static` for memoization.
- **No custom JavaScript**: the only JS is htmx. No JS files of our own, no `hx-on`, `js:` expressions,
  `onclick` or other inline handlers (CSP, see D9). This applies to the styleguide too.
  Interactions are solved with HTML/CSS (`:has()`, `<details>`, `<dialog>`, forms) or server side with htmx.
  Only exception: FrankenPHP's hot reload client in `dev/hot-reload/`, development only (D14).
  Do not modify it and do not use it as a precedent for other JS.
- Do not introduce abstractions listed in the PRD's non-goals (ORM, container, template engine…).

## Stack

FrankenPHP (PHP 8.6) · SQLite · Tailwind 4 · htmx 4 · Mailpit (development only).
Development requirements are listed in [README.md](README.md): keep it in sync when a tool is added.

## Commands

`php` is not in the PATH: use the CLI built into FrankenPHP.

```sh
./peirce dev                                                   # development: FrankenPHP + Tailwind watch + Mailpit, after migrating
frankenphp run --config Caddyfile.dev                          # development server alone: https://localhost:8443, hot reload
tailwindcss -i ./input.css -o ./public/css/style.css --watch --minify  # CSS in development (minified: Lighthouse is measured here)
tailwindcss -i ./input.css -o ./public/css/style.css --minify  # production CSS
mailpit                                                        # catches emails in development: MAIL_URL=smtp://localhost:1025, UI on :8025
frankenphp php-cli script.php                                  # run PHP from the CLI
./peirce test [path…]                                          # tests (D16)
./peirce harden root@host                                      # prepare a Debian 13 server (D43); later as admin@host
./peirce deploy                                                # deploy HEAD with .env.production (D43); rollback, logs, backup
```

`Caddyfile.dev` and the production `Caddyfile` import the same rules from `Caddyfile.common` (compression, cache,
security headers, CSP, D43), so Lighthouse can be measured locally (D13). Caddy's local certificate must be trusted once:
on first start Caddy asks for the sudo password and installs it by itself. Alternatively, with the server running,
run `frankenphp trust` in another terminal (it uses the admin API on `localhost:2019`; do not run it with `sudo`).

Local configuration is in `.env` (D39): `./peirce` reads it (not for `test`), the real environment wins, it is never
committed. `peirce dev` writes it with the development values if it is missing.

The database is named after the project (`PEIRCE_APP` in `app.php`): `peirce.sqlite` in this repository,
`myblog.sqlite` for `peirce new myblog` (D19, D35); `DB_PATH` overrides it. `./peirce migrate` brings its schema up to date (D20).
Schema changes are new numbered SQL files in `migrations/`, never edits to applied ones.
`./peirce seed` runs the seeds not run yet (D37): new data is a new seed, never an edit to one that ran.
Project creation, the development environment (`peirce dev`: FrankenPHP + Tailwind in watch mode + Mailpit),
migrations, seeds, VPS hardening and deploy will all go through the project CLI (see D10 and D13):
do not introduce alternative scripts for these operations.
The CLI is written in PHP, runs with `frankenphp php-cli` and uses the framework's own `bootstrap.php` and libraries:
that is why the bootstrap must also work without an HTTP context (`PHP_SAPI === 'cli'`).

## Architecture

Target structure (parts marked * do not exist yet):

```
public/index.php        front controller: require bootstrap → ob_start → module or core page → layout
app.php                 the project's configuration (D35): PEIRCE_APP, PEIRCE_MODULES, PEIRCE_PAGES
bootstrap.php           the only place with side effects: loads lib/ and app.php, then the modules in PEIRCE_MODULES (D24), registers the error handlers
lib/                    framework libraries: function definitions only; lib/css/peirce.css the framework styles
peirce                  project CLI (D10), commands in lib/cli.php
modules/<name>/         functions.php (loaded by the bootstrap), index.php (pages under /<name>), module.php (manifest, D38), views/, migrations/, seeds/
views/                  core pages; _layout.php is the default layout, _head.php the <head> shared by every layout
input.css               Tailwind source of the application: imports lib/css/peirce.css; public/css/style.css is generated, never edit it by hand
Caddyfile.common        server rules shared by development and production (D43): headers, CSP, caching, compression
Caddyfile.dev           development configuration (D13); Caddyfile the production one (APP_DOMAIN, HTTPS, HSTS)
migrations/             core migrations, NNNN_description.sql (D20)
seeds/                  the application's seeds, NNNN_description.php, *.dev.php development only (D37)
tests/                  tests, mirroring the structure of the code (D16); fixtures in tests/fixtures/*.fixture.php
docs/                   documentation in Markdown, published on GitHub Pages (D15)
dev/hot-reload/         hot reload JS client, third-party, development only (D14): do not modify it
```

### Framework files and application files (D34, D35)

A generated project gets two kinds of files. *Framework files* are never edited in a project and a future `peirce update`
replaces them: `VERSION`, `lib/` (with `lib/css/peirce.css`), `peirce`, `bootstrap.php`, `public/index.php`, `public/js/htmx.min.js`,
core `migrations/`, `views/_head.php`, `views/styleguide.php`, `views/hello.php`, `views/sitemap.php`, `dev/hot-reload/`, `.githooks/`,
`PEIRCE-LICENSE` (the framework's `LICENSE`, renamed in a project).
*Application files* belong to the project: `app.php`, `modules/`, `seeds/`, `tests/views/`, the other `views/`, `input.css`, `.github/workflows/ci.yml`, `public/favicon.svg`,
`public/robots.txt`, `Caddyfile`, `Caddyfile.common`, `Caddyfile.dev`.
Keep project-specific choices out of framework files: if a framework file needs a project value, it reads it from `app.php`
or from the environment.

### Git

- Keep `.gitignore` up to date: when a change introduces generated, runtime or secret files, exclude them in the same change.
- Do not run git or gh commands that modify the repository: write the commands to run in the chat.

### Routing

- The front controller routes on the **first segment** of the path (without query string).
- Each page handles **every HTTP method** it receives (page controller): a form and its handling live in the same file.
- A module receives every request under `/<module name>` and does its own internal switch (D29):
  the prefix is always the module's name, and every module in the list has an `index.php`.
- Core pages (in `views/`) answer only to their exact path, listed in `PEIRCE_PAGES` in `app.php`: `/about/x` and `/about/` are 404.
  `/styleguide` and `/htmx` are the framework's development pages, in the front controller (D31);
  `/sitemap.xml` is the framework's sitemap, with the URLs of the modules' `<module>_sitemap()` functions (D41).
- The list of modules is explicit: never pass parts of the URL to `require`. `PEIRCE_MODULES` in `app.php`
  is the only list: it orders functions and migrations and gives the routes (D24, D29). The front controller
  requires the matching entry of the constant, never the URL segment itself. Do not add `case` lines for modules.

### Contract between front controller and modules/pages

Files included via `require` share the scope of `public/index.php`. Variables created by the front controller and
shared with pages and modules have the `g_` prefix: seeing one in a module means it is defined outside it.
Use each one only as described below (read, write, or through functions); a module or page never creates
`g_` variables of its own (a module routes with a local `$view`).
Pages and modules can read `$g_viewDir`, `$g_route` (path without query string), `$g_module` (the module serving
the request, `null` for core pages) and `$g_hxRequest`
(true if only the fragment must be sent, see `http_wants_fragment()`), must set `$g_title` and `$g_description`
when shown with the layout (the layout throws otherwise), can reassign `$g_layout` (`null`: no layout, for XML and
other non-HTML output), append to `$g_alternates` (`<link rel="alternate">` in `<head>`, e.g. a feed), and change
`$g_session` only through the `sess_*`/`csrf_*` functions (by reference, D21). The front controller saves the
session at shutdown, so keep the whole response inside its output buffer.
Their output (echo) goes into the buffer and becomes `$g_content`, which the layout prints.
If you change any of these variables, update this section and `docs/structure.md`.

### Libraries

- Files in `lib/` and modules' `functions.php` **only define functions**, no code runs on include.
- Every function has the **prefix** of its library or module (`db_`, `auth_`, `csrf_`…). Two deliberate exceptions:
  `e()` for escaping (it is in every view) and `sess_` for `lib/sess.php` (PHP owns `session_*`).
  Never use PHP's session extension (`session_start()`…): sessions are our own (D21).
- Errors are never hidden: no `catch` that returns `null`, exceptions reach the global handler.
  The bootstrap also turns warnings and notices into `ErrorException`.
- `lib/test.php` is loaded only by the CLI, never by the bootstrap: do not use it in application code.

### htmx

- Partial htmx requests get only the fragment, everything else gets the page with the layout.
- With htmx 4 boosted links send `HX-Request-Type: full`: that header must be used,
  not just `HX-Request`, to decide whether to render the layout. The fragment is sent only for `partial`.
- The front controller sends `Vary: HX-Request-Type`: do not remove it, the same URL has two responses.

### CSS

- Semantic HTML elements are already styled in `lib/css/peirce.css` (`components` layer), imported by `input.css`:
  write semantic HTML without classes and use Tailwind utilities only for exceptions.
- Variants through attributes (`data-variant="secondary outline"`), not classes.
- The `/styleguide` page shows every element: update it when you add styles. It exists only in development
  (`APP_ENV=development`, D31), like the `/htmx` demo.

## Quality requirements (for every change)

- **Security — OWASP ASVS 5.0 L2**: escape every output with `e()`, prepared queries only (`db_*`),
  CSRF on every non-GET request (checked by the front controller; forms print `csrf_field($g_session)`), passwords with Argon2id, server-side authorization checks
  with deny by default, no error details for the user.
- **12-factor**: configuration from environment variables, logs to stdout/stderr (never to files),
  processes without local state (sessions in SQLite).
- **Tests (D16)**: every part that is implemented has its tests in the same change; a TODO item
  is checked off only with green tests. No PHPUnit: our own runner (`peirce test`, `lib/test.php`).
- **Documentation (D15)**: every change to public functions, structure or CLI updates `docs/`
  in the same change (signature, behaviour, example).
- **Lighthouse 100/100** (on the generated project, measurable already in development, see D13): no render-blocking resources (`defer` on scripts),
  `<title>` and `meta description` per page, accessible HTML, no console errors.
