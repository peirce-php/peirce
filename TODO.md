# TODO

Milestone: **v0.1.0** (first public push) — core, auth, dashboard and blog modules, complete CLI, documentation. See the PRD.

An item is checked off only with its tests (D16) and documentation (D15) in the same change.

## Setup

- [x] `git init` (local only until v0.1.0)
- [x] `README.md` with the development requirements (FrankenPHP, Tailwind CLI, Mailpit)
- [x] `Caddyfile.dev` aligned with production (D13): `encode`, asset caching,
      security headers and CSP, `https://localhost:8443`, FrankenPHP hot reload (D14)
- [x] Check the CSP in Chrome on pages using htmx (no console errors)
- [x] Production Caddyfile (compression, asset caching, security headers, HTTPS), shared snippet with Caddyfile.dev (D43)
- [x] `peirce` CLI skeleton with the `test` command and `lib/test.php` (D16)
- [x] Tests for the parts already done (stream logs, security headers and CSP, 404, htmx fragment)
- [x] `bootstrap.php` and the `lib/` directory
- [x] Move `db_connection` to `lib/db.php`, memoized, with PRAGMAs
      (`journal_mode=WAL`, `foreign_keys=ON`, `busy_timeout`), path from an environment variable
- [x] Stream logs (12-factor, D7) instead of the `logs/error_log.txt` file
- [x] Error handler: status 500, error page with layout, clean buffer
- [x] Everything in English (D17)

## Front controller

- [x] Routing on the path without query string (`parse_url(..., PHP_URL_PATH)`)
- [x] Switch on the first segment, modules via `require` (no modules yet)
- [x] Choose the layout from `HX-Request-Type` (htmx 4), not just `HX-Request`
- [x] `/styleguide` and `/htmx` only in development (`APP_ENV`, D31)

## Libraries

- [x] `config.php` — reading environment variables
- [x] `log.php`, `errors.php`
- [x] `http.php` — path, method, `http_wants_fragment()`, `http_redirect()`
- [x] `security.php` — `e()`, CSRF token + Sec-Fetch-Site checked by the front controller (D22); security headers stay in the Caddyfile
- [x] `db.php` — connection, typed prepared queries (`db_all`, `db_one`, `db_value`, `db_run`), `db_transaction`
- [x] `sess.php` — our own sessions in SQLite (D21), `__Host-sid` cookie `HttpOnly` `Secure` `SameSite=Lax`, idle and absolute timeouts
- [x] `validate.php` — rules as callables, partial application, first error per field
- [x] `flash.php` — messages in the session, shown once by the layout
- [x] `ratelimit.php` — fixed windows in SQLite, hashed keys, 429 with `Retry-After` (D25)
- [x] `mail.php` — SMTP client with STARTTLS/TLS, `log://`, HTML layout `views/_email.php` (D26)
- [x] `view.php` — `$g_title` and `$g_description` required per page, `view_render()` for partials

## Modules

- [x] Explicit list of modules `PEIRCE_MODULES` for functions and migrations (D24)
- [x] Module routes from `PEIRCE_MODULES`, no `case` lines; names checked by `config_modules()` (D29)
- [x] auth functions (`modules/auth/functions.php`, D23): Argon2id, `auth_login()` with `sess_regenerate()`, `auth_require()`, `auth_can()`, `auth_deny()`
- [x] auth pages (D28): users table (module migration), `/auth/login`, `/auth/logout`, `/auth/register`,
      `/auth/password-reset`, `/auth/password`; breached passwords via Pwned Passwords
- [x] auth: `auth_nav()` partial with the account links, to add to a layout's `<nav>` (the dashboard will always show it)
- [x] dashboard (D30): layout with sidebar, `/dashboard`, sections from `PEIRCE_MODULES` (`/<module>/dashboard`)
- [x] dashboard: sections by permission (`<module>.dashboard`, `AUTH_POLICY` with admin => everything), `/dashboard/profile` for every user (D32)
- [x] blog (D33) — posts in the dashboard (reduced Markdown, drafts, preview), public reading, optional comments
      (`BLOG_COMMENTS`) with moderation and anti-spam
- [x] blog: Atom feed `/blog/feed.xml`; `/sitemap.xml` of the site, modules add their URLs (D41)
- [ ] blog: image uploads, tags and categories (after v0.1.0)

## Quality

- [x] htmx script with `defer`, CSS with `--minify` (in development too) (D36)
- [x] Versioned URL for every asset: `view_asset()` (D36)
- [x] Favicon and `robots.txt` (D36)
- [x] Remove the `onclick` handlers from `views/styleguide.php`: CSS-only theme switch
      (radio + `html:has(...:checked)`, not persistent: the styleguide is only a demo)

## Project CLI

- [x] Installation by clone + symlink; framework files apart from application files (D34)
- [x] Split framework and application files (D35): `app.php`, core page routes, `lib/css/peirce.css`; database named after the project
- [ ] `peirce update` — replaces the framework files of a project, shows the differences of the others (after v0.1.0?)
- [x] `peirce new <name> [--with module,…]` (D38) — module manifests, `VERSION` and `peirce.lock`, CSS built,
      generated projects tested; the global `peirce` passes commands to the project
- [x] `peirce new` from Peirce's GitHub (a release of `VERSION`), `--version`, `--local` for the clone (D38, D46)
- [x] `peirce dev` — migrations, FrankenPHP with the development Caddyfile + Tailwind in watch mode + Mailpit (if installed) (D27)
- [x] Migrations (D20): `lib/migrate.php`, `peirce migrate`, core `migrations/`
- [x] Local `.env` read by the CLI, written by `new` and `dev` (D39)
- [x] Seeds (D37): `peirce seed`, run once, `*.dev.php` development only; first administrator from `ADMIN_EMAIL` with an invite link
- [x] VPS hardening (Debian 13, D42, D43): `peirce harden`; checked with bash, visudo, nft and systemd-analyze, not yet run on a real server
- [x] Deploy from the terminal (D43): `peirce deploy`, `rollback`, `backup` (with the nightly timer), `logs`; checked on a fake server, not yet on a real one
- [x] `peirce secrets push|check`, the fingerprint check in `peirce deploy`, pre-push hook (D43)
- [x] Lighthouse 100/100 measured on a generated project (D40); repeat before every release
- [x] ASVS 5.0 L2 checklist (D44): `docs/security.md`, security events in the log, the site's words refused as passwords, no-store and Clear-Site-Data, `auth_disable()`/`auth_end_sessions()`
- [x] Second factor, opt-in (D45): authenticator app (TOTP, QR code with `lib/qr.php`, recovery codes) and code by email, `/auth/verify`, `/auth/confirm`
- [x] ASVS 7.5.2: users see their sessions and end them (dashboard profile)
- [ ] ASVS 6.3.3: a second factor the application can make mandatory (enrolment at the first login) (after v0.1.0)
- [ ] ASVS 16.4.3: logs shipped to a separate system (after v0.1.0)
- [x] `peirce test` in CI (GitHub Actions): `.github/workflows/ci.yml`, with the deploy job (D43); the deploy job not yet run (no server)

## Documentation (D15)

- [x] Set up `docs/` for GitHub Pages with Jekyll (`_config.yml`, `index.md`)
- [x] Philosophy and principles (`docs/philosophy.md`)
- [x] Project structure and the front controller / modules / pages contract
- [x] Reference of the `lib/` functions (written together with each library; done: config, log, errors, http, db, sess, security, validate, flash, ratelimit, view, mail, sitemap, qr, migrate, seed, test; server in production.md)
- [x] auth, dashboard, blog modules (`docs/modules.md`)
- [x] Project CLI (written together with each command; done: `new`, `test`, `migrate`, `seed`, `dev`, `harden`, `deploy`, `rollback`, `logs`, `backup`, `secrets`, `help`)
- [x] Enable GitHub Pages (branch `main`, directory `/docs`): https://peirce-php.github.io/peirce/
