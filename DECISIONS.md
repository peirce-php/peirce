# Architectural decisions

A record of the choices made and why. One entry per decision; when a decision changes,
a new entry is added instead of deleting the old one.

## D1 — No Composer, no OOP

The framework must be readable and auditable in full, with no third-party code
and no class hierarchies. Global functions with a per-module prefix replace namespaces and classes.
PHP's built-in classes are used only where there is no procedural alternative (e.g. `PDO`).
The rule is about PHP code: htmx and Tailwind are stack choices, not framework dependencies,
and they are included without a package manager.

## D2 — SQLite as the only database

Zero services to manage, backups by copying a file, excellent performance for the vast
majority of applications. **Accepted consequence:** the application runs on a single node;
the horizontal scalability of 12-factor's factor VIII is not a goal.

## D3 — FrankenPHP in development and production

A single runtime (Caddy + PHP) removes the differences between environments (factor X, dev/prod parity)
and provides automatic HTTPS and HTTP/2-3. Compression (zstd, Brotli, gzip) is on by default
only with `frankenphp php-server`: with a Caddyfile it must be declared with `encode` (see D11).

## D4 — Page controller, every method to the same page

Each page receives GET, POST, etc. and decides what to do. A form and its handling live
in the same file: less indirection, a flow that reads from top to bottom.

## D5 — Modules through `require` in the front controller's switch

The switch in `public/index.php` works on the first path segment and delegates to the module
(`modules/<name>/index.php`), which handles the rest of the path. The list of modules is explicit:
no auto-discovery, because that would mean passing URL input to `require`.

## D6 — Libraries without side effects, a single bootstrap

Files in `lib/` and modules' `functions.php` only define functions. Everything that has
effects (handlers, session, headers) happens in `bootstrap.php`, in an explicit order.
This way the same bootstrap serves HTTP, CLI scripts (factor XII) and a future worker mode.

## D7 — Logs as in 12-factor

Logs are a stream of events on stdout/stderr (through `frankenphp_log` / `error_log`),
in every environment. No log files managed by the application.

## D8 — Quality goals

OWASP ASVS 5.0 level 2, 12-factor, Lighthouse 100/100. They are requirements of the framework's
defaults, not responsibilities left to the application.

## D9 — No custom JavaScript (only exception, in development: D14)

The only JavaScript is htmx. No JS files of our own and no inline handlers (`onclick`…), styleguide included:
interactions are solved with HTML/CSS or server side.
Moreover htmx 4 uses the `Function`/`AsyncFunction` constructors for `hx-on` and `js:` expressions,
which a strict CSP (without `'unsafe-eval'`) blocks: these are forbidden too.

## D10 — Project CLI for creation, database, hardening and deploy

A single CLI (in the style of Kamal, but without Docker) that works both from the terminal
on the development machine and from CI/CD. It handles: creating a new project,
tests (D16), migrations and seeds, VPS hardening, deploy.
It matches 12-factor's factors V (build, release, run) and XII (admin processes).
It is written in PHP, runs with `frankenphp php-cli` and uses the framework itself: the same `bootstrap.php`
and the same libraries (e.g. `lib/db.php` for migrations and seeds), with the same rules (no OOP, no Composer).

## D11 — Separate Caddyfiles for development and production (partly superseded by D13)

The same runtime (D3) but two configurations: the production one adds
compression, long asset caching, security headers and HTTPS on the real domain.

## D12 — The database is named after the project

The database is created by the auth module, the first one that needs it (users and sessions).
The file name comes from the project name chosen at creation: `peirce new myblog` → `myblog.sqlite`.
SQLite is treated as a real database (a backing service, factor IV), not as just any
file: the fact that it lives in a file is an implementation detail.

## D13 — Development aligned with production, Lighthouse measurable locally

Lighthouse 100/100 is a goal for the generated project, and it is measured already in development (Chrome DevTools on localhost).
That is why the development Caddyfile applies the same rules as the production one: compression (`encode`),
asset caching, security headers. Only the unavoidable differences remain:

- address: `https://localhost:8443` instead of the real domain (Caddy's local certificate, not Let's Encrypt;
  the high port avoids root privileges);
- no HSTS: on `localhost` it would stick in the browser and apply to every local project;
- FrankenPHP hot reload, development only (in production it is unsafe and slow), see D14.

Technical note: FrankenPHP sends the headers before the body, so `encode` must be configured with
`minimum_length 1`, otherwise PHP pages are never compressed (verified with FrankenPHP 1.14.1).

Long asset caching does not get in the way of development because URLs are versioned (`style.css?v=<filemtime>`).
`peirce dev` starts FrankenPHP with this Caddyfile and Tailwind in watch mode.
This amends D11, which limited compression and headers to production.

## D14 — FrankenPHP hot reload: the only exception to D9, development only

FrankenPHP's hot reload (`php_server { hot_reload }` + Mercure hub) needs a JavaScript client in the browser.
It is allowed as **the only exception to D9**, with these constraints:

- the client is `frankenphp-hot-reload` 1.0.2 (MIT), copied into `dev/hot-reload/` without npm or CDN
  (npm package integrity verified: `sha512-S8JHW6qclbm4JkbehqktcqQayT3LQvQg0gb54Vy2+LrqdSE84EVVjt2JLbbi9QeSc/Zomh9HMq/OA3ygT9qdGg==`);
- `dev/` lives outside `public/` and is served only by the development Caddyfile on `/_dev/hot-reload/`:
  in production those files cannot be reached;
- the layout includes the script only if `$_SERVER['FRANKENPHP_HOT_RELOAD']` exists, which FrankenPHP sets
  only when hot reload is active;
- no Idiomorph: on every change the page reloads in full (or only the CSS reloads).

The script is an ES module loaded from `'self'` and does not use `eval`: the development CSP stays the same as production.
Without worker mode PHP rereads the files on every request: hot reload only adds the automatic browser refresh.

## D15 — Documentation in `docs/`, published on GitHub Pages

The framework's documentation lives in `docs/`, in Markdown, and is published on GitHub Pages
with GitHub's built-in Jekyll (source: branch `main`, directory `/docs`).
No generators to install, no npm: GitHub builds the Markdown, locally an editor is enough.

It covers:

- philosophy and principles (a summary of the PRD and decisions, written for framework users);
- project structure and the contract between front controller, modules and pages;
- every public function of the libraries in `lib/` and of modules' `functions.php`: signature, behaviour, example;
- the project CLI: every command with options and examples.

The documentation is updated in the same change as the code it describes, like the styleguide for styles.
Should Jekyll ever fall short, the alternative is to generate the HTML with a project CLI command in PHP,
not to introduce external build tools.

## D16 — Every part that is implemented has its tests

No part is considered done without tests, written in the same change as the code.
No Composer means no PHPUnit: the runner is our own, procedural, and follows the same rules as the framework.

- **Runner**: the `peirce test` command of the project CLI (D10), with the functions in `lib/test.php`
  (prefix `test_`, e.g. `test_assert_same()`). A failed assertion throws `AssertionError`.
  Native `assert()` is not used: it depends on `zend.assertions`, which cannot be enabled at runtime.
- **Structure**: `tests/` mirrors the code (`tests/lib/db_test.php`, `tests/modules/auth/…`).
  Each test file returns an array of `description => static fn(): void`: no global functions to discover,
  no name clashes, readable descriptions in the output.
- **Unit**: functions in `lib/` and in `functions.php` are tested directly; the test database is SQLite
  in memory or a temporary file, chosen through an environment variable as in production (12-factor).
- **Processes**: each test file runs in its own process, as many at a time as there are CPUs (`test_run_parallel()`):
  the run is faster, a line tells as each file ends, and a file's logs, its test server and its memoized state stay
  with it. Its logs are shown only when it fails.
- **Integration**: pages and modules are tested with real HTTP requests to FrankenPHP
  (status, security headers and CSP, htmx fragment versus page with layout, CSRF on non-GET methods).
  The test server uses the same `Caddyfile.dev` on `http://127.0.0.1:<free port>` without the admin API
  (variables `PEIRCE_ADDRESS` and `PEIRCE_ADMIN`), with database, log and Caddy's data in a temporary directory.
  From the CLI `headers_list()` is empty: headers can only be verified this way.
- **Outcome**: a non-zero exit code if a test fails, so `peirce test` works in CI/CD too.

Only Lighthouse and the absence of browser console errors remain manual checks.

## D17 — Everything in English

The framework is meant for a public, international audience: code, identifiers, comments,
user-facing and CLI messages, test descriptions, `docs/` and the project documents
(CLAUDE.md, PRD, DECISIONS, TODO) are written in English.

## D18 — `peirce new` chooses the modules to copy (superseded by D38: `--with` and module manifests)

`peirce new <name>` creates a project with the core and, optionally, a ready-made set of modules:

| Option | Modules copied |
|--------|----------------|
| (none) | core only |
| `--auth` | auth |
| `--dashboard` | dashboard, auth |
| `--blog` | blog, dashboard, auth |

The options follow the dependency chain (blog lives inside the dashboard, the dashboard needs auth),
so each one includes everything it depends on and no combination can leave a module without its prerequisites.
The options are mutually exclusive: the widest one is enough. The modules are copied into the new project,
which then owns them and can change them freely; the `case` lines of the front controller's switch
are written for the copied modules only (D5: the list of modules stays explicit).

## D19 — The database belongs to the core (amends D12)

Sessions and CSRF protection are core features (ASVS: CSRF on every non-GET request, in every project),
and sessions live in SQLite (12-factor: no local state). So the core needs the database even in a project
created without modules. `peirce new <name>` always creates `<name>.sqlite` and applies the core migrations;
modules add their own tables through their migrations (auth: users…).
The naming rule of D12 stays: the file is named after the project.

## D20 — Migrations: numbered SQL files, forward only

- **Files**: plain SQL, `migrations/NNNN_description.sql` for the core and, later,
  `modules/<name>/migrations/NNNN_description.sql` for each module. No PHP migrations: a schema change is SQL.
- **Order**: the core first, then the modules in the same explicit order used everywhere else (D5);
  inside a source, by file name. A migration's id is `<source>/<file>` (e.g. `core/0001_sessions.sql`).
- **Tracking**: the `schema_migrations` table records id, checksum (SHA-256) and time of each applied migration.
  Changing a migration that was already applied is an error: write a new one instead.
- **Atomicity**: each migration runs in its own transaction together with its `schema_migrations` row.
- **Forward only**: no down migrations. To undo, write a new migration (and restore a backup if data was lost).
- **Command**: `peirce migrate` applies the pending migrations to the database in `DB_PATH`.
  The test server applies them to its temporary database before starting.

## D21 — Our own sessions, without PHP's session extension

PHP's session extension can store sessions in SQLite only through a save handler: the callable form of
`session_set_save_handler()` is deprecated (PHP 8.4+) and the remaining form needs an object implementing
`SessionHandlerInterface`, i.e. a class (D1). So sessions are implemented in `lib/sess.php`:

- a random token (32 bytes, base64url) in the `__Host-sid` cookie (`Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`,
  no `Max-Age`: it ends with the browser); the database stores only its SHA-256, so a leaked database
  does not leak usable tokens;
- data as JSON (never `unserialize`), in the `sessions` table (core migration);
- idle timeout and absolute lifetime enforced server side (`SESSION_IDLE_TIMEOUT`, `SESSION_LIFETIME`);
- no cookie and no row until there is something to store;
- `sess_regenerate()` issues a new token and deletes the old row (on login and privilege changes).

The front controller owns the state as `$g_session`: it loads it before routing and saves it in a shutdown
function, so changes are kept even when a page ends with `http_redirect()` (which exits).
Functions take `$g_session` by reference (`sess_set($g_session, 'user_id', 1)`): explicit, safe for a future
worker mode, and a write cannot get lost by forgetting a reassignment. The whole response stays in an output
buffer until the end, so the session cookie can still be sent at shutdown.

## D22 — CSRF: session token plus Fetch Metadata

Every request with a method other than GET, HEAD or OPTIONS is checked by the front controller before routing;
a failed check answers 403 and the page never runs (deny by default):

- **Fetch Metadata**: if the browser sends `Sec-Fetch-Site` and it is not `same-origin`, the request is rejected;
- **token**: the request must carry the session's CSRF token, in the `_csrf` form field or in the `X-CSRF-Token` header,
  compared with `hash_equals()`.

Forms print the field with `csrf_field($g_session)`. For htmx, the layout puts
`hx-headers:inherited='{"X-CSRF-Token": "…"}'` on `<html>` whenever the session has a token
(static JSON: no `js:`, the CSP stays strict). The token is created on first use, so anonymous pages without forms
create no session. A page that sends non-GET htmx requests without any form calls `csrf_token($g_session)` once.
`sess_regenerate()` drops the token: a new one is issued after login.

## D23 — Authentication functions in the auth module

PRD: the auth module has pages (login, logout, password reset) and authentication/authorization functions that are
always loaded. They live in `modules/auth/functions.php`, not in `lib/`: only projects with users need them,
and the modules that use them (dashboard, blog) already depend on auth (D18). The core keeps only what every project
needs (sessions and CSRF, D19), plus the generic 403 page and `errors_respond()`.

- **passwords**: Argon2id with explicit parameters (64 MiB, 4 passes, 1 thread), rehash when they change;
  for an unknown user a dummy hash with the same parameters is verified anyway, so the login time
  does not reveal which accounts exist;
- **login state**: the session stores only the user id (`_user_id`); `auth_login()` always calls `sess_regenerate()`;
- **authorization**: `auth_can($policy, $role, $permission)` is a pure function on an explicit policy
  (role => list of permissions), deny by default. Roles are not kept in the session: the page reads them from the
  database on every request, so a revoked role or a disabled account takes effect at the next request,
  not at the next login. Data-dependent checks (ownership) are plain conditions in the page;
- **outcomes**: an anonymous visitor is redirected to the login page (`auth_require()`), a denied one gets the generic
  403 page (`auth_deny()`, through `errors_respond()`, which discards whatever the page printed).

The 403 page is shared with the CSRF check and says nothing about which check failed (ASVS: no details for the user).

## D24 — One explicit list of modules

`bootstrap.php` declares the project's modules in dependency order: `const PEIRCE_MODULES = ['auth'];`.
The bootstrap requires each module's `functions.php` in that order, and the migrations use the same order
(`migrate_sources($root, PEIRCE_MODULES)`): one list, so loading and schema cannot disagree.
It is a constant written by hand (and by `peirce new`, D18), never built from request data or by scanning `modules/`.
The front controller's switch keeps its own `case` lines (D5): not every module has pages, and the routing stays
readable in one place.

## D25 — Rate limiting: fixed windows in SQLite, keys chosen by the page

- **Storage**: the core table `rate_limits` (migration `core/0002_rate_limits.sql`), one row per key: hits and end of
  the window. In SQLite and not in memory, so the count is shared by every process (12-factor, no local state).
- **Algorithm**: a fixed window that starts with the first hit. One atomic `INSERT … ON CONFLICT … RETURNING` statement
  counts the hit, so concurrent requests cannot read the same count. Accepted trade-off: up to twice the limit across
  the end of a window; a sliding log would need a row per hit, a token bucket would be harder to read and audit.
- **Keys**: chosen by the page (`login:ip:…`, `login:account:…`), stored as SHA-256: no personal data in the table.
  IPv6 clients are limited by `/64` network, since one client usually owns a whole `/64`.
- **What counts**: the page decides; for a login, the failed attempts. The check (`ratelimit_retry_after()`) comes
  before the protected work, so a blocked client does not even get a password verification.
- **Cleanup**: every hit deletes the expired counters of all keys. Hits are rare (failures), so the table stays as small
  as the attacks in progress, with no random garbage collection.
- **Outcome**: `ratelimit_deny()` answers `429` with `Retry-After` and the generic 429 page.

The limits for the login (per IP and per account, avoiding a lockout an attacker could use against a victim)
are chosen with the auth module.

## D26 — Email: our own SMTP client, Mailpit in development

PHP's `mail()` hands the message to a local `sendmail`: a mail server on the application host is local state
(12-factor) and an extra service to run. So `lib/mail.php` speaks SMTP itself, on PHP streams with `openssl`:

- **configuration**: one variable, `MAIL_URL` (`smtp://`, `smtps://`, `log://`), plus `MAIL_FROM`; no defaults:
  missing configuration throws when a page tries to send;
- **TLS**: required, with certificate verification; with `smtp://` the client refuses to go on if the server does not
  offer STARTTLS. The only exception is a loopback host (`localhost`, `127.0.0.0/8`, `::1`), where nothing leaves the
  machine: that is how Mailpit works in development;
- **message**: text part always, HTML alternative optional; base64 bodies, encoded headers, no line breaks allowed in
  headers (injection). No attachments, no DKIM (the provider signs), no queue: a failure throws;
- **templates**: none of our own; an email is made of views rendered with `view_render()`, the HTML one wrapped in
  `views/_email.php` with inline styles;
- **development**: Mailpit (a single binary, like FrankenPHP and the Tailwind CLI) catches the emails and shows them;
  `log://` writes them to the log where Mailpit is not available (CI). Tests use a fake SMTP server in PHP,
  so they depend on neither.

HTTP APIs of specific providers would be simpler but would tie projects to a vendor; every provider speaks SMTP.

## D27 — `peirce dev` without signal handlers

`peirce dev` runs FrankenPHP, Tailwind and Mailpit as child processes and prefixes their output. It installs no
signal handler: with FrankenPHP 1.14.1, any `pcntl_signal()` handler crashes `php-cli` (segmentation fault)
when a signal arrives, and without handlers SIGINT ends the process at once, shutdown functions included.
It is not needed: Ctrl+C in a terminal reaches the whole foreground process group, so every child stops on its own.
`peirce dev` only handles a child that stops by itself: the others get SIGTERM, then SIGKILL.

Accepted limit: killing only the `peirce dev` process leaves FrankenPHP and Mailpit running (Tailwind stops, since
its stdin closes). Revisit if FrankenPHP fixes signal handlers in `php-cli`.
Mailpit is bound to `127.0.0.1`: by default it listens on every interface and would show the emails to the network.

## D28 — auth pages: one link flow for registration and password reset

- **Routes**: the module owns the `/auth` prefix (`/auth/login`, `/auth/logout`, `/auth/register`, `/auth/password-reset`,
  `/auth/password`), so the front controller needs a single `case 'auth'` line and a project without the module has
  no dangling routes. `auth_require()` redirects to `/auth/login`.
- **Registration and reset are one flow**: both pages ask only for an email and send it a single-use link
  (`auth_tokens`, SHA-256 only, one hour); the password is chosen from the link, which creates the account or replaces
  its password. So an account always belongs to whoever reads the mailbox (no account registered with someone
  else's address and the attacker's password, no separate email verification step), and the pages answer the same way
  for known and unknown addresses: only the email says which case it is. Every request sends one email (a disabled
  account none), so the response time does not tell the cases apart either. The link page uses the token only on POST:
  link scanners in mail clients fetch with GET.
- **After a password change** every session of the user is deleted (`json_extract` on the core `sessions` table, no
  extra column), then the current one is logged in.
- **Passwords**: 8 to 128 characters, no composition rules, not the email, and not breached according to Pwned Passwords
  (ASVS 5.0 L2). The lookup is k-anonymous (5 characters of the SHA-1, padded answer) over `https://`, or from a local copy
  with `file://`. Like email (D26), a failed lookup throws: the alternative, accepting the password unchecked, would
  silently drop a security requirement. The external call is accepted because only the prefix leaves the server.
- **Rate limits** (choosing them was left to this module by D25): failed logins 5 per account and IP and 50 per IP
  every 15 minutes, 100 per account per hour from any IP; requests for a link 3 per email and 10 per IP per hour.
  A tight per-account limit alone would let an attacker lock any user out.
- **Roles**: the registration creates basic users (`AUTH_DEFAULT_ROLE`, `user`). Administrators and other roles come
  from the seeds or from mechanisms chosen by the application, never from the registration.
- **Navigation**: `auth_nav()` renders the account links (register and log in, or a greeting and log out). The core
  layout does not include it, since it must work without the module; a project adds it to its `<nav>`, and the
  dashboard layout will always show it.
- **Links in emails** are built from `APP_URL`, never from the `Host` header (poisoned reset links).
- **Logout** is POST only (CSRF), with a button on GET.

## D29 — Module routes come from `PEIRCE_MODULES` (amends D5, D18, D24)

D5 and D24 kept explicit `case` lines in the front controller's switch, separate from `PEIRCE_MODULES`. With many
modules that is a second list to keep in step by hand, and `peirce new` would have to edit PHP code as text
(or ship commented lines for the user to uncomment). So the front controller routes from the same list:

- a module receives every request whose first segment is its name: the prefix is always the module's name, and
  everything under it (`/blog`, `/blog/dashboard`…) is the module's own internal switch;
- the front controller looks the segment up in `PEIRCE_MODULES` and requires `modules/<entry>/index.php`, built from
  the entry of the constant: the URL selects among hand-written names, it never becomes part of a path (the reason
  behind D5 still holds);
- every listed module has an `index.php`; a module without pages has one that answers 404;
- the names are checked at startup (`config_modules()`): lowercase letters, digits and dashes, no duplicates;
- `peirce new` writes only the `PEIRCE_MODULES` line (D18), and functions, migrations and routes cannot disagree.

The module serving the request is available to pages and layouts as `$g_module` (`null` for core pages).

## D30 — Dashboard: sections from `PEIRCE_MODULES`, pages in their modules

- **Sections**: the dashboard lists every module of `PEIRCE_MODULES` except auth and itself, by name
  (`DASHBOARD_EXCLUDED_MODULES`), in order. Excluding them by name rather than by position gives the same result with
  the dependency order of D18, and keeps working if the list is ever ordered differently. No registry, no hooks: the
  same list that gives routes (D29), functions and migrations.
- **A section is the module's page `/<module>/dashboard`**, in the module and under its own prefix: the dashboard routes
  only `/dashboard`, and a module keeps all of its pages, public and reserved, in its own switch.
- **Access**: the area requires a login (`dashboard_require()`, which comes back to the page after the login);
  permissions are checked by each page with `auth_can()`, deny by default.
- **Layout**: its own (`DASHBOARD_LAYOUT`), sharing `views/_head.php` with the core layout, so the `<head>` (CSS, htmx,
  CSRF header, hot reload) is written once. The account links (`auth_nav()`) are always in its header, created before
  the `<head>` so the CSRF header for htmx is on `<html>` from the first page.

## D31 — Development pages only in development: `APP_ENV`

The styleguide and the htmx demo are tools for whoever builds the site, not pages of the site. One variable says where
the code runs: `APP_ENV`, `development` or `production`.

- **Default production**: without `APP_ENV` the development pages do not exist (404), so a forgotten variable never
  exposes them; a typo throws (`config_is_development()`).
- `peirce dev` sets `APP_ENV=development` when the environment has no value, like `APP_URL` and the mail settings;
  the test server runs in development too, and production is tested by running `public/index.php` with `APP_ENV=production`.
- The front controller adds `/styleguide` and `/htmx` to the core pages only in development; the layout links the
  styleguide only there. The htmx demo moves from the home page to the styleguide, so the home has nothing that breaks
  in production.
- Hot reload keeps its own switch (`FRANKENPHP_HOT_RELOAD`, D14): it is set by FrankenPHP, not by the application.

## D32 — Authorization policy and dashboard sections by permission

- **One policy**: `AUTH_POLICY` in `modules/auth/functions.php`, role => list of permissions, or `true` for every
  permission. It ships with `admin => true` and the basic user (`user`, what the registration creates) with none.
  The administrator having everything means a new module needs no change to the policy (and `peirce new` edits no
  PHP); other roles are listed by whoever writes the application (`'editor' => ['blog.dashboard']`).
  `auth_can()` stays a pure function of the policy it receives; deny by default is unchanged.
- **Sections**: the section of module X needs the permission `X.dashboard`. The dashboard shows only the sections the
  role may open, and every page of a section checks the permission itself (`dashboard_require($session, $route,
  dashboard_permission('blog'))`): a hidden link is never the only protection (ASVS, server-side authorization).
  So with the default policy only the administrator sees and opens the blog's management.
- **Profile**: `/dashboard/profile`, a page of the dashboard for every logged-in user (no permission): email, role,
  change of password with the current password (counted like a failed login when wrong), the same checks as every new
  password, and the end of every other session. It is not a top-level `/profile`: that URL would belong to a module
  named `profile` (D29).
- **Fresh user on every request**: `dashboard_require()` reads the user from the database (`auth_user()`), so an account
  disabled or a role changed since the login takes effect at the next request, as D23 promised.

## D33 — Blog: reduced Markdown, optional moderated comments, anti-spam without CAPTCHA

- **Posts** are written in the dashboard by whoever has `blog.dashboard`; basic users never write posts, so posts have
  no author column. A post has a unique slug (from the title, `intl` transliteration, `dashboard` reserved because
  `/blog/dashboard` is the module's management), a summary that is also the meta description, a status (`draft`,
  `published`) and `published_at`, set once. Public URLs: `/blog` (paginated) and `/blog/<slug>`.
- **Markdown, reduced and our own**: no library (D1), about a hundred lines of pure functions. Everything is escaped
  before any rule runs, raw HTML is never passed through, links only to http(s), mailto, local paths and anchors.
  So a post cannot carry XSS, even before the CSP. Headings go one level down (the title is the `<h1>`).
- **Comments** are optional: `BLOG_COMMENTS=off|users|everyone`, default `off`; one variable answers both "are there
  comments" and "who may write them". Registered users publish at once; anonymous comments, and any comment with more
  than two links, wait for moderation. Comments are plain text with links not clickable: nothing for spammers to gain.
  Flat, not threaded. A user may delete their own comments, not edit them.
- **Personal data**: a comment stores only the name given with it and, for a registered user, the user id. No email,
  no IP (the IP only reaches the rate limit table, hashed, D25). A deleted account's comments stay, signed "Deleted user"
  (a trigger on `users`).
- **Anti-spam without CAPTCHA** (a CAPTCHA would be JavaScript or a third-party service): a honeypot field, a minimum
  time between showing the form and sending it (kept in the session), rate limits per IP and per account, and
  moderation. A bot gets the same answer as a moderated comment, so it learns nothing.
- **htmx as progressive enhancement**: the comment form works without JavaScript (Post/Redirect/Get); with htmx it swaps
  only the comments section, with `hx-select`, so the server renders one page for both.
- **Left for later**: image uploads, tags and categories, Atom feed and `sitemap.xml`.

## D34 — Installation by clone, framework files apart from application files

How Laravel and Rails do it: a global installer from the language's package manager (`laravel new`, `rails new`),
a project CLI (`artisan`, `bin/rails`), the framework as a dependency the application does not edit
(`vendor/`, gems: updated with one command), and generated code the application owns (skeleton, starter kits,
generators; Rails offers `app:update` to review its changes).

Peirce has no package manager (D1), so:

- **Installation**: the framework repository is cloned once and its `peirce` script is linked into the `PATH`
  (`git clone … ~/.peirce && ln -s ~/.peirce/peirce ~/.local/bin/peirce`). It runs on the FrankenPHP the developer
  already has; updating is `git pull`; whoever installs can read exactly what runs. `peirce new` copies files from the
  clone. A `.phar` or a FrankenPHP binary with the framework embedded were considered: the first needs a build step and
  hides the code in an archive, the second needs the Docker static builder, one large binary per platform and a second
  FrankenPHP next to the one used for development. Both can be reconsidered later (the embedded binary for deploys).
- **Two kinds of files in a generated project**:
  - *framework files*, which the project does not edit and a future `peirce update` replaces as a whole, like
    `vendor/`: libraries, CLI, bootstrap, front controller, core migrations, development tools, htmx;
  - *application files*, which the project owns and an update never overwrites (at most it shows the differences, like
    `rails app:update`): modules (as starter kits are), pages, layouts, styles, server configuration.
  So security fixes of the core can reach existing projects, which plain copying would prevent.
- The `peirce` script is both the global installer and the project CLI; `new` refuses to run inside a generated project.

## D35 — The split: `app.php`, page routes, framework styles

Three files mixed framework code and project choices; they are split so that every file is one kind or the other (D34):

- **`app.php`**, an application file at the root: `PEIRCE_APP` (the project's name), `PEIRCE_MODULES` (moved from
  `bootstrap.php`) and `PEIRCE_PAGES` (core pages, path => view). The bootstrap requires it and checks it
  (`config_app()`, `config_pages()`, `config_modules()`): a wrong value stops the application at once, and a page under
  a module's prefix is refused, since the module would silently take it. Constants, not environment variables: they
  describe what the application is, not where it runs (12-factor config is about deploys).
- **The database is named after the project**: `DB_PATH` defaults to `<PEIRCE_APP>.sqlite` (`db_path()`), as D19 asked;
  `APP_NAME` defaults to the project's name too. This repository is the project `peirce` (`peirce.sqlite`).
- **`public/index.php`** reads the core pages from `PEIRCE_PAGES`, so it becomes a framework file; adding a page no longer
  means editing the front controller. `/styleguide` and `/htmx` stay there: they are the framework's development tools.
- **Styles**: the framework's element styles move to `lib/css/peirce.css`; the application's `input.css` imports it and
  adds its own rules. The generated CSS is the same, byte for byte.

The split of every file:

| Framework | Application |
|-----------|-------------|
| `lib/`, `lib/css/peirce.css`, `peirce`, `bootstrap.php` | `app.php` |
| `VERSION`, `public/index.php`, `public/js/htmx.min.js` | `modules/<chosen>/`, `tests/modules/<chosen>/`, `tests/fixtures/<chosen>/` |
| core `migrations/` | `views/home.php`, `about.php`, `_layout.php`, `403.php`, `404.php`, `429.php`, `500.php`, `_email.php` |
| `views/_head.php`, `views/styleguide.php`, `views/hello.php`, `views/sitemap.php` | `input.css`, `.github/workflows/ci.yml`, `public/favicon.svg`, `public/robots.txt`, `Caddyfile`, `Caddyfile.common`, `Caddyfile.dev` |
| `dev/hot-reload/`, `.githooks/`, `PEIRCE-LICENSE` | `seeds/`, `tests/views/`, `.gitignore`, a short `README.md` |

Not copied by `peirce new`: `docs/`, `DECISIONS.md`, `PRD.md`, `TODO.md`, `CLAUDE.md`, the framework's own tests and
fixtures. A generated project will record the framework version and the checksum of every framework file
(`peirce.lock`), so an update knows where it starts from and warns about framework files changed by hand.


## D36 — Assets: versioned URLs, deferred htmx, minified CSS, favicon and robots.txt

The four Lighthouse items left from D13.

- **Versioned URLs**: `view_asset('/js/htmx.min.js')` gives `/js/htmx.min.js?v=<mtime>`. One function for every
  static file, instead of a `filemtime()` written by hand for the CSS only: htmx had a year of `immutable` cache and
  a fixed URL, so an htmx update would not have reached the browsers. The version is the modification time, not a
  hash: it costs a `stat`, not a read of the file, on every page. A missing file throws, as a missing title does.
- **`defer` on htmx**: the script no longer blocks rendering. htmx starts on `DOMContentLoaded`, which comes after
  deferred scripts, so nothing changes for `hx-*` attributes.
- **`--minify` in development too**: Lighthouse is measured in development (D13), so `peirce dev` builds the same CSS
  as production. Readable CSS is in the browser's dev tools anyway, and the sources are `input.css` and `lib/css/peirce.css`.
- **Favicon and `robots.txt`** are application files (D35): each project has its own icon and its own crawling rules.
  The favicon is an SVG (one file, every size, no `/favicon.ico` request when a `<link rel="icon">` is present). It is
  linked with `view_asset()` but not cached as `immutable`: a browser may still ask for `/favicon.svg` without a version.
  `robots.txt` disallows the reserved areas (`/dashboard`, `/blog/dashboard`; `/auth/` too until D40); it is not a security
  measure, authorization is.

## D37 — Seeds: PHP files run once, the first administrator by invitation

- **PHP, not SQL**: unlike a schema change (D20), data often needs code: a password hash, an environment variable,
  a module's functions. A seed file returns `static function (PDO $pdo): void`, like a test file returns its cases,
  so including it runs nothing by itself.
- **Run once, recorded** in `schema_seeds`, each in a transaction with its row. The alternative, seeds run every time
  and written to be idempotent (Rails), leaves every author to guard against duplicates; with a record, a seed is
  plain inserts and `peirce seed` is safe at every deploy. No checksum: a seed that already ran has done its work,
  and new data is a new seed. A seed that throws is rolled back and not recorded, so it is tried again.
- **Same sources and order as the migrations**: the application's `seeds/`, then `modules/<name>/seeds/` in the order
  of `PEIRCE_MODULES`. `peirce seed` refuses to run with pending migrations: seeds are written for the latest schema.
- **Development seeds**: `NNNN_description.dev.php` runs only with `APP_ENV=development`, for demo content.
  It is not recorded in production, so the same database moved to development would still get it.
- **The first administrator** is the seed `auth/0001_admin.php`, which runs in production too: `ADMIN_EMAIL` gets the
  `admin` role through `auth_invite()`, which creates the account with an unusable password (the Argon2id hash of a
  random token) and emails a link to choose one, the same single-use link of D28 with its own text ("invite").
  So no password is ever written in a file, an environment variable or the shell history, and the account belongs to
  whoever reads that mailbox, as with the registration. Without `ADMIN_EMAIL` the seed throws: a project with the
  auth module needs an administrator. An existing account only gets the role, without an email.
  The deploy (later `peirce deploy`) runs `peirce migrate` and then `peirce seed`.
- **`peirce dev` does not seed**: it would need `ADMIN_EMAIL` before the environment can start. Seeding is one
  explicit command.

## D38 — `peirce new`: modules with manifests, `VERSION`, the global `peirce` passes commands to the project

- **Where the files come from**: for now `peirce new` copies from the framework's clone, which is a working project
  itself: its application files (`views/home.php`, `about.php`, the layout…) are the starting point of every new
  project, so they are tested here and there is a single copy. Later the files will come from Peirce's GitHub
  (a release of the given `VERSION`): done in D46, the clone stays the source with `--local`. So `about.php` is a static page: a starting point cannot read a table that
  a new project does not have.
- **`--with module,…`, not one flag per module** (supersedes D18): with ten modules, fixed flags along a chain would not
  scale. Each module has a manifest, `modules/<name>/module.php`, returning `['requires' => [...], 'test_env' => [...]]`.
  `peirce new myblog --with blog` adds what blog requires and writes `PEIRCE_MODULES` in an order where every module
  comes after what it needs (`config_module_order()`); a cycle or an unknown module stops it. The manifest is read by
  the CLI only, never by requests.
- **Test variables belong to the modules**: the test server took `AUTH_PWNED_URL` and `BLOG_COMMENTS` from
  `lib/test.php`, a framework file, against D35. Now each module declares them in `test_env`, and the server collects
  them from the modules in `PEIRCE_MODULES`; core variables win. A module's fixtures live in `tests/fixtures/<module>/`
  and are copied with it.
- **`VERSION`**, a framework file, is the framework's version; `peirce.lock` records it with the SHA-256 of every
  framework file. Not `git describe`: it would need git at runtime and fail on a downloaded archive. Git tags use the
  same number.
- **No `git init`**: `peirce new` prints the commands; the repository is the developer's.
- **The global `peirce` passes commands to the project, as `rails` does**: run inside a project (a directory with
  `peirce.lock`, or below one), every command but `new` is run by the project's own `./peirce` (`pcntl_exec()`, so
  signals and the exit code go straight to it). Outside a project the global `peirce` works on its own directory, the
  framework's clone. *Amended:* the global `peirce` works on the directory it is run in, never on a clone the developer
  is not in. Inside another clone of the framework (its own `peirce` and `bootstrap.php`) it passes the commands to
  that clone's `peirce`, as for a project: `peirce test` in a working copy ran the tests of `~/.peirce`, an older
  version without its CSS, and reported 92 errors that were not there. Outside both only `new` and `help` work. `new` refuses to run from a project, inside a project, inside the framework's directory, or onto
  an existing path.
- **The CSS is built by `new`** with Tailwind, when it is in the `PATH`: every page links `public/css/style.css`
  (`view_asset()`), so without it every page is a 500. For the same reason the test server refuses to start without it,
  with the command to build it.
- **What is copied** (D35): the framework files as they are; the application files `input.css`, the Caddyfiles,
  `public/favicon.svg`, `seeds/`, the views that are not framework files, `tests/views/` (a starting test of the core
  pages) and, for each module, `modules/<m>/`, `tests/modules/<m>/`, `tests/fixtures/<m>/`. Written: `app.php` (this
  repository's, with the project's name and modules), `public/robots.txt` without the rules of the modules left out,
  `.gitignore` without the lines of the framework repository, a short `README.md`, `peirce.lock`.
- **Tested for real**: the framework's tests generate a project for each module in a temporary directory and run the
  project's own tests there, each module in the smallest project that has it.

## D39 — A local `.env`, read by the CLI

`peirce seed` in development needed `APP_ENV`, `MAIL_URL`, `MAIL_FROM`, `APP_URL` and `ADMIN_EMAIL` on the command line,
since only `peirce dev` set development values, for its own processes. So the local configuration goes in a file:

- **`.env`, `NAME=value`**, not `.ini`: the de facto standard, the shell's syntax, and the format of systemd's
  `EnvironmentFile`, which a VPS deploy can use. `parse_ini_file()` would turn `yes`, `no`, `null`, `true` into other
  values and gives meaning to characters like `!`, `(`, `{`. `config_env_parse()` is strict and small: comment lines,
  optional `export ` and quotes, nothing else; a malformed line throws, without showing the value.
- **Read by `./peirce`**, at the start of every command, and passed to the processes it starts: FrankenPHP under
  `peirce dev` gets it, requests do not read files on their own (no parsing per request, no side effect in the
  bootstrap). **The real environment wins**, so `APP_ENV=production ./peirce seed` still works next to a `.env`.
- **Not for `peirce test`**: tests must give the same result on every machine and in CI; an `APP_ENV=development` in
  `.env` would break the tests of the production default. Not for `new`, which works on another directory.
- **One source for the development values**: `cli_env_development()`, which `peirce new` writes into the project and
  `peirce dev` writes when `.env` is missing (this repository too). `peirce dev` no longer has defaults of its own;
  it changes only `MAIL_URL` to `log://` when Mailpit is missing.
- **12-factor holds**: `.env` is a local convenience, never committed (it was already in `.gitignore`); in production
  the configuration is the server's environment. No `.env.example`: the variables are documented in
  `docs/structure.md`, a second list would drift.

## D40 — Lighthouse measured on a generated project

`peirce new lhdemo --with blog`, `peirce dev`, `peirce seed` (demo content), then Lighthouse 13.8 (default mobile
profile, headless Chromium) on `/`, `/about`, `/blog`, a post, `/auth/login`, `/auth/register`, `/auth/password-reset`.
Performance and best practices were 100 everywhere; three problems, fixed:

- **Links in running text** relied on colour alone (WCAG 1.4.1, `link-in-text-block`): `peirce.css` set the underline's
  colour and offset but not the underline, which Tailwind's preflight removes. Links inside `p`, `li`, `dd`, `td`,
  `blockquote`, `figcaption`, `small` are now underlined; navigation, headings and buttons keep their own look.
- **Headings of a post skipped a level** (`heading-order`): `##` became `<h3>` right after the page's `<h1>`.
  Headings are now relative (amends D33): the highest one used in the post becomes `<h2>` and the others follow it.
  Writing `#` gives what it gave before. A level the author skips stays skipped.
- **`robots.txt` blocked `/auth/`** (`is-crawlable`, SEO 63): login and registration are public pages, and blocking
  them gains nothing, since `robots.txt` is not protection. Only the reserved areas are disallowed now (amends D36).

After the fixes every page scores 100 in the four categories. Two effects of the measuring environment are not page
problems: intermittent `NO_NAVSTART` trace errors, and an intermittent layout shift of the whole `<body>` on some runs
while every frame of the filmstrip is identical (no web fonts, no images, CSS render-blocking by design). They come from
Lighthouse driving a headless Chromium-based browser (Vivaldi here); a rerun gives 100. The insights that do not score
are accepted: the stylesheet is render-blocking (inlining it would need `style-src 'unsafe-inline'`, against the CSP of
D9), and the hot reload files and the favicon have no long cache (development only, and D36).

Measured again before v0.1.0 (Lighthouse 13.8, Vivaldi headless), adding the pages of D45: `/auth/verify` (email code
and authenticator app), `/auth/confirm`, `/dashboard`, `/dashboard/profile` (also with the QR code). All 100, except
SEO 63 on the dashboard pages: `is-crawlable`, because `robots.txt` disallows the reserved area on purpose (D36) and
they need a login anyway. The new "Agentic browsing" category is 100 too. The environment effects above showed up again
(a layout shift on `/auth/login`, a missing score on a post) and were gone on a rerun.

## D41 — Atom feed of the blog, sitemap of the site

- **The sitemap is the site's, served by the core** at `/sitemap.xml` (`views/sitemap.php`, a framework file): the
  protocol lets a sitemap list only URLs under its own directory, so a `/blog/sitemap.xml` could not hold the home
  page. It has the core pages of `PEIRCE_PAGES` and asks every module of `PEIRCE_MODULES` for its public URLs through
  a function with the module's prefix, `<module>_sitemap()`, if it exists: the explicit list of modules stays the only
  list, and a module without public pages (auth, dashboard) simply has no such function. A path that is not local
  throws. The other development pages are not listed; `/sitemap.xml` exists in production too.
- **`robots.txt` does not announce it by itself**: the `Sitemap:` line needs an absolute URL, which a static
  application file cannot know; the generated file has the line commented, to fill in with the real domain.
- **The feed is Atom** (RFC 4287), not RSS: a real standard with required ids and dates and a declared content type.
  `/blog/feed.xml`, the latest `BLOG_FEED_SIZE` (20) posts with their full HTML (`blog_markdown()`), `xml:base` so that
  local links work in readers. Entry ids are tag URIs (`tag:host,day-created:blog/<id>`): a changed slug or title does
  not make readers show a post again. Absolute URLs come from `APP_URL`, never from the `Host` header.
- **XML is written with `xmlwriter_*`**, the procedural API of PHP's XMLWriter: it escapes and keeps the document
  well formed, without string concatenation.
- **Two additions to the contract with pages**: `$g_layout = null` sends the output as it is (for XML, with its own
  `Content-Type`), and `$g_alternates` lists `<link rel="alternate">` for `_head.php`, so the blog's pages announce
  the feed to browsers and readers while `_head.php` stays a framework file.

## D42 — Debian 13 as the server's operating system

The production server runs Debian 13 "trixie", the current stable release: no snaps, advertising or telemetry, a long
support window (about three years of security updates, then LTS until about 2030), offered as an official image by
every VPS provider, and the same apt and systemd world as the Debian- and Ubuntu-based desktops used for development.
The distribution's PHP does not matter: FrankenPHP is installed as a single static binary with PHP 8.6 inside (D3).
VPS hardening and deploy are written for it: apt, systemd units, nftables, `unattended-upgrades`.

Considered: AlmaLinux or Rocky 10 (ten years of support, but SELinux enforcing and a different toolset make hardening
and deploy heavier), Alpine (musl and OpenRC instead of systemd, rare on VPS images), Fedora Server (releases supported
for about 13 months, too short for a server). Ubuntu was left out for its snaps and advertising.

## D43 — Production: server layout, hardening, deploy, backups, secrets

Decisions for v0.1.0; the commands are written one at a time, each with its tests and documentation.

- **FrankenPHP is the static binary** of the GitHub releases, with a pinned version: the same runtime as in
  development, PHP 8.6 inside. Its checksum cannot be pinned: FrankenPHP rebuilds the binaries of the latest release in
  place on a schedule (same version, updated libraries; found when CI failed the day after pinning one). What is
  checked is where a build comes from: CI runs `gh attestation verify --repo php/frankenphp` (a Sigstore-signed build
  provenance); `peirce harden` reads the SHA-256 GitHub publishes for the release and goes on only if php/frankenphp
  has an attestation for it, then the server checks the download against that hash. Tailwind publishes no
  attestations and has not rebuilt its assets: its checksum stays pinned in the workflow. The apt packages of `pkg.henderkes.com` were considered: updates through
  apt, but a third-party repository whose documentation lists PHP 8.2–8.5.
- **One application per server** for now: only one FrankenPHP can bind ports 80 and 443, and several applications
  would share its configuration and restarts. To revisit when needed.
- **Server layout**: a system user for the application; `/srv/<app>/releases/<time>/`, one per deploy, and a
  `current` symlink to the live one; `/srv/<app>/shared/` for the database (`DB_PATH`) and its backups; environment
  variables in `/etc/<app>/env`, readable only by the application. A systemd service runs FrankenPHP with sandboxing
  (`ProtectSystem`, `NoNewPrivileges`, writes only to `shared/`) and `CAP_NET_BIND_SERVICE` instead of root. Logs go to
  the journal (12-factor); `peirce logs` shows them over SSH.
- **One source for the server rules**: headers, CSP, caching, compression and PHP move to a snippet imported by both
  `Caddyfile.dev` and the production `Caddyfile` (application files), so development stays aligned with production
  (D13). Production adds the real domain with automatic HTTPS, HSTS and the `www` redirect, and has no hot reload or
  Mercure.
- **`peirce harden [user@]host`**, run as root over SSH and safe to run again: updates and `unattended-upgrades`,
  two accounts with the developer's SSH key, SSH by key only and no root login, nftables with only 22, 80, 443 and
  443/udp (HTTP/3) open, UTC, then FrankenPHP, the application's user, directories and systemd service. The SSH port is
  not moved (obscurity is not security) and there is no fail2ban, since passwords are off.
- **Two accounts, so a CI key is not root**: closing root login and being safe to run again collide, since the second
  run cannot log in as root. So `admin` is the developer's account, with sudo, and every run after the first one
  connects as `admin`; `deploy` is used by deploys, local and from CI, and sudoers lets it do only what a deploy needs:
  write `/etc/<app>/env`, restart the service, run FrankenPHP as the application's user. Root's login by key only
  (Debian's default) was the alternative with one account fewer, but keeps root reachable from the network.
- **The script is generated, not kept in a file**: `lib/server.php` writes it from pure functions (the service, the
  firewall, the SSH and sudo rules), which the tests check with the same tools the server uses (`bash -n`,
  `visudo -c`, `nft -c` in a network namespace, `systemd-analyze verify`); `--print` shows it before it runs.
- **How the scripts reach the server**: each is sent on ssh's standard input to `bash -s`, wrapped in a function
  that runs with `< /dev/null`. Otherwise bash reads the script as it goes, and the first command that reads standard
  input (FrankenPHP, apt, sudo) swallows the rest of it: the script would end early with exit code 0. The deploy and
  rollback scripts are tested by running them on a fake server, a temporary directory with stand-ins for sudo, curl
  and sleep, which is how that case was caught.
- **The production environment on the server** is written as `NAME='value'`: systemd and config_env_parse() both read
  single quotes literally (`$`, `#` and backslashes included), so the service and the CLI see the same values. A value
  with a single quote is refused rather than escaped. `DB_PATH` is the server's, written by the deploy, never in
  `.env.production`. The release's `.env` links to `/etc/<app>/env`, so `peirce migrate` there reads it like any `.env`.
- **Releases are named `<UTC time>-<commit>`** (`20261213T090500Z-1a2b3c4d5e6f`): sorting the names sorts the
  releases, which is how the deploy keeps the last 5 and the rollback finds the previous one. The site is checked from
  the server (`curl --resolve` to 127.0.0.1), so a DNS or network problem on the way is not taken for a broken release.
- **The fingerprint is of the variables, not of the file**: the SHA-256 of the parsed variables, sorted, one
  `NAME=value` per line. A secret may come back from CI with another final newline, and a comment or a reordering
  changes nothing deployed: only a different value is a difference. When the comparison cannot be made (no
  `.env.production` on this machine, no fingerprint on GitHub, `gh` failing) the check says why and lets the push or
  deploy go on; only a real difference stops them.
- **What is deployed is what is committed**: `git archive` of HEAD plus the minified CSS built locally (the server
  needs no Tailwind), sent as a tar stream over SSH, without rsync. A dirty working tree stops the deploy.
- **Deploy sequence**: extract into a new release and link `shared/`; back up the database (`peirce backup`, at every
  deploy); `peirce migrate` and `peirce seed` with the production environment; move `current`; restart the service
  (about a second of downtime, accepted: the applications are not mission critical); check that `/` answers, and
  go back to the previous release by itself if it does not. The last 5 releases are kept; `peirce rollback` moves
  `current` back.
- **Rollback and forward-only migrations (D20)**: a rollback restores code, never the schema. For v0.1.0 only
  compatible migrations are written (new tables, columns with a default, indexes), which the previous code ignores;
  a column is removed or renamed in two releases, first the code that stops using it, then the migration. The backup
  taken before migrating is the way out when a migration goes wrong.
- **Backups**: `peirce backup` copies the database consistently with `VACUUM INTO`, also while the application writes;
  a systemd timer runs it every night and 14 copies are kept in `shared/backups/`. Off-server copies (Litestream to S3
  storage, provider snapshots) come after v0.1.0.
- **Deploy from CI**: GitHub Actions runs `peirce test` on every push and pull request and, on `main`, if it passes,
  `peirce deploy`, with the SSH key and the production environment in secrets. The workflow is one file for the
  framework and for every project (an application file): the deploy job runs only when the repository variable
  `ENV_PRODUCTION_SHA256` exists, so never in Peirce's own repository. CI has an SSH key of its own, added by
  `peirce harden --ci-key` to the deploy account only, and the server's host key as a secret (`ssh-keyscan`), so it
  never trusts the first host that answers. FrankenPHP and Tailwind are pinned with their SHA-256; a test keeps
  CI's FrankenPHP the same as the server's. YAML anchors avoid repeating the installation in the two jobs.
- **The production environment** is `.env.production` on the developer's machine (ignored by git, `.env.*`), which
  `peirce deploy` writes to `/etc/<app>/env`; in CI the same content is a secret. GitHub secrets cannot be read back,
  so the two are compared by fingerprint: `peirce secrets push` uploads the file as one secret, `ENV_PRODUCTION`, and
  its SHA-256 as a readable repository variable. `peirce deploy` checks the local file against that variable, CI checks
  the secret against it: a mismatch stops the deploy. A SHA-256 of a file of keys and passwords does not reveal them.
- **A pre-push hook closes the gap** of a push to `main` with a local file that was changed but not uploaded, where CI
  would deploy the old secret without noticing: `.githooks/pre-push`, versioned and enabled with `core.hooksPath` by
  `peirce secrets push`, calls `./peirce secrets check` (the logic stays in the CLI, tested) and blocks the push on a
  mismatch. Without a local `.env.production` (a push from another machine) it warns and lets the push through.

## D44 — OWASP ASVS 5.0 level 2: the checklist and its choices

The target set in the PRD is checked requirement by requirement in `docs/security.md`: every level 1 and 2
requirement (253) with its status, and the inventories ASVS asks for (communications, components, keys, sensitive
data, logs). The ASVS text is not copied (it is CC BY-SA): each row says in our words what the framework does.

- **Statuses**: Met, Partial, Gap, App (it depends on the application's data and rules, the framework gives the
  tools), N/A (technology the framework does not use: OAuth, WebRTC, GraphQL, uploads, JWT). A project that adds one
  of them takes on its requirements.
- **Security events through one function**, `log_security()`, with dotted names (`auth.login.failed`), `warn` for
  failures and denials: one field to filter on in the journal. Failed logins log `log_account()`, a short hash of the
  email, never the email: the logs are less sensitive than the database, and the hash still correlates attempts.
- **The site's own words** are refused as passwords (6.2.11) from what the framework already knows (email, site and
  project name, domain) plus `AUTH_CONTEXT_WORDS` for the project's.
- **Sessions with data are never cached** (`Cache-Control: no-store` from `sess_respond()`), pages without a session
  stay cacheable; logout sends `Clear-Site-Data`.
- **Administrators end sessions with functions, not pages yet**: `auth_disable()` and `auth_end_sessions()`.
- **Production PHP never displays errors** (`php_ini` in the production `Caddyfile`): the handlers already show a
  generic page, this covers what happens before they exist.
- **Releases carry only what runs**: `tests/`, `docs/` and `dev/` stay out of the archive.
- **Timeouts kept at 2 hours idle and 12 hours absolute**, justified by the kind of site Peirce is for; a project with
  more sensitive data shortens them through the environment.
- **Open gaps**, in the TODO: multi-factor authentication (TOTP, since WebAuthn needs JavaScript in the page, D9),
  users listing and ending their own sessions, logs shipped to a separate system.

## D45 — Second factor: offered by the application, chosen by the user

- **Two methods, both opt-in.** `AUTH_SECOND_FACTORS` (empty by default) lists what the application offers: `'totp'`
  (an authenticator app) and `'email'` (a code by email). Each user turns one on in their profile; a user who did is
  always asked for it, even if the application stops offering it, so protection is never dropped silently. The
  environment can override the list, which is also how the tests offer both.
- **TOTP as RFC 6238 with SHA-1, 6 digits, 30 seconds**: the only combination every app supports. One step of drift
  either way; the last step used is stored, so a code works once. The key is stored as it is: the server must compute
  the codes.
- **Email codes are offered, but are not a factor for ASVS** (V6.6 excludes email). They still stop someone who has
  the password and not the mailbox, which is the common case (reused passwords). With them a password reset logs in
  directly, since the link proves the same mailbox; with an authenticator app it does not (ASVS 6.4.3).
- **Recovery codes instead of a fallback to email**: falling back to email would make the app no stronger than the
  mailbox. Ten codes of 120 bits, SHA-256 at rest (enough above 112 bits, ASVS 6.5.2). Beyond them, an administrator
  turns the factor off after checking who is asking.
- **The QR code is drawn on the server** (`lib/qr.php`, byte mode, level M, versions 1-10): no JavaScript (D9), no
  external service that would see the key, no dependency (D1). It is tested against an independent encoder.
- **The pending login lives in the session** (`_challenge`, 10 minutes, 5 attempts), not logged in: nothing else to
  store, and it is bound to that browser (ASVS 6.6.2).
- **Sensitive changes need a recent login** (15 minutes) rather than a password field on every form: the "full
  reauthentication" of ASVS 7.5.1 means every factor, and `/auth/confirm` reuses the login with its second step.
  The password change keeps its current-password field too (ASVS 6.2.3).
- **Sessions carry their device and IP from the login**, so the profile can list them; ending one needs a recent login
  (ASVS 7.5.2). Session keys in the form are the SHA-256 stored in the database, never the tokens.
- **Not yet: a mandatory second factor**, which ASVS 6.3.3 wants at level 2: it needs an enrolment step at the first
  login.

## D46 — `peirce new` from a GitHub release

- **A project comes from a release, not from whatever the clone holds**: the global `peirce` is a clone that may sit
  on any commit; a release is a version that was tested and tagged. `peirce new` takes the latest release, or
  `--version`, and records its number in `peirce.lock`, so `peirce update` will know where a project starts from.
- **The release's own code writes the project**: the archive of the tag is extracted in a temporary directory and its
  `peirce new --local` runs there. The installed CLI does not need to know the file layout of every version.
- **`--local` keeps the old behaviour**: copying the clone, for the framework's development and its tests, which make
  real projects from the working tree.
- **The archive is GitHub's archive of the tag `v<version>`**, fetched over HTTPS; it must contain that `VERSION`, so a
  tag pushed without updating `VERSION` is refused. No asset to build and upload, no checksum file next to the
  archive: a checksum from the same place adds nothing.
- **Tags are `v` plus the number** (`v0.1.0`), with the number alone in `VERSION`.

## D47 — `install.sh`: one command to install the global `peirce`

- **`curl … | sh`, from `main`**: three manual steps (clone, link, `PATH`) become one, and `main` holds only releases
  (the branch flow of the release, see docs/cli.md), so the script and the clone are always the latest release.
- **POSIX sh, not bash**: it must run before anything is installed, whatever shell the user has. Everything is in
  `main()`, called on the last line, so a download cut halfway runs nothing.
- **It edits one startup file, once**: the one of `$SHELL` (zsh, bash, fish, else `.profile`), and only when
  `~/.local/bin` is not already in the `PATH`; the line is not added twice, and the script says what it added.
- **Run again, it updates** (`git pull --ff-only`); a clone with local changes is left alone, with a message.
- **Unix only, said everywhere**: the CLI uses `pcntl_exec()`, `tar` and `ssh`, so Windows means WSL. No PowerShell
  installer: it would install a CLI that cannot run there.
- **Not a framework file**: projects do not get it; it lives in the repository root for raw.githubusercontent.com.
