![Peirce PHP](assets/logo.png)

A minimal, opinionated PHP framework: no Composer, no classes, just functions and modern PHP 8.6.
Stack: FrankenPHP, SQLite, Tailwind 4, htmx 4.

Development requirements (FrankenPHP, Tailwind CLI, Mailpit) are in the [README](https://github.com/peirce-php/peirce#readme).

> The documentation grows with the code: every part that is implemented is documented here (D15).

## Contents

- [Philosophy and principles](philosophy.md): why Peirce is the way it is, and when it is not the right choice
- [Structure](structure.md): directories, bootstrap, request lifecycle, contract with pages
- [Libraries](libraries.md): reference of the `lib/` functions
- [Modules](modules.md): how modules are made and loaded, reference of their functions
- [Migrations](migrations.md): how the database schema evolves
- [Seeds](seeds.md): data every installation needs, the first administrator, demo content
- [Project CLI](cli.md): the `peirce` command
- [Production](production.md): the server, how it is prepared, deploys, rollbacks, backups and logs
- [Tests](test.md): how to write and run them, reference of `lib/test.php`
