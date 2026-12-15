# Modules

A module lives in `modules/<name>/` and can have:

```
modules/<name>/
  functions.php   functions with the module's prefix, loaded by the bootstrap on every request
  index.php       pages: receives every request under /<name> (required)
  module.php      manifest: the modules it requires, the variables of its tests (required, D38)
  views/          the module's views
  migrations/     the module's migrations, NNNN_description.sql (D20)
  seeds/          the module's seeds, NNNN_description.php or .dev.php (D37, see seeds.md)
```

The project's modules are listed in `app.php`, in dependency order (D24, D35):

```php
const PEIRCE_MODULES = ['auth', 'dashboard', 'blog'];
```

This is the only list of modules (D24, D29):

- the bootstrap requires the `functions.php` of each module in this order;
- `peirce migrate` applies the core migrations first, then those of each module in the same order; `peirce seed` too;
- the front controller sends every request whose first segment is a module's name to `modules/<name>/index.php`,
  which does its own internal switch: `/blog` and `/blog/dashboard` both go to the blog module.

Names are lowercase letters, digits and dashes, starting with a letter (`config_modules()` checks them at startup).
The routing is decided per request: only URLs that start with a module's name go to the module, so `/` and the other
core pages are always there. A module named like a core page (`about`) would take its URL: choose names that do not clash.
The URL only selects an entry of the constant: the path that is required is built from the entry, never from the URL.
Adding a module to a project means adding its name here; `peirce new` writes this line for the modules it copies (D38).

### The manifest: `module.php`

```php
<?php

declare(strict_types=1);

return [
    'requires' => ['auth', 'dashboard'],         // modules this one needs: they come before it in PEIRCE_MODULES
    'test_env' => ['BLOG_COMMENTS' => 'everyone'], // environment variables of the test server
];
```

Both keys may be left out. Only the CLI reads it (`config_module()`): `peirce new --with blog` adds the modules blog
requires and orders them (`config_module_order()`), and the test server takes the `test_env` of every module in
`PEIRCE_MODULES`. A module's test fixtures go in `tests/fixtures/<name>/`, its tests in `tests/modules/<name>/`:
`peirce new` copies both with the module.

## auth

Authentication and authorization (D23, D28): pages to register, log in, log out and reset a password, the `users`
table, and functions loaded in every request of a project that has the module, whatever page is running.
The session only remembers the id of the logged-in user: the page reads the user (and their role) from the database
on every request, so a role change or a disabled account takes effect at once.

```
modules/auth/
  functions.php                  auth_* functions
  index.php                      routes /auth/… to the pages
  views/                         the pages, _nav.php (auth_nav()), and the emails in views/emails/
  migrations/0001_users.sql      users and auth_tokens
  migrations/0002_second_factor.sql  second factors and recovery codes (D45)
```

Every request under `/auth` reaches `modules/auth/index.php`, because `auth` is in `PEIRCE_MODULES`.

### Pages

| Path | Methods | What it does |
|------|---------|--------------|
| `/auth/login` | GET, POST | log in with email and password; `?next=/path` (local paths only) says where to go afterwards, default `auth_home()`: `/dashboard` with the dashboard module, `/` without |
| `/auth/logout` | GET, POST | GET shows a button, POST logs out: a link alone cannot log anyone out |
| `/auth/register` | GET, POST | asks for an email and sends it a link to choose the password |
| `/auth/password-reset` | GET, POST | the same, worded for a forgotten password |
| `/auth/password?token=…` | GET, POST | from the email: choose the password, which creates the account or replaces its password, then logs in (after the authenticator code, for a user who has one) |
| `/auth/verify` | GET, POST | the second step of a login: the emailed code, or the authenticator's code or a recovery code (D45) |
| `/auth/confirm?next=…` | GET, POST | a logged-in user logs in again (password, then second factor) before changing their account |

Registration and password reset are one flow (D28): whoever reads the mailbox chooses the password, so an account is
never created with an address its owner does not control. Both pages answer the same way whether or not the address
has an account; the email itself says which case it is ("Finish creating your account" or "Set a new password").
A disabled account gets no email. A link works once and for an hour (`AUTH_TOKEN_LIFETIME`). Saving a password ends
every other session of that user.

Accounts created by the registration are basic users: role `user` (`AUTH_DEFAULT_ROLE`). Administrators and any other
role come from the seeds or from whatever the application decides, never from the registration.

### Second factor

Two-step verification is opt-in twice (D45): the application chooses which methods to offer in `AUTH_SECOND_FACTORS`
(empty by default), and each user turns one on in their profile.

| Factor | At every login | If it is lost |
|--------|----------------|---------------|
| `'totp'` | the 6-digit code of an authenticator app (RFC 6238, 30 seconds, one step of drift allowed, each code once) | one of 10 single-use recovery codes, shown when the app is turned on; if those are lost too, an administrator turns the factor off with `auth_second_factor_set($id, null, time())` after checking who is asking |
| `'email'` | a 6-digit code sent by email, valid 10 minutes | the password reset: the email link counts as the code |

```php
const AUTH_SECOND_FACTORS = ['totp', 'email'];   // in modules/auth/functions.php: both offered, the app first
```

The environment variable `AUTH_SECOND_FACTORS` overrides the constant (comma-separated, or `none`). A user who turned
a factor on is always asked for it, even after the application stops offering it.

After the password, `auth_login_or_challenge()` logs a user without a second factor in at once; the others go to
`/auth/verify`, still logged out, with `AUTH_CHALLENGE_LIFETIME` seconds (10 minutes) and `AUTH_CHALLENGE_ATTEMPTS`
(5) wrong codes before the login starts over. Wrong codes also count per user (`AUTH_CHALLENGE_LIMITS`: 10 in 15
minutes). A password reset never skips an authenticator app (ASVS 6.4.3).

Turning a factor on or off, like changing the password or ending sessions, needs a recent login: within
`AUTH_REAUTH_WINDOW` seconds (15 minutes) of the last one, otherwise `/auth/confirm` asks for the password and the
second factor again (ASVS 7.5.1). Email is not accepted by ASVS as a factor (V6.6): only `'totp'` makes a login
two-factor in its sense; the email code still stops someone who has the password but not the mailbox.

### Account links in the navigation

`auth_nav($g_session)` prints "Register · Log in" for an anonymous visitor and "Hello, <email> · Log out" for a
logged-in user (log out is a POST form with the CSRF field). The core layout does not print it, because it must work
without the module: add it to your layout's `<nav>` if you want it. The dashboard layout always shows it.

Call it at the top of the layout, before `views/_head.php`: for a logged-in user it creates the CSRF token, which
`_head.php` puts on `<html>` for htmx requests.

```php
<?php
$g_accountNav = auth_nav($g_session);
require config_root() . '/views/_head.php';
?>
<body>
    <header>
        <nav>
            <a href="/">Home</a>
            <?= $g_accountNav ?>
        </nav>
    </header>
```

Rate limits (D25), as `[hits, seconds]`:

| Constant | Key | Limit | Counts |
|----------|-----|-------|--------|
| `AUTH_LOGIN_LIMITS` | per IP (`/64` for IPv6) | 50 in 15 minutes | failed logins |
| | per account and IP | 5 in 15 minutes (cleared by a successful login) | failed logins |
| | per account, any IP | 100 in an hour | failed logins |
| `AUTH_LINK_LIMITS` | per IP | 10 in an hour | requests for a link |
| | per email | 3 in an hour | requests for a link |

The tight limit is per account *and* IP, so an attacker cannot lock a victim out with a few requests; the loose one
per account still slows down guessing from many addresses.

### Passwords

Between 8 and 128 characters (`AUTH_PASSWORD_MIN_LENGTH`, `AUTH_PASSWORD_MAX_LENGTH`), no composition rules, not
one of the site's own words, and not in [Pwned Passwords](https://haveibeenpwned.com/Passwords) (ASVS 5.0 L2). The lookup uses
k-anonymity: only the first 5 hexadecimal characters of the password's SHA-1 leave the server, and the answer is
padded. If the lookup fails, the page fails (500): a password is never accepted unchecked.

`AUTH_PWNED_URL` changes where the ranges come from, with a `{prefix}` placeholder: another `https://` mirror, or
`file:///var/lib/pwned/{prefix}.txt` for a local copy of every range (for example made with the official downloader).
Any other scheme is refused, so the prefix never travels in clear text. A redirect is an error, never followed.

The site's own words (ASVS 6.2.11) are the user's email and its local part, the site's name, the project's name
(`PEIRCE_APP`), the domain (`APP_DOMAIN`, with and without its last part) and the words in `AUTH_CONTEXT_WORDS`, a
list in `modules/auth/functions.php` for the project's own: product names, the organization, code names. Case,
spaces, symbols and digits around a word do not make it acceptable (`MyBlog2026!`); words under 4 letters are not
checked.

### Configuration

| Variable | Use |
|----------|-----|
| `APP_URL` | required: the links in the emails are built from it, never from the `Host` header |
| `MAIL_URL`, `MAIL_FROM` | required: registration and password reset send emails (see [mail](libraries.md#mail)) |
| `AUTH_PWNED_URL` | optional, see above |
| `AUTH_SECOND_FACTORS` | optional: overrides the constant, e.g. `totp,email` or `none` (see [Second factor](#second-factor)) |
| `ADMIN_EMAIL` | read only by the seed `auth/0001_admin.php`: the first administrator (see [Seeds](seeds.md)) |

### Database

```sql
users (id, email UNIQUE COLLATE NOCASE, password_hash, role, disabled_at, created_at, updated_at,
       second_factor,                -- NULL, 'totp' or 'email'
       totp_secret, totp_last_step)  -- the authenticator's base32 key, the last 30-second step accepted
auth_tokens (id, email, expires_at)   -- id is the SHA-256 of the token sent by email
auth_recovery_codes (id, user_id)     -- id is the SHA-256 of a recovery code
```

Times are Unix timestamps. To disable an account call `auth_disable()`, which also ends its sessions; to give a role
call `auth_invite()`.
The first administrator comes from the seed `auth/0001_admin.php` (see [Seeds](seeds.md)).

### Policy

The project's authorization policy is `AUTH_POLICY` in `modules/auth/functions.php` (D32): role => list of permissions,
or `true` for every permission. It ships with an administrator who can do everything and a basic user with no
permissions; add your own roles and permissions there:

```php
const AUTH_POLICY = [
    'admin' => true,
    AUTH_DEFAULT_ROLE => [],
    'editor' => ['blog.dashboard'],   // an example: only the blog section of the dashboard
];
```

### Using it in a page

```php
$user = auth_user($g_session) ?? http_redirect('/auth/login');   // read from the database on every request
auth_can(AUTH_POLICY, $user['role'], 'blog.publish') || auth_deny(); // otherwise 403
```

In the reserved area, `dashboard_require()` does both (see [dashboard](#dashboard)).

To come back to the page after logging in, pass the login path with `next`:
`auth_require($g_session, '/auth/login?next=' . rawurlencode($g_route))`.

### `auth_password_hash(string $password): string`

Argon2id hash with explicit parameters (`AUTH_ARGON2_OPTIONS`: 64 MiB, 4 passes, 1 thread), to store in the database.

### `auth_password_verify(string $password, ?string $hash): bool`

`true` if the password matches. Pass `null` when the user does not exist: a dummy hash with the same parameters
is verified anyway, so the response time does not reveal which accounts exist, and the result is `false`.

### `auth_password_needs_rehash(string $hash): bool`

`true` if the hash was made with other parameters or another algorithm: after a successful login, store a new hash.

### `auth_login(array &$session, int $userId, int $now, array $server): void`

Calls `sess_regenerate()` (new token, against session fixation; the CSRF token is dropped too) and stores in the
session the user id, the time of the login (`_auth_at`, see `auth_reauthenticated()`), and the device and IP address
taken from `$server` (`$_SERVER`), which the profile lists. Call it only after verifying every factor: pages call
`auth_login_or_challenge()`.

### `auth_login_or_challenge(array &$session, int $userId, string $next, int $now, array $server, bool $emailProven = false, ?PDO $pdo = null): string`

For a user whose password has just been verified: logs them in and returns `$next`, or, if they have a second factor,
starts the challenge (`auth_challenge_start()`) and returns `/auth/verify`. Redirect to what it returns.
`$emailProven`: the user just opened an email link, which counts as the email code (not as the authenticator's).

```php
http_redirect(auth_login_or_challenge($g_session, $userId, $next, time(), $_SERVER));
```

### `auth_reauthenticated(array $session, int $now): bool`

`true` if the session logged in less than `AUTH_REAUTH_WINDOW` seconds ago. Check it before sensitive changes, and
otherwise send the user to `/auth/confirm?next=…`.

### `auth_device(string $userAgent): string`

"Firefox on Linux", "Safari on iOS"…: a User-Agent in words, for the list of sessions. "A browser" when unknown.

### `auth_sessions(int $userId, int $now, ?PDO $pdo = null): array`

The user's live sessions, newest first: `id` (the session's key, the SHA-256 of its token: it cannot be turned back
into the token), `created_at`, `expires_at`, `device`, `ip`.

### `auth_end_user_sessions(int $userId, array $ids, ?PDO $pdo = null): int`

Ends the sessions `$ids` of the user (keys from `auth_sessions()`); keys of other users are ignored. Returns how many
ended, logs `auth.sessions.ended`.

### `auth_second_factors(): array`

The factors offered: `AUTH_SECOND_FACTORS`, or the environment variable of the same name. Throws for an unknown one.

### `auth_second_factor_set(int $userId, ?string $factor, int $now, ?PDO $pdo = null): void`

Turns the code by email on (`'email'`) or the second factor off (`null`, which also forgets the authenticator and
its recovery codes). An authenticator is turned on with `auth_totp_enable()`.

### `auth_totp_secret(): string`, `auth_totp_uri(string $secret, string $email): string`

A new authenticator key (160 random bits, base32), and the `otpauth://` URI apps read from a QR code (`qr_svg()`),
with the site's name as issuer.

### `auth_totp_code(string $secret, int $step): string`, `auth_totp_match(string $secret, string $code, int $now, ?int $usedStep = null): ?int`

The 6-digit code of a 30-second step (RFC 6238, HMAC-SHA1), and the step whose code `$code` is, within one step of
`$now`, never one up to `$usedStep`.

### `auth_totp_enable(int $userId, string $secret, string $code, int $now, ?PDO $pdo = null): ?array`

Turns the authenticator on if `$code` is its current code, and returns the new recovery codes, to show once; `null`
if the code is wrong.

### `auth_totp_use(int $userId, string $secret, ?int $usedStep, string $code, int $now, ?PDO $pdo = null): bool`

`true` if `$code` is the user's current code and unused; marks its step as used, atomically.

### `auth_recovery_codes_create(int $userId, ?PDO $pdo = null): array`, `auth_recovery_code_use(int $userId, string $code, ?PDO $pdo = null): bool`, `auth_recovery_codes_left(int $userId, ?PDO $pdo = null): int`

New recovery codes (`AUTH_RECOVERY_CODES`, 120 random bits each, written `abcd-efgh-…`; only their SHA-256 is
stored), replacing the old ones; using one up (case, spaces and dashes ignored); how many are left.

### `auth_challenge_start(array &$session, array $user, string $next, int $now, ?PDO $pdo = null): void`

The session remembers that `$user` (`id`, `email`, `second_factor`) passed the password and where to go next; for
`'email'` a code is sent now (`auth_challenge_send()`, which also sends a new one). The session stays logged out.

### `auth_challenge(array $session, int $now): ?array`, `auth_challenge_verify(array &$session, string $code, int $now, ?PDO $pdo = null): ?int`

The pending challenge, if its time is not over; checking a code against it, which returns the user id when right
(then call `auth_login()`), counts a wrong one, and ends the challenge after `AUTH_CHALLENGE_ATTEMPTS`.

### `auth_base32_encode(string $bytes): string`, `auth_base32_decode(string $text): string`

RFC 4648 base32 without padding, as authenticator keys are written.

### `auth_logout(array &$session): void`

Deletes the session and clears its cookie (`sess_destroy()`). The logout page also sends
`Clear-Site-Data: "cache", "storage"`, so the browser drops what it kept of the logged-in pages.

### `auth_home(): string`

Where a login, a password set from an email link and `/auth/confirm` land when nothing else was asked (`?next=`):
`/dashboard` in a project with the dashboard module, otherwise `/`. Logging out always goes to `/`.

### `auth_user_id(array $session): ?int`

Id of the logged-in user, or `null` for an anonymous visitor.

### `auth_require(array $session, string $loginPath = '/auth/login'): int`

Id of the logged-in user. An anonymous visitor is redirected to `$loginPath` (`http_redirect()`, so `HX-Location` for htmx)
and the page stops. Put it at the top of every page that needs a login.

### `auth_can(array $policy, ?string $role, string $permission): bool`

`true` only if `$policy` gives `$role` the permission: the role's list contains it, or the role's value is `true`
(every permission). Usually `$policy` is `AUTH_POLICY`; the parameter keeps the function pure and testable.
Deny by default: no role, an unknown role or a permission not listed is `false`.
Checks that depend on the data, such as ownership, are plain conditions in the page:
`$post['author_id'] === $userId || auth_deny();`.

### `auth_deny(?int $userId = null): never`

Stops the page with `403 Forbidden`: the output printed so far is discarded and `views/403.php` is sent
inside the default layout (only the fragment for a partial htmx request). Use it for every failed authorization check.
It logs the security event `authz.denied` with `$userId`: pass the logged-in user's id when there is one.

### `auth_user(array $session, ?PDO $pdo = null): ?array`

The logged-in user as `id`, `email`, `role`, read from the database on every call; `null` for an anonymous visitor and
for an account deleted or disabled since the login, so a disabled account is out at its next request.

### `auth_user_email(array $session, ?PDO $pdo = null): ?string`

Email of the logged-in user; `null` for an anonymous visitor or an account deleted or disabled since the login.

### `auth_nav(array &$session, ?PDO $pdo = null): string`

HTML of the account links for a `<nav>` (`views/_nav.php`), see above. Only the logged-in version creates a CSRF
token, so anonymous pages still create no session.

### `auth_user_by_email(string $email, ?PDO $pdo = null): ?array`

The user with this email (case-insensitive) as `id`, `email`, `password_hash`, `role`, `disabled_at`; `null` if there is none.

### `auth_attempt(string $email, string $password, int $now, ?PDO $pdo = null): ?int`

The user id if the password is right and the account is not disabled, otherwise `null`. The password is verified
even for an unknown email (same duration), and a hash made with old parameters is replaced. It neither logs in nor
counts failures: the login page does both.

```php
$userId = auth_attempt($email, $password, time());
if ($userId !== null) {
    auth_login($g_session, $userId);
}
```

### `auth_password_errors(string $password, string $confirm, string $email, ?string $pwnedUrl = null): array`

Errors of a new password as `validate_input()` gives them (`password` or `password_confirm` => message), empty if it
can be used. Length first, then confirmation, then the email address, and only then the Pwned Passwords lookup,
so a typo never costs a request.

### `auth_password_pwned(string $password, ?string $url = null): bool`

`true` if the password appears in Pwned Passwords. `$url` defaults to `AUTH_PWNED_URL` (environment, then constant).
Throws if the lookup fails or the URL is neither `https://` nor `file://`.

### `auth_token_create(string $email, int $now, ?PDO $pdo = null): string`

A new single-use token for `$email` (which may have no account yet), valid for `AUTH_TOKEN_LIFETIME` seconds.
Only its SHA-256 is stored; expired tokens are deleted here.

### `auth_token_email(string $token, int $now, ?PDO $pdo = null): ?string`

The email of a token that exists, has not expired and does not belong to a disabled account; otherwise `null`.
It does not use the token up.

### `auth_set_password(string $email, string $password, int $now, ?PDO $pdo = null): int`

Sets the password of `$email`, creating the account (role `user`) if it does not exist, and returns the user id.
In the same transaction every token of the address is used up and, for an existing account, every session of the
user is deleted. Call it only with an email from `auth_token_email()` and a password without `auth_password_errors()`.

### `auth_send_link(string $email, int $now, ?PDO $pdo = null): void`

Emails a link to choose a password: "Set a new password" if the account exists, "Finish creating your account"
otherwise; nothing to a disabled account.

### `auth_mail_link(string $email, string $kind, int $now, ?PDO $pdo = null): void`

Emails `$email` a new link to choose a password. `$kind` is a key of `AUTH_LINK_SUBJECTS` (`reset`, `create`,
`invite`) and picks the subject and the text of `views/emails/set-password.txt.php` and `.html.php`.

### `auth_invite(string $email, string $role, int $now, ?PDO $pdo = null): void`

Gives `$email` the role `$role`. A new account gets an unusable password and an email "Choose your password" with a
link; an existing account only changes role. Throws for an invalid email, a role that is not a key of `AUTH_POLICY`
or a disabled account. The seed of the first administrator uses it, and so can an application that creates users:

```php
auth_invite('editor@example.com', 'editor', time());   // 'editor' must be in AUTH_POLICY
```

### `auth_disable(int $userId, int $now, ?PDO $pdo = null): void`

Disables the account: sets `disabled_at` (the first time only) and ends its sessions, in one transaction (ASVS 7.4.2),
and logs `auth.account.disabled`. A disabled account can neither log in nor get links by email.

### `auth_end_sessions(?int $userId, ?PDO $pdo = null): int`

Ends every session of the user `$userId`, or of every logged-in user when `null` (ASVS 7.4.5): after an incident, or
when an application changes what a user may do. Anonymous sessions stay. Returns how many ended and logs
`auth.sessions.ended`.

```php
auth_end_sessions(null);   // everybody logs in again
```

### `auth_link_url(string $token): string`

`APP_URL` + `/auth/password?token=…`. Throws if `APP_URL` is missing.

### `auth_login_limits(string $email, string $ip): array` and `auth_link_limits(string $email, string $ip): array`

The rate limits of a login attempt or of a request for a link, as `name => ['key' => …, 'limit' => …, 'window' => …]`
(see the table above). The email is lowercased in the keys, the IP goes through `ratelimit_ip()`.

### `auth_limits_retry_after(array $limits, int $now, ?PDO $pdo = null): int`

Seconds to wait: the longest among the exhausted limits, `0` if none is.

### `auth_limits_hit(array $limits, int $now, ?PDO $pdo = null): void`

Records a hit on every key.

```php
$limits = auth_login_limits($email, http_client_ip($_SERVER));
$retryAfter = auth_limits_retry_after($limits, $now);
if ($retryAfter > 0) {
    ratelimit_deny($retryAfter);  // 429 with Retry-After
}
// … on failure:
auth_limits_hit($limits, $now);
```

## dashboard

The reserved area (D30, D32): a layout with the account links and a sidebar, its home page at `/dashboard` and the
profile at `/dashboard/profile`. It depends on auth. Every page of the area requires a login; the sections of other
modules also require a permission.

```
modules/dashboard/
  functions.php       dashboard_* functions
  index.php           /dashboard, /dashboard/profile
  views/_layout.php   the layout of the reserved area (DASHBOARD_LAYOUT)
  views/home.php      the profile and the sections the user may open
  views/profile.php   email, role, password, second factor, sessions
```

### Profile

Every logged-in user, whatever the role, sees `/dashboard/profile`: their email, role and second factor, and their
sessions (device, IP address, when they logged in). Within `AUTH_REAUTH_WINDOW` of a login it also lets them:

- change the password: the current password is required, and a wrong one counts as a failed login
  (`AUTH_LOGIN_LIMITS`); the new one passes `auth_password_errors()`. After the change every other session of the user
  ends and this one gets a new token;
- turn on a second factor among the offered ones (an authenticator app through a QR code and a first code, which then
  shows the recovery codes once; or the code by email), make new recovery codes, turn it off;
- log out any of their other sessions (ASVS 7.5.2).

Past that time the page links to `/auth/confirm` instead, and its forms send there.

### Sections

The dashboard finds its sections in `PEIRCE_MODULES`, the same list that gives the routes (D29): every module except
auth and the dashboard itself (`DASHBOARD_EXCLUDED_MODULES`), in the same order. A module's section is its page
`/<module>/dashboard`, which lives in the module and goes through the module's own switch, like the rest of its
pages: the blog has `/blog` (public) and `/blog/dashboard` (its management), both in `modules/blog/index.php`.
So adding a module to `PEIRCE_MODULES` adds its section, and every module after the dashboard must have that page.

A section needs the permission `<module>.dashboard` (`dashboard_permission()`, D32): the sidebar shows it only to the
roles that have it in `AUTH_POLICY`, and its pages check it with `dashboard_require()`, so hiding the link is never
the only protection. With the default policy only the administrator sees the sections.

A page of a section:

```php
$user = dashboard_require($g_session, $g_route, dashboard_permission('blog'));   // anonymous → login; no permission → 403
$g_layout = DASHBOARD_LAYOUT;
$g_title = 'Posts';
$g_description = 'Manage the posts of the blog.';
```

The layout uses `views/_head.php` like the core layout, prints `auth_nav()` in the header and the sections in an
`<aside><nav>`, with `aria-current="page"` on the current one. A `<body>` with an `<aside>` is a two-column layout
in the framework styles (one column on narrow screens).

### `dashboard_permission(string $module): string`

The permission of a module's section: `"<module>.dashboard"`.

### `dashboard_links(array $modules, string $route, array $policy, ?string $role): array`

The sections `$role` may open: for every module of `$modules` except those in `DASHBOARD_EXCLUDED_MODULES` whose
permission `$policy` grants to `$role`, `label` (the name with the first letter uppercase, dashes as spaces),
`url` (`/<module>/dashboard`) and `current` (`$route` is that page or below it).

```php
dashboard_links(['auth', 'dashboard', 'blog'], '/blog/dashboard/posts', AUTH_POLICY, 'admin');
// [['label' => 'Blog', 'url' => '/blog/dashboard', 'current' => true]]
dashboard_links(['auth', 'dashboard', 'blog'], '/dashboard', AUTH_POLICY, 'user');
// []
```

### `dashboard_require(array $session, string $route, ?string $permission = null, ?PDO $pdo = null): array`

The logged-in user (`id`, `email`, `role`, from `auth_user()`). An anonymous visitor, or an account disabled or deleted
since the login, is redirected to `/auth/login?next=<route>`, so the login brings them back. With `$permission`, a role
that `AUTH_POLICY` does not give it gets 403 (`auth_deny()`). Put it at the top of every page of the reserved area.

## blog

Posts written in the dashboard and read in public, with optional comments (D33). It depends on auth and dashboard.
Posts have no author: they are written by whoever has the permission `blog.dashboard` (with the default policy, the
administrator), never by basic users.

```
modules/blog/
  functions.php                       blog_* functions
  index.php                           routes /blog/…
  views/list.php, post.php            public pages; _comments.php is the comments section of a post
  views/dashboard-*.php               the blog's section of the dashboard
  migrations/0001_posts_comments.sql  posts and comments
  seeds/0001_demo.dev.php             demo content, development only
```

### Pages

| Path | Who | What it does |
|------|-----|--------------|
| `/blog` | everyone | published posts, newest first, `BLOG_PER_PAGE` (10) per page: `?page=2`; past the last page, 404 |
| `/blog/feed.xml` | everyone | Atom feed of the latest `BLOG_FEED_SIZE` (20) published posts, with their full text; announced in the `<head>` of the blog's pages |
| `/blog/<slug>` | everyone | a published post (drafts are 404) and its comments; POST sends a comment or deletes one |
| `/blog/dashboard` | `blog.dashboard` | every post, drafts included, with its comments |
| `/blog/dashboard/new`, `/blog/dashboard/posts/<id>` | `blog.dashboard` | write a post: save, preview (renders the Markdown, saves nothing), delete |
| `/blog/dashboard/comments` | `blog.dashboard` | moderation: pending comments first, then the latest published ones; approve, delete |

A post has a title, an address (`slug`: lowercase letters, digits and single dashes, made from the title when left
empty, `dashboard` reserved), a summary (shown in the list and used as the page's meta description), the text and a
status, `draft` or `published`. `published_at` is set the first time the post is published and then kept.

### Comments

`BLOG_COMMENTS` decides who may comment: `off` (the default: no comments section), `users` (registered users; anonymous
readers get a link to log in) or `everyone`. Any other value throws.

- A registered user's comment is published at once; an anonymous one waits for moderation; so does any comment with
  more than `BLOG_COMMENT_MAX_LINKS` (2) links.
- Comments are plain text (at most 2000 characters): escaped, paragraphs and line breaks kept, links not clickable.
- Everyone gives a name with the comment. No email and no IP address is stored with it. A registered user may delete
  their own comments; whoever has `blog.dashboard` may delete any. A deleted account's comments stay, signed "Deleted user".
- Without JavaScript the form posts and redirects back (Post/Redirect/Get). With htmx it posts in the background and swaps
  only the comments section (`hx-select="#comments"`), validation errors included (htmx 4 swaps 4xx responses too).

Anti-spam, all on the server, no CAPTCHA:

- a honeypot field (`website`), hidden from people and screen readers, that bots fill in;
- a minimum time: the session remembers when the form was shown; a comment sent within `BLOG_COMMENT_MIN_SECONDS` (3)
  is a bot's;
- rate limits (`BLOG_COMMENT_LIMITS`): 5 comments in 10 minutes per IP and per account.

A bot's comment is discarded, but the answer is the same as for a comment waiting for moderation: it learns nothing.

### Markdown

The text of a post is a reduced Markdown, converted by `blog_markdown()`. Everything is escaped first: raw HTML is never
passed through.

| Write | Get |
|-------|-----|
| `# Heading` … `###### Heading` | `<h2>` … `<h6>`, relative: the highest heading used becomes `<h2>` (the post title is the `<h1>`) and the others follow it, so `## A` / `### B` give `<h2>` / `<h3>` |
| a blank line | a new paragraph |
| `- item` or `* item` | a bulleted list |
| `1. item` or `1) item` | a numbered list |
| `> text` | a quote |
| ```` ``` ```` on a line, code, ```` ``` ```` | a code block, shown as is |
| `**bold**`, `*italic*`, `` `code` `` | `<strong>`, `<em>`, `<code>` |
| `[text](url)` | a link, only to `http://`, `https://`, `mailto:`, a local path (`/…`) or an anchor (`#…`); anything else stays text |

### Functions

| Function | |
|----------|---|
| `blog_comments_mode(): string` | `BLOG_COMMENTS`, checked |
| `blog_can_comment(string $mode, ?array $user): bool` | whether the user (null: anonymous) may comment |
| `blog_slugify(string $title): string` | the address from a title: `Caffè già pronto` → `caffe-gia-pronto` |
| `blog_post_errors(array $input, ?int $id, ?PDO $pdo = null): array` | errors of a post's fields; `$id` is the post being edited |
| `blog_post_save(array $fields, ?int $id, int $now, ?PDO $pdo = null): int` | creates or updates a post |
| `blog_post(int $id, …): ?array`, `blog_published_post(string $slug, …): ?array` | a post by id (any status), a published post by slug |
| `blog_published_posts(int $page, …): array` | `['posts' => …, 'pages' => …]` for the public list |
| `blog_all_posts(…): array` | every post, with its published and pending comment counts |
| `blog_post_delete(int $id, …): void` | deletes a post and its comments |
| `blog_markdown(string $text): string` | HTML of a post body (see above) |
| `blog_feed_posts(…): array` | the latest `BLOG_FEED_SIZE` published posts, with their body |
| `blog_feed_xml(array $posts, string $baseUrl, string $siteName, int $now): string` | the Atom feed; entry ids are tag URIs (host, creation day, post id), stable when the slug changes |
| `blog_sitemap(…): array` | `/blog` and the published posts, for `/sitemap.xml` (see [sitemap](libraries.md#sitemap)) |
| `blog_comment_html(string $text): string` | HTML of a comment: plain text |
| `blog_comment_link_count(string $text): int` | links in a comment |
| `blog_comment_is_spam(array $input, ?int $formAt, int $now): bool` | honeypot filled in, form never shown or sent too fast |
| `blog_comment_status(?array $user, string $body): string` | `published` or `pending` |
| `blog_comment_errors(array $input): array` | errors of a comment's fields |
| `blog_comment_add(int $postId, ?int $userId, string $name, string $body, string $status, int $now, …): int` | stores a comment |
| `blog_comment(int $id, …)`, `blog_comments(int $postId, …)` | a comment; the published comments of a post |
| `blog_comments_for_moderation(int $recent = 50, …): array` | pending comments, then the latest published ones |
| `blog_comment_approve(int $id, …)`, `blog_comment_delete(int $id, …)` | moderation |
| `blog_comment_limits(string $ip, ?int $userId): array` | the rate limits of a comment, for `auth_limits_retry_after()` and `auth_limits_hit()` |

Every function that touches the database takes an optional `?PDO $pdo` last, like the `db_*` functions.

```php
$post = blog_published_post('caffe-gia-pronto');
echo '<h1>' . e($post['title']) . '</h1>' . blog_markdown($post['body']);
```

