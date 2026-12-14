<?php

declare(strict_types=1);

/*
 * Auth module: authentication and authorization functions (D23, D24), loaded by the bootstrap in every request
 * of a project that has the module. The session only remembers who is logged in (the user id);
 * roles are read from the database by the page on every request, so a revoked permission takes effect at once.
 */

/** Argon2id parameters (ASVS 5.0 / OWASP): 64 MiB of memory, 4 passes, 1 thread. */
const AUTH_ARGON2_OPTIONS = ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1];

/**
 * Hash of a random password with the same parameters: verified when the user does not exist,
 * so a login takes the same time either way and does not reveal which accounts exist.
 */
const AUTH_DUMMY_HASH = '$argon2id$v=19$m=65536,t=4,p=1$jSOMWNeXk0VsTCzdBXfhtQ$MCJgkVv5vwekOmjF0iIUWJK7iFuafBvcPH+XI/ZwqR0';

/** Session key of the logged-in user's id. The leading underscore marks keys owned by the framework. */
const AUTH_SESSION_KEY = '_user_id';

/** Password length in characters (ASVS 5.0: at least 8, and at least 64 must be allowed). No composition rules. */
const AUTH_PASSWORD_MIN_LENGTH = 8;
const AUTH_PASSWORD_MAX_LENGTH = 128;

/**
 * Role of the accounts created by the registration: a basic user. Administrators and other roles are given by the
 * seeds or by the application, never by the registration (D28).
 */
const AUTH_DEFAULT_ROLE = 'user';

/**
 * The project's authorization policy (D32): role => list of permissions, or true for every permission.
 * The administrator can do everything; a basic user only what needs no permission (e.g. their profile).
 * Add roles and permissions here, e.g. 'editor' => ['blog.dashboard'].
 * A module's dashboard section needs the permission '<module>.dashboard' (dashboard_permission()).
 *
 * @var array<string, true|list<string>>
 */
const AUTH_POLICY = [
    'admin' => true,
    AUTH_DEFAULT_ROLE => [],
];

/**
 * Words of this site that nobody should use as a password (ASVS 6.1.2, 6.2.11), besides the ones auth_password_errors()
 * adds by itself: the site's name, the project's name, the domain and the user's email. Add the project's own:
 * product names, the organization, internal code names.
 *
 * @var list<string>
 */
const AUTH_CONTEXT_WORDS = [];

/** Seconds a link to set a password stays valid (registration and password reset, D28). */
const AUTH_TOKEN_LIFETIME = 3600;

/** Subjects of the emails with a link to choose a password, by kind: reset, create (registration), invite (D37). */
const AUTH_LINK_SUBJECTS = [
    'reset' => 'Set a new password',
    'create' => 'Finish creating your account',
    'invite' => 'Choose your password',
];

/**
 * Where breached passwords are looked up (Pwned Passwords, k-anonymity: only the first 5 characters of the
 * password's SHA-1 leave the server). AUTH_PWNED_URL can replace it, with the same {prefix} placeholder:
 * another https:// mirror, or file:// for a local copy of the range files.
 */
const AUTH_PWNED_URL = 'https://api.pwnedpasswords.com/range/{prefix}';

/**
 * Login rate limits (D25, D28), [hits, window in seconds], counting failed attempts only.
 * Per account and IP the limit is tight; per account from any IP it is loose, so an attacker cannot lock a victim out
 * with a handful of requests but a distributed guessing attack is still slowed down.
 */
const AUTH_LOGIN_LIMITS = ['ip' => [50, 900], 'account_ip' => [5, 900], 'account' => [100, 3600]];

/** Rate limits of the links sent by email, [hits, window in seconds], counting every request: no mailbox flooding. */
const AUTH_LINK_LIMITS = ['ip' => [10, 3600], 'email' => [3, 3600]];

/** Argon2id hash of a password, to store in the database. */
function auth_password_hash(string $password): string
{
    return password_hash($password, PASSWORD_ARGON2ID, AUTH_ARGON2_OPTIONS);
}

/**
 * true if $password matches $hash. Pass null when the user was not found: a dummy hash is verified
 * anyway (same duration) and the answer is false.
 */
function auth_password_verify(string $password, ?string $hash): bool
{
    $valid = password_verify($password, $hash ?? AUTH_DUMMY_HASH);
    return $hash !== null && $valid;
}

/** true if $hash was made with other parameters: after a successful login, store auth_password_hash() again. */
function auth_password_needs_rehash(string $hash): bool
{
    return password_needs_rehash($hash, PASSWORD_ARGON2ID, AUTH_ARGON2_OPTIONS);
}

/**
 * Logs the user in: a new session token (session fixation, ASVS) and the user id in the session.
 * Call it only after the password has been verified.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function auth_login(array &$session, int $userId): void
{
    sess_regenerate($session);
    sess_set($session, AUTH_SESSION_KEY, $userId);
}

/**
 * Logs out: the session is deleted, cookie included.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function auth_logout(array &$session): void
{
    sess_destroy($session);
}

/** Id of the logged-in user, or null for an anonymous visitor. */
function auth_user_id(array $session): ?int
{
    $id = sess_get($session, AUTH_SESSION_KEY);
    return is_int($id) ? $id : null;
}

/**
 * Id of the logged-in user; an anonymous visitor is redirected to $loginPath and the page stops.
 * Put it at the top of every page that needs a login.
 */
function auth_require(array $session, string $loginPath = '/auth/login'): int
{
    $userId = auth_user_id($session);
    if ($userId === null) {
        http_redirect($loginPath);
    }
    return $userId;
}

/**
 * true if $role grants $permission according to $policy: role => list of permissions, or true for every permission
 * (the administrator). Deny by default: no role, an unknown role or a permission not listed is false.
 *
 * @param array<string, true|list<string>> $policy
 */
function auth_can(array $policy, ?string $role, string $permission): bool
{
    if ($role === null) {
        return false;
    }
    $granted = $policy[$role] ?? [];
    return $granted === true || (is_array($granted) && in_array($permission, $granted, true));
}

/**
 * Stops the page with 403 Forbidden: anything printed so far is discarded and the generic 403 page is sent.
 * The refusal is logged (ASVS 16.3.2), with the user when given.
 * Use it for every failed authorization check: `auth_can(...) || auth_deny($user['id']);`.
 */
function auth_deny(?int $userId = null): never
{
    log_security('authz.denied', ['user' => $userId]);
    errors_respond(403, '403.php');
    exit;
}

/**
 * A user by email (case-insensitive), or null.
 *
 * @return array{id: int, email: string, password_hash: string, role: ?string, disabled_at: ?int}|null
 */
function auth_user_by_email(string $email, ?PDO $pdo = null): ?array
{
    return db_one('SELECT id, email, password_hash, role, disabled_at FROM users WHERE email = ?', [$email], $pdo);
}

/**
 * Id of the user if $password is theirs and the account is not disabled, otherwise null.
 * The password is verified even for an unknown email (same duration). A hash made with old parameters is replaced.
 * It does not log in and does not count failures: the login page does both.
 */
function auth_attempt(string $email, string $password, int $now, ?PDO $pdo = null): ?int
{
    $user = auth_user_by_email($email, $pdo);
    if (!auth_password_verify($password, $user['password_hash'] ?? null) || $user['disabled_at'] !== null) {
        return null;
    }
    if (auth_password_needs_rehash($user['password_hash'])) {
        db_run(
            'UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?',
            [auth_password_hash($password), $now, $user['id']],
            $pdo,
        );
    }
    return $user['id'];
}

/**
 * Errors of a new password, as validate_input() returns them (field => message): empty if it can be used.
 * Length first, then the confirmation, then the email address, and only then the breached passwords lookup,
 * so a typo never costs a request to Pwned Passwords.
 *
 * @return array<string, string>
 */
function auth_password_errors(string $password, string $confirm, string $email, ?string $pwnedUrl = null): array
{
    $errors = validate_input(['password' => $password], ['password' => [
        validate_required(...),
        validate_length(?, min: AUTH_PASSWORD_MIN_LENGTH, max: AUTH_PASSWORD_MAX_LENGTH),
    ]]);
    return match (true) {
        $errors !== [] => $errors,
        $password !== $confirm => ['password_confirm' => 'The two passwords do not match.'],
        auth_password_is_context_word($password, $email) => ['password' => 'Do not use your email address or the name of this site as your password.'],
        auth_password_pwned($password, $pwnedUrl) => ['password' => 'This password has appeared in a data breach: choose another one.'],
        default => [],
    };
}

/**
 * true if $password is one of the words of this site with at most some digits or symbols around it ("MyBlog2026!"):
 * the user's email or its local part, the site's name, the project's name, the domain (APP_DOMAIN, with and without
 * its last part) and AUTH_CONTEXT_WORDS. Case, spaces and symbols are ignored; words under 4 letters are not checked.
 */
function auth_password_is_context_word(string $password, string $email): bool
{
    $letters = static fn(string $text): string => (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text));
    $core = static fn(string $text): string => (string) preg_replace('/^\p{N}+|\p{N}+$/u', '', $letters($text));
    $domain = config_get('APP_DOMAIN', '');
    $words = [
        $email, explode('@', $email)[0], view_site_name(), PEIRCE_APP, $domain,
        str_contains($domain, '.') ? substr($domain, 0, (int) strrpos($domain, '.')) : '',
        ...AUTH_CONTEXT_WORDS,
    ];
    $candidates = array_filter(array_map($letters, $words), static fn(string $word): bool => mb_strlen($word) >= 4);
    return in_array($letters($password), $candidates, true) || in_array($core($password), $candidates, true);
}

/**
 * true if $password appears in Pwned Passwords. Only the first 5 hexadecimal characters of its SHA-1 are sent
 * (k-anonymity), with padding so the size of the answer reveals nothing either.
 * $url (default AUTH_PWNED_URL from the environment, then the constant) has a {prefix} placeholder.
 * A failed lookup throws: a password is never accepted unchecked.
 */
function auth_password_pwned(string $password, ?string $url = null): bool
{
    $hash = strtoupper(sha1($password));
    $source = str_replace('{prefix}', substr($hash, 0, 5), $url ?? config_get('AUTH_PWNED_URL', AUTH_PWNED_URL));
    foreach (explode("\n", auth_pwned_fetch($source)) as $line) {
        [$suffix, $count] = explode(':', trim($line), 2) + [1 => '0'];
        // Padding lines have a count of 0.
        if (strtoupper($suffix) === substr($hash, 5) && (int) $count > 0) {
            return true;
        }
    }
    return false;
}

/**
 * Body of a Pwned Passwords range: https:// (certificate verified, status 200 required) or file:// (a local copy).
 * Any other scheme throws, so the prefix never travels in clear text.
 */
function auth_pwned_fetch(string $url): string
{
    $scheme = parse_url($url, PHP_URL_SCHEME);
    if ($scheme === 'file') {
        $body = file_get_contents($url);
    } elseif ($scheme === 'https') {
        $body = file_get_contents($url, false, stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => ['Add-Padding: true', 'User-Agent: ' . view_site_name()],
                'timeout' => 5,
                'follow_location' => 0, // a redirect is an error, never a request to another host (ASVS 15.3.2)
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]));
        $status = (int) (explode(' ', http_get_last_response_headers()[0] ?? '', 3)[1] ?? 0);
        if ($status !== 200) {
            throw new RuntimeException("Pwned Passwords answered with status $status");
        }
    } else {
        throw new InvalidArgumentException('The Pwned Passwords URL must use https:// or file://');
    }
    if (!is_string($body)) {
        throw new RuntimeException('Pwned Passwords could not be read');
    }
    return $body;
}

/**
 * Creates a single-use link token for $email (who may not have an account yet) and returns it.
 * Only its SHA-256 is stored. Expired tokens of every address are deleted here.
 */
function auth_token_create(string $email, int $now, ?PDO $pdo = null): string
{
    db_run('DELETE FROM auth_tokens WHERE expires_at <= ?', [$now], $pdo);
    $token = sess_new_token();
    db_run(
        'INSERT INTO auth_tokens (id, email, expires_at) VALUES (?, ?, ?)',
        [hash('sha256', $token), $email, $now + AUTH_TOKEN_LIFETIME],
        $pdo,
    );
    return $token;
}

/**
 * The email of a valid token: it exists, has not expired and its account, if any, is not disabled. Otherwise null.
 * It does not use the token up: auth_set_password() does.
 */
function auth_token_email(string $token, int $now, ?PDO $pdo = null): ?string
{
    if (!sess_token_valid($token)) {
        return null;
    }
    return db_value(
        'SELECT t.email FROM auth_tokens t LEFT JOIN users u ON u.email = t.email
         WHERE t.id = ? AND t.expires_at > ? AND u.disabled_at IS NULL',
        [hash('sha256', $token), $now],
        $pdo,
    );
}

/**
 * Sets the password of $email, creating the account with AUTH_DEFAULT_ROLE if it does not exist (registration),
 * and returns the user id.
 * In the same transaction every link token of the address is used up and, for an existing account,
 * every session of the user is deleted (ASVS: a password change ends the other sessions).
 * Call it only for an email returned by auth_token_email() and a password without auth_password_errors().
 */
function auth_set_password(string $email, string $password, int $now, ?PDO $pdo = null): int
{
    $hash = auth_password_hash($password); // slow: outside the transaction, which holds the write lock
    return db_transaction(static function (PDO $tx) use ($email, $hash, $now): int {
        $id = db_value('SELECT id FROM users WHERE email = ?', [$email], $tx);
        if ($id === null) {
            db_run(
                'INSERT INTO users (email, password_hash, role, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
                [$email, $hash, AUTH_DEFAULT_ROLE, $now, $now],
                $tx,
            );
            $id = db_last_id($tx);
        } else {
            db_run('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?', [$hash, $now, $id], $tx);
            auth_end_sessions($id, $tx);
        }
        db_run('DELETE FROM auth_tokens WHERE email = ?', [$email], $tx);
        return $id;
    }, $pdo);
}

/** Absolute URL of the page that sets a password with $token. APP_URL is required: never built from the Host header. */
function auth_link_url(string $token): string
{
    return rtrim(config_get('APP_URL'), '/') . '/auth/password?token=' . $token;
}

/**
 * Emails $email a link to choose a password: "set a new password" if the account exists, "finish creating your
 * account" otherwise. Registration and password reset both call it, so neither page reveals which accounts exist.
 * A disabled account gets nothing.
 */
function auth_send_link(string $email, int $now, ?PDO $pdo = null): void
{
    $user = auth_user_by_email($email, $pdo);
    if ($user !== null && $user['disabled_at'] !== null) {
        return;
    }
    auth_mail_link($user['email'] ?? $email, $user !== null ? 'reset' : 'create', $now, $pdo);
}

/**
 * Emails $email a new link to choose a password. $kind (a key of AUTH_LINK_SUBJECTS) picks the subject and the text.
 */
function auth_mail_link(string $email, string $kind, int $now, ?PDO $pdo = null): void
{
    $subject = AUTH_LINK_SUBJECTS[$kind] ?? throw new InvalidArgumentException("Unknown kind of link: $kind");
    $vars = [
        'kind' => $kind,
        'url' => auth_link_url(auth_token_create($email, $now, $pdo)),
        'minutes' => intdiv(AUTH_TOKEN_LIFETIME, 60),
    ];
    $views = __DIR__ . '/views/emails/';
    mail_send(
        $email,
        $subject,
        view_render($views . 'set-password.txt.php', $vars),
        view_render($views . 'set-password.html.php', $vars),
    );
}

/**
 * Gives $email the role $role (D37): the first administrator from the seeds, or users an application creates.
 * A new account gets an unusable password and an email with a link to choose one ("invite"), so no password is ever
 * written in a file, a variable or a command line. An existing account only changes role: it has a password already.
 * Throws for an invalid email, a role not in AUTH_POLICY or a disabled account.
 */
function auth_invite(string $email, string $role, int $now, ?PDO $pdo = null): void
{
    if ($email === '' || validate_email($email) !== null) {
        throw new InvalidArgumentException("Not a valid email address: $email");
    }
    if (!array_key_exists($role, AUTH_POLICY)) {
        throw new InvalidArgumentException("Unknown role (not in AUTH_POLICY): $role");
    }
    $user = auth_user_by_email($email, $pdo);
    if ($user !== null && $user['disabled_at'] !== null) {
        throw new RuntimeException("The account is disabled: $email");
    }
    if ($user !== null) {
        db_run('UPDATE users SET role = ?, updated_at = ? WHERE id = ?', [$role, $now, $user['id']], $pdo);
        log_security('auth.role.changed', ['user' => $user['id'], 'role' => $role]);
        return;
    }
    db_run(
        'INSERT INTO users (email, password_hash, role, created_at, updated_at) VALUES (?, ?, ?, ?, ?)',
        [$email, auth_password_hash(sess_new_token()), $role, $now, $now], // a password nobody knows
        $pdo,
    );
    auth_mail_link($email, 'invite', $now, $pdo);
    log_security('auth.invited', ['account' => log_account($email), 'role' => $role]);
}

/**
 * Disables the account $userId (ASVS 7.4.2): it can no longer log in or get a link, and every session it has ends
 * now. The account and its data stay; to enable it again, set users.disabled_at back to NULL.
 */
function auth_disable(int $userId, int $now, ?PDO $pdo = null): void
{
    db_transaction(static function (PDO $tx) use ($userId, $now): void {
        db_run('UPDATE users SET disabled_at = ?, updated_at = ? WHERE id = ? AND disabled_at IS NULL', [$now, $now, $userId], $tx);
        auth_end_sessions($userId, $tx);
    }, $pdo);
    log_security('auth.account.disabled', ['user' => $userId]);
}

/**
 * Ends every session of the user $userId, or of every user when null (ASVS 7.4.5): for an administrator after an
 * incident, or for an application that changes a user's rights. Anonymous sessions stay. Returns how many ended.
 */
function auth_end_sessions(?int $userId, ?PDO $pdo = null): int
{
    $ended = $userId === null
        ? db_run("DELETE FROM sessions WHERE json_extract(data, '$." . AUTH_SESSION_KEY . "') IS NOT NULL", [], $pdo)
        : db_run("DELETE FROM sessions WHERE json_extract(data, '$." . AUTH_SESSION_KEY . "') = ?", [$userId], $pdo);
    log_security('auth.sessions.ended', ['user' => $userId ?? 'all', 'sessions' => $ended]);
    return $ended;
}

/**
 * The rate limits of a login attempt (AUTH_LOGIN_LIMITS): name => key, limit and window.
 * Keys use the lowercase email (like the database's NOCASE) and the client's IP as ratelimit_ip() gives it.
 *
 * @return array<string, array{key: string, limit: int, window: int}>
 */
function auth_login_limits(string $email, string $ip): array
{
    $account = strtolower($email);
    $network = ratelimit_ip($ip);
    return auth_limits([
        'ip' => "login:ip:$network",
        'account_ip' => "login:account-ip:$account $network",
        'account' => "login:account:$account",
    ], AUTH_LOGIN_LIMITS);
}

/**
 * The rate limits of a request for a link by email (AUTH_LINK_LIMITS): name => key, limit and window.
 *
 * @return array<string, array{key: string, limit: int, window: int}>
 */
function auth_link_limits(string $email, string $ip): array
{
    return auth_limits([
        'ip' => 'auth-link:ip:' . ratelimit_ip($ip),
        'email' => 'auth-link:email:' . strtolower($email),
    ], AUTH_LINK_LIMITS);
}

/**
 * Pairs each key with its [limit, window] setting: the shape returned by auth_login_limits() and auth_link_limits().
 *
 * @param array<string, string> $keys name => key
 * @param array<string, array{int, int}> $settings name => [limit, window]
 * @return array<string, array{key: string, limit: int, window: int}>
 */
function auth_limits(array $keys, array $settings): array
{
    return array_map(
        static fn(string $name): array => ['key' => $keys[$name], 'limit' => $settings[$name][0], 'window' => $settings[$name][1]],
        array_combine(array_keys($keys), array_keys($keys)),
    );
}

/**
 * Seconds before the request may go on: the longest wait among $limits, 0 if none is exhausted.
 *
 * @param array<string, array{key: string, limit: int, window: int}> $limits
 */
function auth_limits_retry_after(array $limits, int $now, ?PDO $pdo = null): int
{
    $wait = 0;
    foreach ($limits as $limit) {
        $wait = max($wait, ratelimit_retry_after($limit['key'], $limit['limit'], $now, $pdo));
    }
    return $wait;
}

/**
 * Records a hit on every key of $limits.
 *
 * @param array<string, array{key: string, limit: int, window: int}> $limits
 */
function auth_limits_hit(array $limits, int $now, ?PDO $pdo = null): void
{
    foreach ($limits as $limit) {
        ratelimit_hit($limit['key'], $limit['window'], $now, $pdo);
    }
}

/**
 * The logged-in user, read from the database on every call: null for an anonymous visitor, and for an account
 * deleted or disabled since the login, so that takes effect at the next request.
 *
 * @return array{id: int, email: string, role: ?string}|null
 */
function auth_user(array $session, ?PDO $pdo = null): ?array
{
    $userId = auth_user_id($session);
    if ($userId === null) {
        return null;
    }
    return db_one('SELECT id, email, role FROM users WHERE id = ? AND disabled_at IS NULL', [$userId], $pdo);
}

/**
 * Email of the logged-in user, or null for an anonymous visitor (or an account deleted or disabled meanwhile).
 */
function auth_user_email(array $session, ?PDO $pdo = null): ?string
{
    return auth_user($session, $pdo)['email'] ?? null;
}

/**
 * HTML of the account links, to put inside a <nav>: "Register · Log in" for an anonymous visitor,
 * "Hello, <email> · Log out" for a logged-in user. Log out is a POST form (CSRF), so the session is taken by reference.
 * The core layout does not print it: add <?= auth_nav($g_session) ?> to your layout's <nav>.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function auth_nav(array &$session, ?PDO $pdo = null): string
{
    $email = auth_user_email($session, $pdo);
    return view_render(__DIR__ . '/views/_nav.php', [
        'email' => $email,
        // Only a logged-in user gets a form: anonymous pages keep creating no session.
        'csrf' => $email === null ? '' : csrf_field($session),
    ]);
}
