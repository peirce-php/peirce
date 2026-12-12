# CLAUDE.md

Framework PHP minimale e opinionato. Leggi [PRD.md](PRD.md) per gli obiettivi e
[DECISIONS.md](DECISIONS.md) per il perché delle scelte. Lo stato dei lavori è in [TODO.md](TODO.md).

## Regole non negoziabili

- **Niente Composer** e nessuna dipendenza PHP esterna. htmx e Tailwind non rientrano nel discorso:
  non sono PHP, sono scelte di stack, e si includono senza package manager (niente npm).
- **Niente OOP**: vietati `class`, `interface`, `trait`, `enum` con metodi, classi anonime.
  Le classi built-in di PHP (`PDO`, eccezioni, `DateTimeImmutable`) solo se non c'è alternativa procedurale.
- **PHP 8.6 moderno**: `declare(strict_types=1)` in ogni file PHP con logica, tipi su parametri e ritorni,
  pipe operator `|>`, partial function application, `static fn`, `match`. Preferisci funzioni pure su array.
- **Niente stato globale mutabile** nelle librerie: niente `global`, usa parametri o `static` per la memoizzazione.
- **Niente JavaScript custom**: l'unico JS è htmx. Niente file JS propri, niente `hx-on`, espressioni `js:`,
  `onclick` o altri handler inline (CSP, vedi D9). Vale anche per la styleguide.
  Le interazioni si risolvono con HTML/CSS (`:has()`, `<details>`, `<dialog>`, form) o lato server con htmx.
  Unica eccezione: il client dell'hot reload di FrankenPHP in `dev/hot-reload/`, solo in sviluppo (D14).
  Non modificarlo e non usarlo come precedente per altro JS.
- Non introdurre astrazioni elencate nei non-obiettivi del PRD (ORM, container, template engine…).

## Stack

FrankenPHP (PHP 8.6) · SQLite · Tailwind 4 · htmx 4.

## Comandi

`php` non è nel PATH: usa la CLI integrata in FrankenPHP.

```sh
frankenphp run --config Caddyfile.dev                          # server di sviluppo: https://localhost:8443, hot reload
tailwindcss -i ./input.css -o ./public/css/style.css --watch   # CSS in sviluppo
tailwindcss -i ./input.css -o ./public/css/style.css --minify  # CSS di build
frankenphp php-cli script.php                                  # eseguire PHP da CLI
```

`Caddyfile.dev` applica le stesse regole della produzione (compressione, cache, header di sicurezza, CSP)
per misurare Lighthouse in locale (D13). Il certificato locale di Caddy va reso attendibile una volta:
al primo avvio Caddy chiede la password di sudo e lo installa da solo. In alternativa, con il server avviato,
`frankenphp trust` in un altro terminale (usa l'admin API su `localhost:2019`; non lanciarlo con `sudo`).

Per ora `database.sqlite` è solo un database di prova gestito a mano (es. con DB Browser for SQLite): non ci sono migration.
Il database reale lo creerà il modulo auth e prenderà il nome dal progetto (`peirce new myblog` → `myblog.sqlite`), vedi D12.
In futuro creazione del progetto, ambiente di sviluppo (`peirce dev`: FrankenPHP + Tailwind in watch),
migration, seed, hardening della VPS e deploy passeranno dalla CLI di progetto (vedi D10 e D13):
non introdurre script alternativi per queste operazioni.
La CLI è in PHP, gira con `frankenphp php-cli` e usa lo stesso `bootstrap.php` e le stesse librerie del framework:
per questo il bootstrap deve funzionare anche senza contesto HTTP (`PHP_SAPI === 'cli'`).

## Architettura

Struttura obiettivo (le parti marcate * non esistono ancora):

```
public/index.php        front controller: require bootstrap → ob_start → switch → layout
bootstrap.php *         unico punto con side effect, ordine di caricamento esplicito
lib/ *                  librerie del framework: solo definizioni di funzioni
modules/<nome>/ *       index.php (pagine), functions.php (funzioni, caricate dal bootstrap), views/
views/                  pagine del core; _layout.php è il layout di default
input.css               sorgente Tailwind; public/css/style.css è generato, non modificarlo a mano
Caddyfile.dev           configurazione di sviluppo (D13); Caddyfile * di produzione
docs/ *                 documentazione in Markdown, pubblicata su GitHub Pages (D15)
dev/hot-reload/         client JS dell'hot reload, di terzi, solo sviluppo (D14): non modificarlo
```

### Git

- Tieni `.gitignore` allineato: quando una modifica introduce file generati, di runtime o segreti, escludili nella stessa modifica.
- Non eseguire comandi git o gh che modificano il repository: scrivi in chat i comandi da lanciare.

### Routing

- Lo switch del front controller lavora sul **primo segmento** del path (senza query string).
- Ogni pagina gestisce **tutti i metodi HTTP** che riceve (page controller): form e gestione del form stanno nello stesso file.
- Un modulo riceve tutte le richieste sotto il suo prefisso e fa il proprio switch interno.
- La lista dei moduli è esplicita: mai passare parti dell'URL a `require`.

### Contratto tra front controller e moduli/pagine

I file inclusi via `require` condividono lo scope di `public/index.php`. Le variabili di questo scope
hanno il prefisso `g_`, così si riconoscono come globali ovunque compaiano.
Pagine e moduli possono leggere `$g_viewDir`, `$g_route`, `$g_hxRequest`, e possono riassegnare `$g_layout`.
Il loro output (echo) finisce nel buffer e diventa `$g_content`, che il layout stampa.
Se cambi una di queste variabili, aggiorna questa sezione.

### Librerie

- I file in `lib/` e i `functions.php` dei moduli **definiscono solo funzioni**, nessun codice eseguito all'include.
- Ogni funzione ha il **prefisso** della sua libreria o modulo (`db_`, `auth_`, `csrf_`…).
- Gli errori non si nascondono: niente `catch` che restituisce `null`, le eccezioni arrivano all'handler globale.

### htmx

- Le richieste htmx parziali ricevono solo il frammento, le altre la pagina con layout.
- Con htmx 4 i link boostati mandano `HX-Request-Type: full`: va usato quell'header,
  non solo `HX-Request`, per decidere se renderizzare il layout.

### CSS

- Gli elementi HTML semantici sono già stilati in `input.css` (layer `components`):
  scrivi HTML semantico senza classi e usa le utility Tailwind solo per eccezioni.
- Varianti tramite attributi (`data-variant="secondary outline"`), non classi.
- La pagina `/styleguide` mostra tutti gli elementi: aggiornala quando aggiungi stili.

## Requisiti di qualità (da rispettare in ogni modifica)

- **Sicurezza — OWASP ASVS 5.0 L2**: escaping di ogni output, solo query preparate,
  CSRF su ogni richiesta non GET, password con Argon2id, controlli di autorizzazione lato server
  con default negato, nessun dettaglio di errore all'utente.
- **12-factor**: configurazione da variabili d'ambiente, log su stdout/stderr (mai su file),
  processi senza stato locale (sessioni in SQLite).
- **Documentazione (D15)**: ogni modifica a funzioni pubbliche, struttura o CLI aggiorna `docs/`
  nella stessa modifica (firma, comportamento, esempio).
- **Lighthouse 100/100** (sul progetto generato, misurabile già in sviluppo, vedi D13): niente risorse che bloccano il rendering (`defer` sugli script),
  `<title>` e `meta description` per pagina, HTML accessibile, nessun errore in console.
