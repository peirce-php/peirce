# Philosophy and principles

Peirce is a small framework for server-rendered web applications in PHP 8.6. It is opinionated on purpose: it makes
the choices for you, and it keeps the code short enough that you can read all of it. Every choice below has its
reasons written down in the [decisions](https://github.com/peirce-php/peirce/blob/main/DECISIONS.md) (D1, D2…):
when something looks unusual, the reason is there.

## You can read everything that runs

There is no magic between a request and your page. The front controller, `public/index.php`, is a short file you can
read top to bottom: it loads the bootstrap, checks the CSRF token, picks a module or a page from two explicit lists in
`app.php`, and wraps the output in a layout. No autoloader, no container, no annotations, no events, no hidden
conventions that turn a file name into behaviour.

The same goes for what you install. Peirce has no PHP dependencies and no package manager: no Composer, no npm.
Installing it is cloning a repository (D34); what runs is what you can open in your editor. The development tools are
three standalone binaries: FrankenPHP, the Tailwind CLI, Mailpit.

## Functions, not objects

Peirce has no classes (D1). Libraries are files of functions with a prefix (`db_`, `sess_`, `auth_`…), modules too.
Data moves as arrays, through parameters and return values; a function that needs the database takes an optional
`PDO`. There is no mutable global state in the libraries: the session, for example, is an array the front controller
passes by reference to the functions that change it.

PHP's built-in classes are used only where PHP has no procedural alternative: `PDO`, exceptions,
`DateTimeImmutable`. Modern PHP makes this style comfortable: strict types everywhere, the pipe operator `|>`,
partial application, `match`, static closures.

## Explicit over implicit

What the application is, is written by hand in one place, `app.php`: its name, its modules (in dependency order),
its pages. That list is the only one: it orders the modules' functions and migrations, gives their routes and builds
the dashboard's sections (D24, D29, D30). A URL never becomes part of a path given to `require`: it only selects an
entry of these lists.

The same applies everywhere else. Migrations are numbered SQL files applied in order (D20). Seeds run once and are
recorded (D37). Pages declare their own title and description, and the layout refuses to render without them.
Errors are never hidden: there is no `catch` that returns `null`, and warnings become exceptions.

## The page is the controller

A page handles every HTTP method it receives (D4): the same file shows a form, validates what was sent and answers.
A module receives every request under its own prefix (`/blog/…`) and does its own small switch. There is no router
to configure, no controller class, no separate view model: a page is a PHP file that prints HTML, and PHP is the
template engine.

## HTML first, htmx for the rest

The only JavaScript is htmx (D9). There is no build step for the front end, no framework, no single-page app, and no
JavaScript of your own: not even an inline `onclick`, which the Content Security Policy forbids. Interactions are
solved with HTML and CSS (`<details>`, `<dialog>`, `:has()`, forms) or on the server, with htmx asking for a fragment
of a page instead of the whole page.

Semantic HTML is already styled: `<nav>`, `<form>`, `<table>`, `<button>` look right without classes, and Tailwind
utilities are for the exceptions. Every element is shown in the development styleguide.

## One machine, one binary, one database file

FrankenPHP is the server in development and in production (D3); SQLite is the only database (D2). A Peirce
application is a directory and a database file on one server. Sessions and rate limits live in that database, so the
PHP processes keep no state of their own.

This is a deliberate limit: Peirce does not try to scale across many servers. One modern server with SQLite serves
far more traffic than most applications ever see, and the operational simplicity is worth more than a distribution
you do not need.

## Development is production

The development server applies the same rules as production: HTTPS, compression, caching, security headers, the
same Content Security Policy (D13). What breaks in production breaks first on your machine. Lighthouse can be measured
locally, and the framework aims at 100 in all four categories with its default settings (D40).

Configuration follows [The Twelve-Factor App](https://12factor.net): it comes from environment variables, logs go to
the standard output, processes keep no local state. In development a local `.env` file provides the variables; in
production they are the server's own (D39).

## Secure by default

The target is OWASP ASVS 5.0, level 2. The defaults do the safe thing without you asking:

- every output is escaped with `e()`, every query is prepared;
- every request that is not a GET must carry a valid CSRF token, and the front controller checks it before any page
  runs (deny by default, D22);
- sessions are Peirce's own, in SQLite, with only a hash of the cookie stored (D21);
- passwords use Argon2id and are checked against known breached passwords: only the first five characters of their
  SHA-1 hash leave the server (D28);
- login, password links and comments are rate limited (D25);
- users see a generic error page, details go only to the log.

## Your files and the framework's

A project made with `peirce new` has two kinds of files (D34, D35). *Framework files*, the libraries, the CLI, the front
controller, are not edited by hand: a future update replaces them, so security fixes can reach every project.
*Application files*, `app.php`, your pages, layouts, styles and the modules you chose, are yours to change freely. The
modules are copied into the project, like starter kits: they show how things are done, then they belong to you.

## Tested and documented as it is built

Every part of the framework has its tests, run with `peirce test` (D16), and its documentation here (D15), written in
the same change as the code. The test runner is Peirce's own, a few hundred lines, and it also starts the real server
to test pages over HTTP. Every decision is recorded with its reasons, including the ones that were later changed.

## What Peirce does not do

These are not missing features; they are left out on purpose:

- an ORM, a query builder, a dependency injection container, an event system;
- a template engine other than PHP;
- JavaScript of your own, a JavaScript build, a front-end framework, a single-page app;
- Docker or other containers;
- horizontal scaling across several servers;
- databases other than SQLite.

## When Peirce is not the right choice

- You need several application servers, or a database server shared by other systems.
- Your interface is a rich client application, where most of the logic lives in the browser.
- You want a large ecosystem of ready-made packages, or your team prefers object-oriented frameworks such as
  Laravel or Symfony: they are good at what they do, and Peirce is not trying to be them.

If instead you want an application you can understand completely, that runs on one server with one binary and stays
fast, accessible and secure by default, that is what Peirce is for.
