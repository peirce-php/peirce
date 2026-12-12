# TODO

Traguardo: **v0.1.0** (primo push pubblico) — core, moduli auth, dashboard e blog, CLI completa, documentazione. Vedi PRD.

## Impostazione

- [x] `git init` (solo locale fino alla v0.1.0)
- [x] `Caddyfile.dev` allineato alla produzione (D13): `encode`, cache degli asset,
      header di sicurezza e CSP, `https://localhost:8443`, hot reload di FrankenPHP (D14)
- [x] Verificare la CSP in Chrome sulle pagine con htmx (nessun errore in console)
- [ ] Caddyfile di produzione (compressione, cache degli asset, header di sicurezza, HTTPS)
- [ ] `bootstrap.php` e cartella `lib/`
- [ ] Spostare `db_connection` in `lib/db.php`, memoizzata con PRAGMA
      (`journal_mode=WAL`, `foreign_keys=ON`, `busy_timeout`), path da variabile d'ambiente
- [x] Log su stream (12-factor, D7) invece del file `logs/error_log.txt`
- [ ] Handler errori: status 500, pagina d'errore con layout, buffer pulito

## Front controller

- [ ] Routing sul path senza query string (`parse_url(..., PHP_URL_PATH)`)
- [ ] Switch sul primo segmento, moduli via `require`
- [ ] Decidere il layout in base a `HX-Request-Type` (htmx 4) e non solo `HX-Request`

## Librerie

- [ ] `config.php` — lettura variabili d'ambiente
- [ ] `log.php`, `errors.php`
- [ ] `http.php` — path, metodo, `is_htmx()`, `redirect()`
- [ ] `security.php` — `e()`, CSRF, header di sicurezza
- [ ] `db.php`
- [ ] `session.php` — sessioni su SQLite, cookie `__Host-` `HttpOnly` `Secure` `SameSite=Lax`
- [ ] `auth.php` — Argon2id, `session_regenerate_id` al login, `auth_require()`, `auth_can()`
- [ ] `validate.php`, `flash.php`, `ratelimit.php`
- [ ] `view.php` — `$title` e `$description` per pagina

## Moduli

- [ ] auth (crea il database, D12)
- [ ] dashboard
- [ ] blog — gestione dei post dentro la dashboard, lettura pubblica

## Qualità

- [ ] Script htmx con `defer`, CSS con `--minify`
- [ ] URL versionato anche per `htmx.min.js` (serve con la cache lunga degli asset, D13)
- [ ] Favicon e `robots.txt`
- [x] Togliere gli `onclick` da `views/styleguide.php`: cambio tema solo CSS
      (radio + `html:has(...:checked)`, non persistente: la styleguide è solo una demo)

## CLI di progetto

- [ ] `peirce new <nome>` — crea il progetto e il database `<nome>.sqlite`
- [ ] `peirce dev` — FrankenPHP con il Caddyfile di sviluppo + Tailwind in watch
- [ ] Migration e seed
- [ ] Hardening VPS
- [ ] Deploy (da terminale e da CI/CD)
- [ ] Verifica Lighthouse 100/100
- [ ] Checklist ASVS 5.0 L2

## Documentazione (D15)

- [ ] Impostare `docs/` per GitHub Pages con Jekyll (`_config.yml`, `index.md`, navigazione)
- [ ] Filosofia e principi
- [ ] Struttura del progetto e contratto front controller / moduli / pagine
- [ ] Riferimento delle funzioni di `lib/` (da scrivere insieme a ogni libreria)
- [ ] Moduli auth, dashboard, blog
- [ ] CLI di progetto (da scrivere insieme a ogni comando)
- [ ] Attivare GitHub Pages (branch `main`, cartella `/docs`) al primo push pubblico
