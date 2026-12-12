# PRD — Framework PHP "Peirce"

## Visione

Un framework PHP minimale e fortemente opinionato per applicazioni web server-rendered.
Zero dipendenze, zero build JS, un solo binario (FrankenPHP) dallo sviluppo alla produzione.
Il codice deve restare leggibile da cima a fondo: niente magia, niente astrazioni non necessarie.

## Principi

1. **Nessuna dipendenza PHP esterna.** Niente Composer, niente package manager JS.
   htmx e Tailwind sono scelte di stack, non dipendenze PHP: si includono senza package manager.
2. **Niente OOP.** Solo programmazione imperativa e funzionale. Le classi built-in di PHP
   (`PDO`, eccezioni, `DateTimeImmutable`…) si usano solo dove non esiste un'alternativa procedurale.
3. **PHP moderno.** Si usano le funzionalità di PHP 8.6: pipe operator `|>`,
   partial function application, closure statiche, `declare(strict_types=1)`.
4. **Page controller.** Ogni pagina gestisce tutti i metodi HTTP che riceve
   (es. la stessa pagina mostra il form, lo valida e risponde).
5. **Esplicito > implicito.** Route, moduli e ordine di caricamento sono dichiarati a mano.

## Stack

| Componente | Scelta |
|---|---|
| Runtime / server | FrankenPHP (sviluppo e produzione) |
| Linguaggio | PHP 8.6 |
| Database | SQLite |
| CSS | Tailwind 4, con stili preimpostati per l'HTML semantico (si scrive HTML senza classi) |
| Interattività | htmx 4 |

## Requisiti non funzionali

- **Sicurezza:** OWASP ASVS 5.0, livello 2.
- **Architettura:** aderenza a The Twelve-Factor App.
- **Prestazioni:** Lighthouse 100/100 in tutte e quattro le categorie
  (Performance, Accessibility, Best Practices, SEO) con le impostazioni di default del framework.
- **Documentazione:** filosofia, struttura, funzioni pubbliche e CLI documentate in `docs/`
  e pubblicate su GitHub Pages (D15).

## Funzionalità del core

- Front controller con routing sul primo segmento del path e moduli caricati con `require`.
- Layout sostituibile per modulo; risposte parziali per le richieste htmx.
- Libreria DB su SQLite (connessione unica, query preparate, transazioni).
- Sessioni salvate su SQLite.
- Autenticazione e autorizzazione disponibili in tutto il framework.
- Protezione CSRF, escaping dell'output, header di sicurezza, rate limiting.
- Validazione input e messaggi flash.
- Gestione errori centralizzata, log su stream.

## Moduli previsti

- **auth**: login, logout, reset password (pagine) + funzioni di autenticazione/autorizzazione (sempre caricate).
- **dashboard**: area riservata con layout proprio.
- **blog**: primo modulo applicativo; la gestione dei post vive *dentro* la dashboard
  (dimostra come un modulo si aggancia all'area riservata), la lettura è pubblica.

## CLI di progetto

Strumento unico, utilizzabile da terminale e da CI/CD, sullo stile di Kamal ma senza Docker.
È scritto in PHP, gira con `frankenphp php-cli` e usa il framework stesso (bootstrap e librerie):

- creazione di un nuovo progetto (`peirce new myblog`: il nome del progetto dà il nome al database, `myblog.sqlite`);
- ambiente di sviluppo (`peirce dev`): avvia FrankenPHP con il Caddyfile di sviluppo e Tailwind in watch,
  che rigenera `public/css/style.css`; deve restare possibile l'hot reload di FrankenPHP;
- migration e seed del database;
- hardening della VPS;
- deploy.

## Traguardi

- **v0.1.0** — primo push pubblico: core, moduli auth, dashboard e blog, CLI completa
  (`new`, `dev`, migration e seed, hardening, deploy), documentazione pubblicata su GitHub Pages.

## Non-obiettivi

- ORM, query builder, DI container, sistema di eventi.
- Template engine diverso da PHP stesso.
- JavaScript custom (l'unico JS è htmx; eccezione: hot reload solo in sviluppo, D14), build step JavaScript, framework frontend, SPA.
- Docker o altri container.
- Scalabilità orizzontale multi-nodo (vedi [DECISIONS.md](DECISIONS.md)).
- Supporto a database diversi da SQLite.
