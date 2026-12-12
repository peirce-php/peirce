# Decisioni architetturali

Registro delle scelte e del loro perché. Una voce per decisione; se una decisione cambia,
si aggiunge una nuova voce invece di cancellare la vecchia.

## D1 — Niente Composer, niente OOP

Il framework deve essere leggibile e controllabile per intero, senza codice di terze parti
e senza gerarchie di classi. Le funzioni globali con prefisso per modulo sostituiscono namespace e classi.
Le classi built-in di PHP si usano solo dove non c'è alternativa procedurale (es. `PDO`).
La regola riguarda il codice PHP: htmx e Tailwind sono scelte di stack, non dipendenze del framework,
e si includono senza package manager.

## D2 — SQLite come unico database

Zero servizi da gestire, backup copiando un file, prestazioni ottime per la stragrande
maggioranza delle applicazioni. **Conseguenza accettata:** l'applicazione gira su un solo nodo;
la scalabilità orizzontale prevista dal fattore VIII di 12-factor non è un obiettivo.

## D3 — FrankenPHP in sviluppo e produzione

Un solo runtime (Caddy + PHP) elimina le differenze tra ambienti (fattore X, dev/prod parity)
e fornisce HTTPS automatico e HTTP/2-3. La compressione (zstd, Brotli, gzip) è attiva di default
solo con `frankenphp php-server`: con un Caddyfile va dichiarata con `encode` (vedi D11).

## D4 — Page controller, tutti i metodi alla stessa pagina

Ogni pagina riceve GET, POST, ecc. e decide cosa fare. Form e gestione del form stanno
nello stesso file: meno indirezione, flusso leggibile dall'alto in basso.

## D5 — Moduli tramite `require` nello switch del front controller

Lo switch in `public/index.php` lavora sul primo segmento del path e delega al modulo
(`modules/<nome>/index.php`), che gestisce il resto del path. La lista dei moduli è esplicita:
nessun auto-discovery, perché vorrebbe dire passare input dell'URL a `require`.

## D6 — Librerie senza side effect, un solo bootstrap

I file in `lib/` e i `functions.php` dei moduli definiscono solo funzioni. Tutto ciò che ha
effetti (handler, sessione, header) avviene in `bootstrap.php` in ordine esplicito.
Così lo stesso bootstrap serve per HTTP, script CLI (fattore XII) e un futuro worker mode.

## D7 — Log come da 12-factor

I log sono un flusso di eventi su stdout/stderr (via `frankenphp_log` / `error_log`),
in ogni ambiente. Nessun file di log gestito dall'applicazione.

## D8 — Obiettivi di qualità

OWASP ASVS 5.0 livello 2, 12-factor, Lighthouse 100/100. Sono requisiti dei default
del framework, non responsabilità lasciate all'applicazione.

## D9 — Niente JavaScript custom (eccezione solo in sviluppo: D14)

L'unico JavaScript è htmx. Niente file JS propri e niente handler inline (`onclick`…), styleguide compresa:
le interazioni si risolvono con HTML/CSS o lato server.
In più htmx 4 usa i costruttori `Function`/`AsyncFunction` per `hx-on` e le espressioni `js:`,
che una CSP rigida (senza `'unsafe-eval'`) blocca: anche questi sono vietati.

## D10 — CLI di progetto per creazione, database, hardening e deploy

Una CLI unica (sullo stile di Kamal, ma senza Docker) che funziona sia da terminale
sulla macchina di sviluppo sia da CI/CD. Gestisce: creazione di un nuovo progetto,
migration e seed, hardening della VPS, deploy.
Corrisponde ai fattori V (build, release, run) e XII (processi di amministrazione) di 12-factor.
È scritta in PHP, gira con `frankenphp php-cli` e usa il framework stesso: lo stesso `bootstrap.php`
e le stesse librerie (es. `lib/db.php` per migration e seed), con le stesse regole (niente OOP, niente Composer).

## D11 — Caddyfile distinti per sviluppo e produzione (superata in parte da D13)

Lo stesso runtime (D3) ma due configurazioni: quella di produzione aggiunge
compressione, cache lunga degli asset, header di sicurezza e HTTPS sul dominio reale.

## D12 — Il database prende il nome dal progetto

Il database lo crea il modulo auth, che è il primo ad averne bisogno (utenti e sessioni).
Il nome del file deriva dal nome del progetto scelto alla creazione: `peirce new myblog` → `myblog.sqlite`.
SQLite si tratta come un database a tutti gli effetti (un backing service, fattore IV), non come un file
qualunque: il fatto che stia su un file è un dettaglio di implementazione.

## D13 — Sviluppo allineato alla produzione, Lighthouse misurabile in locale

Lighthouse 100/100 è un obiettivo del progetto generato, e si misura già in sviluppo (Chrome DevTools su localhost).
Per questo il Caddyfile di sviluppo applica le stesse regole di quello di produzione: compressione (`encode`),
cache degli asset, header di sicurezza. Restano solo le differenze inevitabili:

- indirizzo: `https://localhost:8443` invece del dominio reale (certificato locale di Caddy, non Let's Encrypt;
  la porta alta evita i privilegi di root);
- niente HSTS: su `localhost` resterebbe nel browser e varrebbe per ogni progetto locale;
- hot reload di FrankenPHP, solo in sviluppo (in produzione non è sicuro e rallenta), vedi D14.

Nota tecnica: FrankenPHP invia gli header prima del corpo, quindi `encode` va configurato con
`minimum_length 1`, altrimenti le pagine PHP non vengono mai compresse (verificato con FrankenPHP 1.14.1).

La cache lunga degli asset non intralcia lo sviluppo perché gli URL sono versionati (`style.css?v=<filemtime>`).
`peirce dev` avvia FrankenPHP con questo Caddyfile e Tailwind in watch.
Modifica D11, che limitava compressione e header alla produzione.

## D14 — Hot reload di FrankenPHP: unica eccezione a D9, solo in sviluppo

L'hot reload di FrankenPHP (`php_server { hot_reload }` + hub Mercure) richiede un client JavaScript nel browser.
È ammesso come **unica eccezione a D9**, con questi vincoli:

- il client è `frankenphp-hot-reload` 1.0.2 (MIT), copiato in `dev/hot-reload/` senza npm né CDN
  (integrità del pacchetto npm verificata: `sha512-S8JHW6qclbm4JkbehqktcqQayT3LQvQg0gb54Vy2+LrqdSE84EVVjt2JLbbi9QeSc/Zomh9HMq/OA3ygT9qdGg==`);
- `dev/` sta fuori da `public/` ed è servita solo dal Caddyfile di sviluppo su `/_dev/hot-reload/`:
  in produzione quei file non sono raggiungibili;
- il layout include lo script solo se esiste `$_SERVER['FRANKENPHP_HOT_RELOAD']`, che FrankenPHP imposta
  solo con l'hot reload attivo;
- niente Idiomorph: a ogni modifica la pagina si ricarica per intero (o si ricarica solo il CSS).

Lo script è un modulo ES caricato da `'self'` e non usa `eval`: la CSP di sviluppo resta uguale a quella di produzione.
Senza worker mode PHP rilegge i file a ogni richiesta: l'hot reload aggiunge solo l'aggiornamento automatico del browser.

## D15 — Documentazione in `docs/`, pubblicata su GitHub Pages

La documentazione del framework sta in `docs/`, in Markdown, ed è pubblicata su GitHub Pages
con il Jekyll integrato di GitHub (sorgente: branch `main`, cartella `/docs`).
Niente generatori da installare, niente npm: GitHub compila il Markdown, in locale basta un editor.

Copre:

- filosofia e principi (sintesi di PRD e decisioni, scritta per chi usa il framework);
- struttura del progetto e contratto tra front controller, moduli e pagine;
- ogni funzione pubblica delle librerie in `lib/` e dei `functions.php` dei moduli: firma, comportamento, esempio;
- la CLI di progetto: ogni comando con opzioni ed esempi.

La documentazione si aggiorna nella stessa modifica del codice che descrive, come la styleguide per gli stili.
Se in futuro Jekyll non bastasse, l'alternativa è generare l'HTML con un comando della CLI di progetto in PHP,
non introdurre strumenti di build esterni.
