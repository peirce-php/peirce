# Security

Peirce aims at [OWASP ASVS 5.0](https://github.com/OWASP/ASVS/tree/v5.0.0/5.0/en) level 2. This page is the checklist:
every level 1 and level 2 requirement, what the framework does about it, and what is left to the application.
It also holds the inventories ASVS asks a project to document. Requirements are referred to by number; their text
is in the ASVS itself.

A generated project starts from this state. It keeps it as long as it follows the rules in
[Structure](structure.md) and [Modules](modules.md): `e()` for every output, `db_*` for every query, `validate_*` for
every input, `csrf_field()` in every form, permissions in `AUTH_POLICY`. The rows marked **App** are the project's to
meet; this page cannot know its data and its rules.

| Status | Meaning |
|---|---|
| Met | The framework meets it, for every project made with it. |
| Partial | Met in part; the note says what is missing. |
| Gap | Not met yet: see [Open gaps](#open-gaps). |
| App | Depends on the application's own data and rules; the note says what the framework gives. |
| N/A | The framework does not use the technology (OAuth, WebRTC, GraphQL, uploads…). A project that adds it takes on its requirements. |

## Summary

253 requirements at levels 1 and 2.

| Chapter | Met | Partial | Gap | App | N/A |
|---|---|---|---|---|---|
| [V1 Encoding and sanitization](#v1-encoding-and-sanitization) | 20 |  |  |  | 7 |
| [V2 Validation and business logic](#v2-validation-and-business-logic) | 6 | 1 |  | 4 |  |
| [V3 Web frontend security](#v3-web-frontend-security) | 17 |  |  |  | 2 |
| [V4 API and web service](#v4-api-and-web-service) | 4 |  |  |  | 6 |
| [V5 File handling](#v5-file-handling) | 1 |  |  |  | 8 |
| [V6 Authentication](#v6-authentication) | 28 | 1 |  | 1 | 5 |
| [V7 Session management](#v7-session-management) | 14 | 2 |  |  | 2 |
| [V8 Authorization](#v8-authorization) | 3 |  |  | 3 | 1 |
| [V9 Self-contained tokens](#v9-self-contained-tokens) |  |  |  |  | 7 |
| [V10 OAuth and OIDC](#v10-oauth-and-oidc) |  |  |  |  | 29 |
| [V11 Cryptography](#v11-cryptography) | 9 |  |  |  | 5 |
| [V12 Secure communication](#v12-secure-communication) | 6 |  |  |  | 3 |
| [V13 Configuration](#v13-configuration) | 10 | 3 |  |  |  |
| [V14 Data protection](#v14-data-protection) | 7 | 1 |  | 1 |  |
| [V15 Secure coding and architecture](#v15-secure-coding-and-architecture) | 11 |  |  | 1 | 1 |
| [V16 Security logging and error handling](#v16-security-logging-and-error-handling) | 15 |  | 1 |  |  |
| [V17 WebRTC](#v17-webrtc) |  |  |  |  | 7 |
| **Total** | **151** | **8** | **1** | **10** | **83** |

## Open gaps

- **A mandatory second factor (6.3.3).** Users can turn on an authenticator app (TOTP) when the application offers it
  (D45), but nothing can require it yet: level 2 wants every login to be multi-factor. WebAuthn is not an option,
  it needs JavaScript in the page (D9). The email code does not count: ASVS does not accept email as a factor.
- **Logs on a separate system (16.4.3).** Logs stay in the server's journal; the framework does not ship them yet.
  The candidate is journald's own `systemd-journal-upload` to a `systemd-journal-remote` on another machine: it
  authenticates with client certificates (mutual TLS), so it needs a small certificate authority that `peirce harden`
  would have to manage. Until then a project can set it up by hand.
- **Partial:** no firewall allowlist for outbound connections (13.2.4, 13.2.5); secrets without a vault (13.3.1);
  email-link tokens in the query string (14.2.1); no page for administrators to end sessions (7.4.5).

## Authentication

How users authenticate (6.1.3, 6.3.4). There are two ways in, and no other:

1. **Email and password** on `/auth/login`, then, for a user who turned one on, **the second factor** on
   `/auth/verify`: the code of an authenticator app (TOTP, RFC 6238) or one of its single-use recovery codes, or a
   6-digit code sent by email. The application chooses which of the two it offers (`AUTH_SECOND_FACTORS`, none by
   default); the user chooses in their profile. Until the code is right the session is not logged in.
2. **An email link** (`/auth/password?token=…`): registration, password reset and invitations. The link sets a
   password and logs in, after the authenticator's code for a user who has one; for a user with the email code the
   link already proves the mailbox. Tokens are 256 bits from `random_bytes()`, stored as SHA-256, single use, valid
   one hour (`AUTH_TOKEN_LIFETIME`).

Changing the password, the second factor or the sessions needs a login of the last 15 minutes
(`AUTH_REAUTH_WINDOW`); otherwise `/auth/confirm` asks for the password and the second factor again.

Defences against credential attacks (6.1.1, 6.3.1):

| Control | Setting |
|---|---|
| Login attempts per IP (IPv6: per /64) | 50 in 15 minutes (`AUTH_LOGIN_LIMITS['ip']`) |
| Login attempts per account and IP | 5 in 15 minutes (`account_ip`) |
| Login attempts per account, from anywhere | 100 in an hour (`account`): high, so that nobody can lock an account out |
| Links by email, per IP | 10 in an hour (`AUTH_LINK_LIMITS['ip']`) |
| Links by email, per address | 3 in an hour (`email`) |
| Unknown accounts | The same answer and the same duration (a dummy Argon2id check) as a wrong password |
| Registration and reset for existing or unknown emails | The same answer; the address gets a "set a new password" or a "finish creating your account" link, a disabled account nothing |
| Second-factor codes | 5 wrong ones end the attempt (`AUTH_CHALLENGE_ATTEMPTS`); 10 per user in 15 minutes (`AUTH_CHALLENGE_LIMITS`) |
| New email codes | Counted with the links by email |
| Blog comments | 5 in 10 minutes per IP and per user (`BLOG_COMMENT_LIMITS`) |

A rate-limited request gets a 429 with `Retry-After` and a `ratelimit.denied` event in the log.

Passwords (6.2): 8 to 128 characters, any characters, no rotation, pasted or filled in by a password manager.
A new password is refused when it appears in [Pwned Passwords](https://haveibeenpwned.com/Passwords) (which includes
the common ones; only 5 characters of its SHA-1 leave the server) or when it is one of the site's own words (6.1.2,
6.2.11): the user's email or its local part, the site's name (`view_site_name()`), the project's name
(`PEIRCE_APP`), the domain (`APP_DOMAIN`, with and without its last part) and the words of `AUTH_CONTEXT_WORDS` in
`modules/auth/functions.php`, where a project adds its product names, its organization, its code names. Case,
spaces, symbols and digits around the word do not help: `MyBlog2026!` is refused on `myblog.example`.

Passwords are hashed with Argon2id, 64 MiB of memory and 4 iterations (`AUTH_ARGON2_OPTIONS`); a hash made with
older settings is replaced at the next login.

## Sessions

Sessions are the framework's own (D21): a 256-bit token in the `__Host-sid` cookie (`Secure`, `HttpOnly`,
`SameSite=Lax`), its SHA-256 in the `sessions` table.

- **Timeouts (7.1.1, 7.3).** A session ends after 2 hours without requests (`SESSION_IDLE_TIMEOUT`) and 12 hours
  after login however active (`SESSION_LIFETIME`). The values fit the sites Peirce is for (publications with a
  dashboard, no money moved): a working day is one login, an unattended computer is logged out within two hours.
  A project with more sensitive data shortens them through the environment.
- **Concurrent sessions (7.1.2).** A user can be logged in on any number of devices at once. A password change or
  reset ends all of them but the current one; disabling the account (`auth_disable()`) ends all of them;
  `auth_end_sessions()` ends those of one user, or of every user.
- **The user's own sessions** are listed in the profile, with device, IP address and time of login, and any of them
  can be logged out there (7.5.2).
- **New token** at login, at password set and at password change; logout deletes the session and sends
  `Clear-Site-Data: "cache", "storage"`.
- **No caching**: every response with a session sends `Cache-Control: no-store`.

## Communications

What the application talks to (13.1.1):

| Direction | Peer | Protocol | When | Configured by |
|---|---|---|---|---|
| In | Browsers | HTTPS (HTTP only redirects) | Always | `APP_DOMAIN` |
| In | Developer, CI | SSH, keys only | Deploys, administration | `peirce harden` |
| Out | Let's Encrypt | HTTPS (ACME) | Certificates, every few weeks | Caddy |
| Out | Mail server | SMTP, STARTTLS required | Links and login codes by email | `MAIL_URL` |
| Out | Pwned Passwords | HTTPS, no redirects, 5 s timeout | A password is set | `AUTH_PWNED_URL` |
| Out | Debian mirrors | HTTPS/HTTP (signed packages) | Security updates | `unattended-upgrades` |
| Out | Time servers | NTP | Always | `systemd-timesyncd` |

Nothing else listens: the firewall lets in only SSH, HTTP and HTTPS (TCP 22, 80, 443 and UDP 443 for HTTP/3), Caddy's admin API is off in production.

## Components

Third-party components (15.1.2). There are no PHP dependencies (D1).

| Component | Version | Where | Verified by |
|---|---|---|---|
| FrankenPHP (PHP, Caddy) | 1.14.1 (PHP 8.6.0, Caddy 2.11.9) | Server, development, CI | GitHub build attestation (`SERVER_FRANKENPHP_VERSION`) |
| SQLite | the one built into FrankenPHP | Server | With FrankenPHP |
| OpenSSL | the one built into FrankenPHP | Server | With FrankenPHP |
| htmx | 4.0.2 | Browser (`public/js/htmx.min.js`) | Committed in the repository |
| Tailwind CSS (CLI) | 4.3.5 | Build only, never on the server | SHA-256 pinned in CI |
| Debian | 13 | Server | Debian's signed packages |
| Mailpit | any | Development only | — |
| FrankenPHP hot reload client | in `dev/hot-reload/` | Development only, not in releases | — |

Remediation time frames (15.1.1, 15.2.1):

- **Debian**: security updates install themselves every day (`unattended-upgrades`).
- **FrankenPHP**: not a file of the framework, but the server's runtime, installed by `peirce harden` at the version
  in `SERVER_FRANKENPHP_VERSION`. Its rebuilds (same version, updated libraries) reach the server when `peirce harden`
  runs again; a new version that fixes a vulnerability rated critical or high is pinned within 3 days of its
  publication.
- **htmx**: the only third-party code the framework ships to browsers (`public/js/htmx.min.js`). A release that fixes a
  vulnerability rated critical or high goes into the framework within 3 days of its publication, other updates within
  15 days; projects get it with the framework.
- **Tailwind CSS**: runs only on the developer's machine and in CI, to build the CSS; neither the server nor the
  browser runs it, only its output. The developer keeps their own install up to date; the version pinned in CI
  follows the framework's ordinary updates.
- **The framework itself**: a vulnerability rated critical or high is fixed within 3 days of being reported.

## Cryptographic inventory

Keys, algorithms and certificates (11.1.1, 11.1.2):

| What | Algorithm | Where it lives | Lifecycle |
|---|---|---|---|
| TLS certificate and key | Caddy's defaults (ECDSA P-256) | Server, Caddy's data directory | Obtained and renewed by Caddy |
| Password hashes | Argon2id | `users.password_hash` | Rehashed at login when the settings change |
| Session tokens | 256 random bits, SHA-256 at rest | Cookie; `sessions.id` | Idle and absolute expiry, deleted at logout |
| CSRF tokens | 256 random bits | Inside the session | Lives with the session |
| Email-link tokens | 256 random bits, SHA-256 at rest | Email; `auth_tokens` | One hour, single use |
| Authenticator keys (TOTP) | 160 random bits, HMAC-SHA1 (RFC 6238, what every app supports) | `users.totp_secret`, the user's app | Until the user turns the app off or sets it up again |
| Recovery codes | 120 random bits, SHA-256 at rest | Shown once to the user; `auth_recovery_codes` | Single use; replaced when new ones are made |
| Email login codes | 6 random digits, SHA-256 at rest | Email; inside the pending session | 10 minutes, single use |
| Rate-limit keys | SHA-256 | `rate_limits` | Deleted when expired |
| SSH keys (developer, CI) | The developer's choice (Ed25519 suggested) | The developer's machine, GitHub secrets, `authorized_keys` | Replaced by running `peirce harden` again |
| Release and secrets fingerprints | SHA-256 | GitHub variables, the server | With every deploy |

The application encrypts and signs nothing by itself.

## Sensitive data

What the framework stores and how it is protected (14.1.1, 14.1.2). A project adds its own data to this list.

| Data | Level | Protection |
|---|---|---|
| Passwords | Secret | Never stored or logged; Argon2id hash only |
| Session, CSRF and link tokens | Secret | Stored as SHA-256 (CSRF: inside the session); never logged; links valid one hour |
| Authenticator keys | Secret | In the database as they are (the server must compute the codes), never logged, shown only while being set up |
| Recovery codes, email codes | Secret | Stored as SHA-256; never logged; the email code is not in the subject |
| `.env.production` (`MAIL_URL` credentials…) | Secret | Not in git; GitHub secret; on the server `/etc/<app>/env`, readable by root and the application only |
| Email addresses | Personal | Not in the logs (failed logins log a 16-character hash); shown only to their owner and to administrators |
| IP addresses | Personal | In the request log; rate-limit keys are hashed and expire |
| Posts and comments | Public | Escaped on output |
| Backups | Like the database | `/srv/<app>/backups`, readable by the application user only, kept 14 days |

## Logging

What is logged, where and how (16.1.1). Every process writes JSON lines to stdout/stderr (`frankenphp_log()`); systemd
puts them in the journal, which `peirce logs` reads. There are no log files.

| Layer | What | Fields |
|---|---|---|
| Caddy | TLS and server errors | Caddy's |
| Front controller | Every request: `Request completed` or `Request failed` | status, method, path (never the query string) |
| Error handler | Every exception and fatal error | message, class, file, line, cause |
| Security events | See below | event, ip, method, path, and the event's own |
| CLI (`migrate`, `seed`, `backup`…) | What each command did | per command |

Security events (16.3), written with `log_security()` at `info` level, `warn` for failures and denials:

| Event | When | Extra fields |
|---|---|---|
| `auth.login.succeeded` | Logged in: password, and second factor if any | user, factor |
| `auth.login.failed` | Wrong password, unknown or disabled account | account (`log_account()`: a hash, not the email) |
| `auth.logout` | Logout | user |
| `auth.link.requested` | Registration or reset link asked for | account |
| `auth.password.set` | A password set from an email link | user |
| `auth.password.changed` | A password changed from the profile | user |
| `auth.reauthentication.failed` | Wrong password on the profile or on `/auth/confirm` | user |
| `auth.challenge.started` | The password was right, the second factor is asked | user, factor |
| `auth.challenge.failed` | A wrong second-factor code | user, factor, attempts |
| `auth.second_factor.enabled`, `auth.second_factor.disabled` | A second factor turned on or off | user, factor |
| `auth.recovery_codes.created`, `auth.recovery_code.used` | New recovery codes, one used | user, left |
| `auth.invited` | An invitation to a new account | account, role |
| `auth.role.changed` | A role given to an existing account | user, role |
| `auth.account.disabled` | `auth_disable()` | user |
| `auth.sessions.ended` | Sessions ended by a password change, `auth_disable()`, `auth_end_sessions()` or the user in the profile | user, sessions, by |
| `authz.denied` | A permission refused (403) | user |
| `csrf.denied` | A non-GET request without a valid token, or cross-site | sec_fetch_site |
| `ratelimit.denied` | A request over a rate limit (429) | retry_after |

Never logged: passwords, tokens, session ids, query strings, email addresses of failed logins, the text of emails
(outside development, where `MAIL_URL=log://` writes it so the links can be followed).

## Resource-heavy functions

What costs time or memory, and how it is kept in check (15.1.3, 15.2.2):

| Function | Cost | Defence |
|---|---|---|
| Password hashing and checking | 64 MiB and tens of milliseconds | Rate limits before the check |
| QR code of an authenticator key | Some milliseconds | Only while the user sets the app up |
| Pwned Passwords lookup | An outbound request | Only after the cheap checks, 5 s timeout, only when a password is set |
| Sending an email | An SMTP conversation | Rate limits per IP and per address |
| Backups (`VACUUM INTO`) | A copy of the database | Nightly, from the timer, outside requests |

## Requirements

### V1 Encoding and sanitization

| # | Level | Status | How |
|---|---|---|---|
| 1.1.1 | 2 | Met | Decoding once: PHP decodes the request once, before the page sees it; nothing decodes again after validation. |
| 1.1.2 | 2 | Met | Escaping at the end: `e()` in the view, prepared statements in the driver, argument arrays for processes. |
| 1.2.1 | 1 | Met | Context-aware output: `e()` escapes HTML text and attributes (both quotes); the sitemap is written with XMLWriter; headers are checked for CR/LF. |
| 1.2.2 | 1 | Met | URLs from data: tokens are base64url, query strings come from `http_build_query()`/`rawurlencode()`; links from Markdown pass an allowlist of schemes. |
| 1.2.3 | 1 | Met | JavaScript/JSON: no custom JavaScript; the only JSON in a page (`hx-headers`) is `json_encode()` then `e()`. |
| 1.2.4 | 1 | Met | SQL: prepared statements only, through `db_*`. |
| 1.2.5 | 1 | Met | OS commands: the application runs none; the CLI uses `proc_open()` with argument arrays, never a shell string. |
| 1.2.6 | 2 | N/A | LDAP: not used. |
| 1.2.7 | 2 | N/A | XPath: not used. |
| 1.2.8 | 2 | N/A | LaTeX: not used. |
| 1.2.9 | 2 | Met | Regular expressions: no pattern is built from input. |
| 1.3.1 | 1 | Met | Rich text: no HTML input is accepted; the blog's Markdown renderer (`blog_markdown()`) escapes everything first, raw HTML included. |
| 1.3.2 | 1 | Met | Dynamic code: no `eval()`, `create_function()` or `unserialize()`; `require` only from the explicit lists in `app.php`. |
| 1.3.3 | 2 | Met | Dangerous contexts: mail headers refuse CR/LF; file paths never come from input. |
| 1.3.4 | 2 | N/A | SVG from users: no uploads. |
| 1.3.5 | 2 | Met | Markdown from users: raw HTML escaped, link and image URLs limited to safe schemes. |
| 1.3.6 | 2 | Met | SSRF: the server fetches only fixed URLs (Pwned Passwords) and connects only to `MAIL_URL`, both from configuration. |
| 1.3.7 | 2 | Met | Template injection: views are PHP files of the project, never built from input. |
| 1.3.8 | 2 | N/A | JNDI: not PHP. |
| 1.3.9 | 2 | N/A | Memcache: not used. |
| 1.3.10 | 2 | Met | Format strings: no format string comes from input. |
| 1.3.11 | 2 | Met | SMTP injection: `mail_send()` refuses CR/LF in addresses and subject, and dot-stuffs the body. |
| 1.4.1 | 2 | Met | Memory safety: PHP manages memory; no native extension of our own. |
| 1.4.2 | 2 | Met | Integer overflow: inputs are validated to ranges (`validate_*`), `strict_types` everywhere. |
| 1.4.3 | 2 | Met | Freed resources: PHP manages memory; each request starts clean (no worker mode). |
| 1.5.1 | 1 | N/A | XML parsing: no XML is parsed (the sitemap only writes XML). |
| 1.5.2 | 2 | Met | Deserialization: only `json_decode()` into arrays; never `unserialize()`. |

### V2 Validation and business logic

| # | Level | Status | How |
|---|---|---|---|
| 2.1.1 | 1 | App | Validation rules: each application documents its own; the framework gives `validate_*`. |
| 2.1.2 | 2 | App | Rules on combined items: the application documents them. |
| 2.1.3 | 2 | *Partial* | Business limits: the limits of the framework are documented ([rate limits](#authentication)); the application documents its own. |
| 2.2.1 | 1 | Met | Positive validation: `validate_*` checks type, length, format; the auth and blog forms use them. Applications do the same. |
| 2.2.2 | 1 | Met | Server-side validation: every check runs on the server; HTML attributes are only a convenience. |
| 2.2.3 | 2 | App | Consistency of related items: the application checks it. |
| 2.3.1 | 1 | Met | Steps in order: the email link before the password; the second factor only after the password, in the same session, within 10 minutes. |
| 2.3.2 | 2 | Met | Business limits enforced: the documented rate limits are applied with `ratelimit_*`. |
| 2.3.3 | 2 | Met | Transactions: `db_transaction()` for operations that change more than one row (password set, account disabled, seeds, migrations). |
| 2.3.4 | 2 | App | Locking of limited resources: none in the framework; SQLite transactions are serializable. |
| 2.4.1 | 2 | Met | Anti-automation: rate limits on login, links by email and comments (`ratelimit_*`); applications add their own. |

### V3 Web frontend security

| # | Level | Status | How |
|---|---|---|---|
| 3.2.1 | 1 | Met | Wrong context: `Content-Type` with charset on every response, `X-Content-Type-Options: nosniff`, CSP. |
| 3.2.2 | 1 | Met | Text as text: there is no client-side rendering; the server escapes with `e()`. |
| 3.3.1 | 1 | Met | Secure cookies: the session cookie is `__Host-sid`, `Secure`. |
| 3.3.2 | 2 | Met | `SameSite`: `Lax` on the session cookie, with CSRF tokens on every non-GET request. |
| 3.3.3 | 2 | Met | `__Host-` prefix on the only cookie. |
| 3.3.4 | 2 | Met | `HttpOnly` on the session cookie. |
| 3.4.1 | 1 | Met | HSTS: one year with `includeSubDomains` on every production response, the www redirect included. Not in development, on purpose. |
| 3.4.2 | 1 | Met | CORS: no `Access-Control-Allow-Origin` is ever sent. |
| 3.4.3 | 2 | Met | CSP: `default-src 'self'`, no `unsafe-inline` or `unsafe-eval`, `object-src 'none'`, `base-uri 'none'`, `form-action 'self'`. |
| 3.4.4 | 2 | Met | `nosniff` on every response (`Caddyfile.common`). |
| 3.4.5 | 2 | Met | Referrer policy: `strict-origin-when-cross-origin`. |
| 3.4.6 | 2 | Met | `frame-ancestors 'none'` on every response. |
| 3.5.1 | 1 | Met | CSRF: a token on every non-GET request, checked by the front controller, plus `Sec-Fetch-Site`. |
| 3.5.2 | 1 | N/A | CORS preflight: not relied upon. |
| 3.5.3 | 1 | Met | Methods: changes need POST (logout too); GET pages change nothing. |
| 3.5.4 | 2 | Met | One application per host name (`APP_DOMAIN`). |
| 3.5.5 | 2 | N/A | `postMessage`: no custom JavaScript. |
| 3.7.1 | 2 | Met | Client technologies: HTML, CSS and htmx 4 only. |
| 3.7.2 | 2 | Met | Redirects: `http_redirect()` and `?next=` accept local paths only. |

### V4 API and web service

| # | Level | Status | How |
|---|---|---|---|
| 4.1.1 | 1 | Met | `Content-Type` matches the content (HTML with UTF-8, XML for the sitemap). |
| 4.1.2 | 2 | Met | HTTP to HTTPS: Caddy redirects; there is no API that would need refusing instead. |
| 4.1.3 | 2 | Met | Headers from intermediaries: there is none; the client IP is `REMOTE_ADDR`, forwarding headers are ignored. |
| 4.2.1 | 2 | Met | Message boundaries: Caddy (Go `net/http`) parses HTTP/1.1, 2 and 3; nothing sits in front of it. |
| 4.3.1 | 2 | N/A | GraphQL: not used. |
| 4.3.2 | 2 | N/A | GraphQL: not used. |
| 4.4.1 | 1 | N/A | WebSocket: not used in production. |
| 4.4.2 | 2 | N/A | WebSocket: not used in production. |
| 4.4.3 | 2 | N/A | WebSocket: not used in production. |
| 4.4.4 | 2 | N/A | WebSocket: not used in production. |

### V5 File handling

| # | Level | Status | How |
|---|---|---|---|
| 5.1.1 | 2 | N/A | Uploads: none yet. An application that adds them documents types and sizes. |
| 5.2.1 | 1 | N/A | Uploads: none yet. |
| 5.2.2 | 1 | N/A | Uploads: none yet. |
| 5.2.3 | 2 | N/A | Uploads: none yet. |
| 5.3.1 | 1 | N/A | Uploads: none yet. Note that `php_server` runs any `.php` file in `public/`: uploads must never go there. |
| 5.3.2 | 1 | Met | File paths: never from input; modules and pages come from the lists in `app.php`. |
| 5.4.1 | 2 | N/A | Uploads: none yet. |
| 5.4.2 | 2 | N/A | Downloads with a file name: none. |
| 5.4.3 | 2 | N/A | Uploads: none yet. |

### V6 Authentication

| # | Level | Status | How |
|---|---|---|---|
| 6.1.1 | 1 | Met | Documented defences against credential attacks: [Authentication](#authentication). |
| 6.1.2 | 2 | Met | Context-specific words: documented in [Authentication](#authentication), extended per project with `AUTH_CONTEXT_WORDS`. |
| 6.1.3 | 2 | Met | Authentication pathways: documented in [Authentication](#authentication). |
| 6.2.1 | 1 | Met | Minimum length: 8 characters (the form suggests a sentence). |
| 6.2.2 | 1 | Met | Password change: the profile page (dashboard module). |
| 6.2.3 | 1 | Met | Change needs the current password. |
| 6.2.4 | 1 | Met | Common passwords: checked against Pwned Passwords, which contains them. |
| 6.2.5 | 1 | Met | Composition: no rules on character types. |
| 6.2.6 | 1 | Met | `type=password` on every password field. |
| 6.2.7 | 1 | Met | Paste and password managers: allowed, with `autocomplete` attributes (`current-password`, `new-password`, `username`). |
| 6.2.8 | 1 | Met | No truncation or case change: the password is hashed as received. |
| 6.2.9 | 2 | Met | Long passwords: up to 128 characters. |
| 6.2.10 | 2 | Met | No periodic rotation. |
| 6.2.11 | 2 | Met | Context-specific words refused: `auth_password_errors()`. |
| 6.2.12 | 2 | Met | Breached passwords: Pwned Passwords range API (k-anonymity: 5 characters of the SHA-1 leave the server). |
| 6.3.1 | 1 | Met | Credential stuffing and brute force: limits per IP, per account and IP, per account; the same answer and duration for unknown accounts. |
| 6.3.2 | 1 | Met | Default accounts: none; the first administrator is invited by a seed with an email link. |
| 6.3.3 | 2 | *Partial* | Multi-factor authentication: an authenticator app (TOTP) for every user who turns it on, when the application offers it (`AUTH_SECOND_FACTORS`). It cannot be made mandatory yet. The email code does not count as a factor for ASVS (V6.6). |
| 6.3.4 | 2 | Met | No undocumented pathways: login (with its second step when turned on), the email link, and nothing else. |
| 6.4.1 | 1 | Met | Initial credentials: no initial password; invite and registration links are 256-bit random tokens, single use, valid one hour. |
| 6.4.2 | 1 | Met | No password hints or secret questions. |
| 6.4.3 | 2 | Met | Password reset: email link, single use, one hour, ends the other sessions; an authenticator app is still asked for after it. |
| 6.4.4 | 2 | App | Lost second factor: recovery codes first; beyond them an administrator checks who is asking, then turns the factor off (`auth_second_factor_set()`). |
| 6.5.1 | 2 | Met | Single use: an authenticator step is accepted once, a recovery code is deleted when used, an email code ends with its challenge. |
| 6.5.2 | 2 | Met | Recovery codes have 120 random bits and are stored as SHA-256. |
| 6.5.3 | 2 | Met | Recovery codes, email codes and authenticator keys come from `random_bytes()` and `random_int()`. |
| 6.5.4 | 2 | Met | At least 20 bits: email codes are 6 random digits, recovery codes 120 bits. |
| 6.5.5 | 2 | Met | Lifetimes: an email code 10 minutes, an authenticator code 30 seconds with one step of drift either way. |
| 6.6.1 | 2 | N/A | SMS or phone codes: not used. |
| 6.6.2 | 2 | Met | The email code is bound to the pending login: it is kept, hashed, in that session only. |
| 6.6.3 | 2 | Met | Brute force on codes: 5 wrong codes end the attempt, and 10 per user in 15 minutes (`AUTH_CHALLENGE_LIMITS`). |
| 6.8.1 | 2 | N/A | Identity providers: none. |
| 6.8.2 | 2 | N/A | Identity providers: none. |
| 6.8.3 | 2 | N/A | SAML: not used. |
| 6.8.4 | 2 | N/A | Identity providers: none. |

### V7 Session management

| # | Level | Status | How |
|---|---|---|---|
| 7.1.1 | 2 | Met | Timeouts documented and justified: [Sessions](#sessions). |
| 7.1.2 | 2 | Met | Concurrent sessions: documented in [Sessions](#sessions). |
| 7.1.3 | 2 | N/A | Federated identity: not used. |
| 7.2.1 | 1 | Met | Tokens are checked on the server, against the database. |
| 7.2.2 | 1 | Met | Dynamic reference tokens, never static keys. |
| 7.2.3 | 1 | Met | Tokens: 256 bits from `random_bytes()`, stored as SHA-256. |
| 7.2.4 | 1 | Met | New token at every login, also after the second factor and at `/auth/confirm`, at password set and change (`auth_login()` regenerates); the old one is deleted. |
| 7.3.1 | 2 | Met | Idle timeout: 2 hours (`SESSION_IDLE_TIMEOUT`). |
| 7.3.2 | 2 | Met | Absolute lifetime: 12 hours (`SESSION_LIFETIME`). |
| 7.4.1 | 1 | Met | Logout and expiry delete the session row; the token cannot be used again. |
| 7.4.2 | 1 | Met | `auth_disable()` disables the account and ends its sessions in one transaction. |
| 7.4.3 | 2 | Met | After a password change or reset the other sessions end, without asking; any other session can be ended from the profile. |
| 7.4.4 | 2 | *Partial* | Logout link: the dashboard layout always shows it (`auth_nav()`); an application layout with logged-in pages must print `auth_nav()` too. |
| 7.4.5 | 2 | *Partial* | Administrators ending sessions: `auth_end_sessions()` for one user or all; no page for it yet. |
| 7.5.1 | 2 | Met | Reauthentication: changes to the password, second factor and sessions need a login of the last 15 minutes, otherwise `/auth/confirm` (password and second factor); the password change also asks for the current password. |
| 7.5.2 | 2 | Met | The profile lists the user's sessions (device, IP, time) and logs out the chosen ones, after a recent login. |
| 7.6.1 | 2 | N/A | Identity providers: none. |
| 7.6.2 | 2 | Met | Sessions of a logged-in user start only from an explicit login or an email link the user opened. |

### V8 Authorization

| # | Level | Status | How |
|---|---|---|---|
| 8.1.1 | 1 | Met | Function-level rules: `AUTH_POLICY` (roles to permissions) in `app.php`, documented in [modules](modules.md). Data-level rules are the application's. |
| 8.1.2 | 2 | App | Field-level rules: the application documents them. |
| 8.2.1 | 1 | Met | Function level: deny by default; `dashboard_require()` and `auth_can()` check the permission on the server. |
| 8.2.2 | 1 | App | Data level (IDOR): the application checks ownership in its queries. |
| 8.2.3 | 2 | App | Field level: the application. |
| 8.3.1 | 1 | Met | Authorization runs on the server only. |
| 8.4.1 | 2 | N/A | Multi-tenancy: not supported. |

### V9 Self-contained tokens

Self-contained tokens (JWT): not used, sessions are reference tokens. Requirements: 9.1.1, 9.1.2, 9.1.3, 9.2.1, 9.2.2, 9.2.3, 9.2.4.

### V10 OAuth and OIDC

OAuth and OpenID Connect: not used. Requirements: 10.1.1, 10.1.2, 10.2.1, 10.2.2, 10.3.1, 10.3.2, 10.3.3, 10.3.4, 10.4.1, 10.4.2, 10.4.3, 10.4.4, 10.4.5, 10.4.6, 10.4.7, 10.4.8, 10.4.9, 10.4.10, 10.4.11, 10.5.1, 10.5.2, 10.5.3, 10.5.4, 10.5.5, 10.6.1, 10.6.2, 10.7.1, 10.7.2, 10.7.3.

### V11 Cryptography

| # | Level | Status | How |
|---|---|---|---|
| 11.1.1 | 2 | Met | Key management: [Cryptographic inventory](#cryptographic-inventory). |
| 11.1.2 | 2 | Met | Cryptographic inventory: [Cryptographic inventory](#cryptographic-inventory). |
| 11.2.1 | 2 | Met | Validated implementations: PHP's `password_hash()` (libargon2), `hash()`, `random_bytes()`, OpenSSL for TLS. |
| 11.2.2 | 2 | Met | Crypto agility: password hashes carry their parameters and are rehashed at login when they change (`password_needs_rehash()`). |
| 11.2.3 | 2 | Met | At least 128 bits: 256-bit tokens, SHA-256, TLS by Caddy. |
| 11.3.1 | 1 | N/A | Block modes: the application encrypts nothing itself. |
| 11.3.2 | 1 | N/A | Ciphers: the application encrypts nothing itself (TLS: see V12). |
| 11.3.3 | 2 | N/A | Authenticated encryption: the application encrypts nothing itself. |
| 11.4.1 | 1 | Met | Hash functions: SHA-256. SHA-1 only for the Pwned Passwords range, which is not a security use. |
| 11.4.2 | 2 | Met | Passwords: Argon2id, 64 MiB, 4 iterations. |
| 11.4.3 | 2 | Met | Integrity hashes: SHA-256 (release fingerprints, FrankenPHP digest, secrets fingerprint). |
| 11.4.4 | 2 | N/A | Keys derived from passwords: none. |
| 11.5.1 | 2 | Met | Random values: `random_bytes()` and `random_int()` only. |
| 11.6.1 | 2 | N/A | Key generation and signatures: none in the application (SSH keys are the developer's, see [Production](production.md)). |

### V12 Secure communication

| # | Level | Status | How |
|---|---|---|---|
| 12.1.1 | 1 | Met | TLS versions: Caddy's defaults, TLS 1.2 and 1.3. |
| 12.1.2 | 2 | Met | Cipher suites: Caddy's defaults (AEAD suites, forward secrecy). |
| 12.1.3 | 2 | N/A | mTLS: not used. |
| 12.2.1 | 1 | Met | TLS for every client connection; HTTP only redirects. |
| 12.2.2 | 1 | Met | Publicly trusted certificates: Let's Encrypt through Caddy. |
| 12.3.1 | 2 | Met | Encrypted connections: HTTPS in, SMTP with STARTTLS required (except to the loopback), HTTPS to Pwned Passwords, SSH for deploys. SQLite is a local file. |
| 12.3.2 | 2 | Met | Certificates are verified: SMTP and HTTPS clients verify peer and name. |
| 12.3.3 | 2 | N/A | Internal HTTP services: none, one process. |
| 12.3.4 | 2 | N/A | Internal services: none. |

### V13 Configuration

| # | Level | Status | How |
|---|---|---|---|
| 13.1.1 | 2 | Met | Communications: [Communications](#communications). |
| 13.2.1 | 2 | Met | Backend authentication: SMTP with the credentials in `MAIL_URL`; SSH keys for deploys. |
| 13.2.2 | 2 | Met | Least privilege: the application runs as its own system user, with systemd sandboxing and only `shared/` writable; deploys use an account limited by sudoers. |
| 13.2.3 | 2 | Met | No default credentials anywhere. |
| 13.2.4 | 2 | *Partial* | Allowlist of outbound connections: the code connects only to configured hosts, but the firewall does not limit outbound traffic. |
| 13.2.5 | 2 | *Partial* | Same as 13.2.4. |
| 13.3.1 | 2 | *Partial* | Secrets: `.env.production` stays on the developer's machine and in GitHub secrets, on the server in `/etc/<app>/env` (root, readable by the application only). No vault. |
| 13.3.2 | 2 | Met | Least privilege on secrets: only root and the application user read `/etc/<app>/env`; the deploy account can only replace it. |
| 13.4.1 | 1 | Met | No `.git` on the server: releases come from `git archive`; tests, docs and development tools are left out. |
| 13.4.2 | 2 | Met | Debug off: development pages only with `APP_ENV=development`; production PHP never displays errors. |
| 13.4.3 | 2 | Met | No directory listings: `php_server` serves files and `index.php` only. |
| 13.4.4 | 2 | Met | TRACE: Caddy does not echo requests; any method reaches the application, which answers without reflecting it. |
| 13.4.5 | 2 | Met | No documentation or monitoring endpoints; Caddy's admin API is off in production. |

### V14 Data protection

| # | Level | Status | How |
|---|---|---|---|
| 14.1.1 | 2 | Met | Sensitive data identified: [Sensitive data](#sensitive-data). The application adds its own. |
| 14.1.2 | 2 | Met | Protection per level: [Sensitive data](#sensitive-data). |
| 14.2.1 | 1 | *Partial* | Sensitive data in URLs: the email-link tokens are in the query string, like every email link. Mitigated: single use, one hour, `Referrer-Policy`, the log has the path without query string. |
| 14.2.2 | 2 | Met | Server caches: responses with a session send `Cache-Control: no-store`; there is no shared cache in front. |
| 14.2.3 | 2 | Met | No third parties: no trackers, the CSP allows only the site itself. |
| 14.2.4 | 2 | App | Retention and the rest of the controls: the application decides for its own data. Backups are kept 14 days. |
| 14.3.1 | 1 | Met | Logout sends `Clear-Site-Data: "cache", "storage"`; the cookie is cleared. |
| 14.3.2 | 2 | Met | `Cache-Control: no-store` on every response with a session. |
| 14.3.3 | 2 | Met | Browser storage: only the session cookie, nothing in `localStorage` or the like. |

### V15 Secure coding and architecture

| # | Level | Status | How |
|---|---|---|---|
| 15.1.1 | 1 | Met | Remediation time frames: [Components](#components). |
| 15.1.2 | 2 | Met | Inventory of components: [Components](#components). |
| 15.1.3 | 2 | Met | Resource-heavy functions: [Resource-heavy functions](#resource-heavy-functions). |
| 15.2.1 | 1 | Met | Components within the time frames: the versions pinned in the framework (see [Components](#components)). |
| 15.2.2 | 2 | Met | Defences for heavy functions: rate limits before password hashing, timeouts on outbound requests. |
| 15.2.3 | 2 | Met | Only needed functionality in production: no development pages, no tests, docs or development tools in the release. |
| 15.3.1 | 1 | App | Returning only needed fields: views print what they need; the application must not dump whole rows. |
| 15.3.2 | 2 | Met | Redirects of outbound requests: not followed (Pwned Passwords). |
| 15.3.3 | 2 | Met | Mass assignment: no ORM; every query names its fields. |
| 15.3.4 | 2 | Met | Client IP: `REMOTE_ADDR`, nothing in front of Caddy, forwarding headers ignored. |
| 15.3.5 | 2 | Met | Types: `declare(strict_types=1)` everywhere, strict comparisons, `validate_*` returns typed values. |
| 15.3.6 | 2 | N/A | Prototype pollution: no custom JavaScript. |
| 15.3.7 | 2 | Met | Parameter pollution: `validate_*` reads one value of the expected type; arrays where a string is expected are refused. |

### V16 Security logging and error handling

| # | Level | Status | How |
|---|---|---|---|
| 16.1.1 | 2 | Met | Log inventory: [Logging](#logging). |
| 16.2.1 | 2 | Met | Metadata: time, level, event, IP, method, path, user id or account hash. |
| 16.2.2 | 2 | Met | Time: Unix timestamps (UTC); `harden` sets UTC and a synchronized clock. |
| 16.2.3 | 2 | Met | Logs go only to stdout/stderr, then the journal. |
| 16.2.4 | 2 | Met | Common format: one JSON object per line. |
| 16.2.5 | 2 | Met | Sensitive data in logs: no passwords, tokens or session ids; failed logins log a hash of the account, never the email; email text is logged only in development. |
| 16.3.1 | 2 | Met | Authentication events: login success and failure, logout, password set and changed, reauthentication failure, link requested. |
| 16.3.2 | 2 | Met | Failed authorization: `authz.denied`. |
| 16.3.3 | 2 | Met | Security events and bypass attempts: CSRF rejections, rate limits, role changes, disabled accounts, ended sessions. |
| 16.3.4 | 2 | Met | Unexpected errors: every exception and fatal error reaches the log, SMTP and TLS failures included. |
| 16.4.1 | 2 | Met | Log injection: JSON encoding escapes control characters. |
| 16.4.2 | 2 | Met | Log protection: the journal is read by the administrator and the deploy account (`peirce logs`); the application can write to it, never change it. |
| 16.4.3 | 2 | **Gap** | Logs to a separate system: not configured. See [Open gaps](#open-gaps). |
| 16.5.1 | 2 | Met | Generic error pages, details only in the log. |
| 16.5.2 | 2 | Met | External failures: an unreachable Pwned Passwords or mail server is an error page, not a silent pass; outbound requests have timeouts. |
| 16.5.3 | 2 | Met | Fail closed: every exception ends the request with a 500, the output buffer discarded. |

### V17 WebRTC

WebRTC: not used. Requirements: 17.1.1, 17.2.1, 17.2.2, 17.2.3, 17.2.4, 17.3.1, 17.3.2.
