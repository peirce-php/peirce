# PRD — "Peirce" PHP framework

## Vision

A minimal, strongly opinionated PHP framework for server-rendered web applications.
Zero dependencies, zero JS build, a single binary (FrankenPHP) from development to production.
The code must stay readable from top to bottom: no magic, no unnecessary abstractions.

## Principles

1. **No external PHP dependencies.** No Composer, no JS package manager.
   htmx and Tailwind are stack choices, not PHP dependencies: they are included without a package manager.
2. **No OOP.** Only imperative and functional programming. PHP's built-in classes
   (`PDO`, exceptions, `DateTimeImmutable`…) are used only where no procedural alternative exists.
3. **Modern PHP.** PHP 8.6 features are used: pipe operator `|>`,
   partial function application, static closures, `declare(strict_types=1)`.
4. **Page controller.** Each page handles every HTTP method it receives
   (e.g. the same page shows the form, validates it and responds).
5. **Explicit > implicit.** Routes, modules and load order are declared by hand.
6. **English throughout.** Code, comments, messages, tests and documentation are written in English (D17).

## Stack

| Component | Choice |
|---|---|
| Runtime / server | FrankenPHP (development and production) |
| Language | PHP 8.6 |
| Database | SQLite |
| CSS | Tailwind 4, with preset styles for semantic HTML (HTML is written without classes) |
| Interactivity | htmx 4 |

## Non-functional requirements

- **Security:** OWASP ASVS 5.0, level 2.
- **Architecture:** adherence to The Twelve-Factor App.
- **Performance:** Lighthouse 100/100 in all four categories
  (Performance, Accessibility, Best Practices, SEO) with the framework's default settings.
- **Tests:** every part of the framework has automated tests, run with `peirce test`, in CI/CD too (D16).
- **Documentation:** philosophy, structure, public functions and CLI documented in `docs/`
  and published on GitHub Pages (D15).

## Core features

- Front controller with routing on the first path segment and modules loaded with `require`.
- Layout replaceable per module; partial responses for htmx requests.
- DB library on SQLite (single connection, prepared queries, transactions).
- Sessions stored in SQLite.
- Authentication and authorization available throughout the framework.
- CSRF protection, output escaping, security headers, rate limiting.
- Input validation and flash messages.
- Sending email over SMTP (Mailpit in development).
- Centralized error handling, logs as a stream.

## Planned modules

- **auth**: login, logout, password reset (pages) + authentication/authorization functions (always loaded).
- **dashboard**: reserved area with its own layout.
- **blog**: first application module; post management lives *inside* the dashboard
  (it shows how a module plugs into the reserved area), reading is public.

## Project CLI

A single tool, usable from the terminal and from CI/CD, in the style of Kamal but without Docker.
It is written in PHP, runs with `frankenphp php-cli` and uses the framework itself (bootstrap and libraries):

- creating a new project (`peirce new myblog`: the project name gives the database its name, `myblog.sqlite`),
  with the core only or with a set of modules: `--auth`, `--dashboard` (+ auth), `--blog` (+ dashboard and auth), see D18;
- development environment (`peirce dev`): starts FrankenPHP with the development Caddyfile, Tailwind in watch mode and Mailpit,
  which regenerates `public/css/style.css`; FrankenPHP's hot reload must keep working;
- automated tests (`peirce test`);
- database migrations and seeds;
- VPS hardening;
- deploy.

## Milestones

- **v0.1.0** — first public push: core, auth, dashboard and blog modules, complete CLI
  (`new`, `dev`, migrations and seeds, hardening, deploy), documentation published on GitHub Pages.

## Non-goals

- ORM, query builder, DI container, event system.
- A template engine other than PHP itself.
- Custom JavaScript (the only JS is htmx; exception: hot reload, development only, D14), JavaScript build step, frontend framework, SPA.
- Docker or other containers.
- Multi-node horizontal scalability (see [DECISIONS.md](DECISIONS.md)).
- Support for databases other than SQLite.
