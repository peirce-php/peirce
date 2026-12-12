# Peirce

A minimal, opinionated PHP framework: no Composer, no classes, just functions and modern PHP 8.6.
Stack: FrankenPHP, SQLite, Tailwind 4, htmx 4. Documentation: [docs/](docs/index.md).

## Development requirements

Three standalone binaries, no package manager:

- [FrankenPHP](https://frankenphp.dev) (PHP 8.6 built in): server, CLI and tests
- [Tailwind CSS CLI](https://tailwindcss.com/blog/standalone-cli) (standalone, v4): builds `public/css/style.css`
- [Mailpit](https://mailpit.axllent.org): catches the emails sent in development (SMTP on `localhost:1025`, web UI on `http://localhost:8025`)

```sh
./peirce dev     # https://localhost:8443, emails on http://localhost:8025; Ctrl+C stops everything
./peirce test
```
