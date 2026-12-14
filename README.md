![Peirce PHP](docs/assets/logo.png)

# Peirce

**The Pragmaticist Web Framework.** No Composer, no classes, just functions and modern PHP 8.6.
Stack: FrankenPHP, SQLite, Tailwind 4, htmx 4. Documentation: [docs/](docs/index.md).

## Installation

```sh
git clone https://github.com/peirce-php/peirce.git ~/.peirce
ln -s ~/.peirce/peirce ~/.local/bin/peirce
peirce new myblog --with blog     # see docs/cli.md
```

`peirce new` makes the project from the latest release on GitHub (`--version` picks another, `--local` copies the
clone itself). Updating the global command is `git pull` in `~/.peirce`. Inside a project, `peirce <command>` runs the
project's own `./peirce`.

## Development requirements

Three standalone binaries, no package manager:

- [FrankenPHP](https://frankenphp.dev) (PHP 8.6 built in): server, CLI and tests
- [Tailwind CSS CLI](https://tailwindcss.com/blog/standalone-cli) (standalone, v4): builds `public/css/style.css`
- [Mailpit](https://mailpit.axllent.org): catches the emails sent in development (SMTP on `localhost:1025`, web UI on `http://localhost:8025`)

```sh
./peirce dev     # https://localhost:8443, emails on http://localhost:8025; Ctrl+C stops everything (writes .env the first time)
./peirce test
```

## License

[MIT](LICENSE) © 2026 Massimiliano Bertinetti. A project made with `peirce new` gets this license as `PEIRCE-LICENSE`,
for the framework's files in it; its own code is yours, under the license you choose. Third-party files keep their
own licenses: htmx (`public/js/htmx.min.js`) and the hot reload client (`dev/hot-reload/`, MIT).
