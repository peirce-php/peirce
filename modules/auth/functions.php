<?php

declare(strict_types=1);

/*
 * Auth module: authentication and authorization functions (D23, D24), loaded by the bootstrap in every request
 * of a project that has the module. The session only remembers who is logged in (the user id);
 * roles are read from the database by the page on every request, so a revoked permission takes effect at once.
 */

/**
 * The second factors users may turn on in their profile (D45): 'totp' (an authenticator app, with recovery codes)
 * and 'email' (a code sent by email at every login). Empty: none is offered, every login is password only.
 * A user who turned one on is always asked for it, even if it is no longer offered. The environment variable
 * AUTH_SECOND_FACTORS overrides the list: comma-separated, or "none".
 *
 * @var list<'totp'|'email'>
 */
const AUTH_SECOND_FACTORS = [];

/** Seconds to enter the second factor after the password, and how many wrong codes end the attempt (ASVS 6.5.5). */
const AUTH_CHALLENGE_LIFETIME = 600;
const AUTH_CHALLENGE_ATTEMPTS = 5;

/** Wrong second-factor codes per user, [hits, window in seconds], across attempts (ASVS 6.6.3). */
const AUTH_CHALLENGE_LIMITS = ['user' => [10, 900]];

/**
 * Seconds after a login during which the profile can change the password, the second factor and the sessions
 * without asking to log in again (ASVS 7.5.1: full reauthentication before sensitive changes).
 */
const AUTH_REAUTH_WINDOW = 900;

/** Recovery codes made for an authenticator app, each usable once. */
const AUTH_RECOVERY_CODES = 10;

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
 * Logs the user in: a new session token (session fixation, ASVS) and the user id in the session, with the time of
 * the login (auth_reauthenticated()) and, from $server ($_SERVER), the device and the IP address, so the user can
 * recognize the session in their profile. Call it only after every factor has been verified: usually
 * auth_login_or_challenge() does.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param array<string, mixed> $server
 */
function auth_login(array &$session, int $userId, int $now, array $server): void
{
    sess_forget($session, '_challenge');
    sess_regenerate($session);
    sess_set($session, AUTH_SESSION_KEY, $userId);
    sess_set($session, '_auth_at', $now);
    sess_set($session, '_device', auth_device(is_string($server['HTTP_USER_AGENT'] ?? null) ? $server['HTTP_USER_AGENT'] : ''));
    $ip = $server['REMOTE_ADDR'] ?? null;
    sess_set($session, '_ip', is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null);
}

/**
 * Logs in the user $userId, whose password has just been verified, or asks for their second factor first.
 * Returns where to send the browser: $next, or /auth/verify where the code is entered (auth_challenge_start()).
 * $emailProven: the user just opened a link sent by email, which already proves what an email code would.
 *
 * @param array<string, mixed> $server
 */
function auth_login_or_challenge(
    array &$session,
    int $userId,
    string $next,
    int $now,
    array $server,
    bool $emailProven = false,
    ?PDO $pdo = null,
): string {
    $user = db_one('SELECT id, email, second_factor FROM users WHERE id = ?', [$userId], $pdo)
        ?? throw new RuntimeException("No such user: $userId");
    if ($user['second_factor'] === null || ($user['second_factor'] === 'email' && $emailProven)) {
        auth_login($session, $userId, $now, $server);
        log_security('auth.login.succeeded', ['user' => $userId, 'factor' => $user['second_factor'] === 'email' ? 'email link' : null]);
        return $next;
    }
    auth_challenge_start($session, $user, $next, $now, $pdo);
    return '/auth/verify';
}

/**
 * true if the session logged in (password and second factor) less than AUTH_REAUTH_WINDOW seconds ago: then the
 * profile may change the password, the second factor and the sessions. Otherwise send the user to
 * /auth/confirm?next=... first.
 */
function auth_reauthenticated(array $session, int $now): bool
{
    $at = sess_get($session, '_auth_at');
    return auth_user_id($session) !== null && is_int($at) && $now - $at < AUTH_REAUTH_WINDOW;
}

/** A short description of the browser and system of a User-Agent ("Firefox on Linux"), for the list of sessions. */
function auth_device(string $userAgent): string
{
    $browser = match (true) {
        str_contains($userAgent, 'Edg/') => 'Edge',
        str_contains($userAgent, 'OPR/') => 'Opera',
        str_contains($userAgent, 'Firefox/') || str_contains($userAgent, 'FxiOS/') => 'Firefox',
        str_contains($userAgent, 'Chrome/') || str_contains($userAgent, 'CriOS/') => 'Chrome',
        str_contains($userAgent, 'Safari/') => 'Safari',
        default => 'A browser',
    };
    $system = match (true) {
        str_contains($userAgent, 'iPhone') || str_contains($userAgent, 'iPad') => 'iOS',
        str_contains($userAgent, 'Android') => 'Android',
        str_contains($userAgent, 'Windows') => 'Windows',
        str_contains($userAgent, 'Mac OS X') || str_contains($userAgent, 'Macintosh') => 'macOS',
        str_contains($userAgent, 'CrOS') => 'ChromeOS',
        str_contains($userAgent, 'Linux') => 'Linux',
        default => null,
    };
    return $system === null ? $browser : "$browser on $system";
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

/**
 * Where a login lands when the page asked for nothing else (no ?next=): the dashboard in a project that has the
 * dashboard module, otherwise the home page.
 */
function auth_home(): string
{
    return in_array('dashboard', PEIRCE_MODULES, true) ? '/dashboard' : '/';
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
 * @return array{id: int, email: string, password_hash: string, role: ?string, disabled_at: ?int, second_factor: ?string}|null
 */
function auth_user_by_email(string $email, ?PDO $pdo = null): ?array
{
    return db_one('SELECT id, email, password_hash, role, disabled_at, second_factor FROM users WHERE email = ?', [$email], $pdo);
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
 * @return array{id: int, email: string, role: ?string, second_factor: ?string}|null
 */
function auth_user(array $session, ?PDO $pdo = null): ?array
{
    $userId = auth_user_id($session);
    if ($userId === null) {
        return null;
    }
    return db_one('SELECT id, email, role, second_factor FROM users WHERE id = ? AND disabled_at IS NULL', [$userId], $pdo);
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

/**
 * The second factors offered to users: AUTH_SECOND_FACTORS, or the environment variable of the same name
 * (comma-separated, "none" for none). Throws for an unknown factor.
 *
 * @return list<'totp'|'email'>
 */
function auth_second_factors(): array
{
    $value = config_get('AUTH_SECOND_FACTORS', AUTH_SECOND_FACTORS === [] ? 'none' : implode(',', AUTH_SECOND_FACTORS));
    $factors = $value === 'none' ? [] : array_map(trim(...), explode(',', $value));
    foreach ($factors as $factor) {
        if (!in_array($factor, ['totp', 'email'], true)) {
            throw new UnexpectedValueException("Unknown second factor in AUTH_SECOND_FACTORS: $factor");
        }
    }
    return array_values(array_unique($factors));
}

/**
 * Turns the user's second factor to 'email' or off (null), and logs it. Turning it off also forgets the
 * authenticator app and its recovery codes: what an administrator does, after checking who is asking, for a user
 * who lost their phone and their codes (ASVS 6.4.4). An authenticator app is turned on with auth_totp_enable().
 */
function auth_second_factor_set(int $userId, ?string $factor, int $now, ?PDO $pdo = null): void
{
    if ($factor !== null && $factor !== 'email') {
        throw new InvalidArgumentException("Use auth_totp_enable() for an authenticator app, not: $factor");
    }
    db_transaction(static function (PDO $tx) use ($userId, $factor, $now): void {
        db_run(
            'UPDATE users SET second_factor = ?, totp_secret = NULL, totp_last_step = NULL, updated_at = ? WHERE id = ?',
            [$factor, $now, $userId],
            $tx,
        );
        db_run('DELETE FROM auth_recovery_codes WHERE user_id = ?', [$userId], $tx);
    }, $pdo);
    log_security($factor === null ? 'auth.second_factor.disabled' : 'auth.second_factor.enabled', ['user' => $userId, 'factor' => $factor]);
}

/** RFC 4648 base32 of $bytes, without padding: how authenticator apps take their key. */
function auth_base32_encode(string $bytes): string
{
    $bits = implode('', array_map(static fn(string $c): string => str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT), str_split($bytes)));
    $bits = str_pad($bits, (int) ceil(strlen($bits) / 5) * 5, '0');
    return implode('', array_map(static fn(string $chunk): string => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[(int) bindec($chunk)], str_split($bits, 5)));
}

/** The bytes of a base32 string (case, spaces and padding ignored). Throws if it is not base32. */
function auth_base32_decode(string $text): string
{
    $text = strtoupper((string) preg_replace('/[\s=]+/', '', $text));
    if (preg_match('/^[A-Z2-7]*$/D', $text) !== 1) {
        throw new InvalidArgumentException('Not base32');
    }
    $bits = implode('', array_map(
        static fn(string $c): string => str_pad(decbin((int) strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $c)), 5, '0', STR_PAD_LEFT),
        str_split($text),
    ));
    return implode('', array_map(static fn(string $byte): string => chr((int) bindec($byte)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
}

/** A new authenticator key: 160 random bits in base32 (RFC 4226 recommends 160). */
function auth_totp_secret(): string
{
    return auth_base32_encode(random_bytes(20));
}

/** The 6-digit code of $secret (base32) for the 30-second $step (RFC 6238: HMAC-SHA1, as every app supports). */
function auth_totp_code(string $secret, int $step): string
{
    $hash = hash_hmac('sha1', pack('J', $step), auth_base32_decode($secret), true);
    $offset = ord($hash[19]) & 0x0F;
    $number = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16) | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
    return str_pad((string) ($number % 1_000_000), 6, '0', STR_PAD_LEFT);
}

/**
 * The step whose code is $code, within one step of $now either way (clocks drift), or null. Steps up to $usedStep
 * do not count: a code works only once (ASVS 6.5.1).
 */
function auth_totp_match(string $secret, string $code, int $now, ?int $usedStep = null): ?int
{
    if (preg_match('/^\d{6}$/D', $code) !== 1) {
        return null;
    }
    $current = intdiv($now, 30);
    foreach ([$current - 1, $current, $current + 1] as $step) {
        if (($usedStep === null || $step > $usedStep) && hash_equals(auth_totp_code($secret, $step), $code)) {
            return $step;
        }
    }
    return null;
}

/**
 * The otpauth:// URI of $secret for the account $email, as authenticator apps read it from a QR code; the site's
 * name is the issuer.
 */
function auth_totp_uri(string $secret, string $email): string
{
    $issuer = rawurlencode(view_site_name());
    return "otpauth://totp/$issuer:" . rawurlencode($email) . "?secret=$secret&issuer=$issuer&algorithm=SHA1&digits=6&period=30";
}

/**
 * Turns on the authenticator app with $secret if $code is its current code (so the app is known to work), and
 * returns new recovery codes to show the user once. null if the code is wrong: nothing changes.
 *
 * @return list<string>|null
 */
function auth_totp_enable(int $userId, string $secret, string $code, int $now, ?PDO $pdo = null): ?array
{
    $step = auth_totp_match($secret, $code, $now);
    if ($step === null) {
        return null;
    }
    $codes = db_transaction(static function (PDO $tx) use ($userId, $secret, $step, $now): array {
        db_run(
            "UPDATE users SET second_factor = 'totp', totp_secret = ?, totp_last_step = ?, updated_at = ? WHERE id = ?",
            [$secret, $step, $now, $userId],
            $tx,
        );
        return auth_recovery_codes_create($userId, $tx);
    }, $pdo);
    log_security('auth.second_factor.enabled', ['user' => $userId, 'factor' => 'totp']);
    return $codes;
}

/**
 * New recovery codes for the user, replacing the old ones: AUTH_RECOVERY_CODES codes of 120 random bits, written as
 * six groups of four base32 characters. Only their SHA-256 is stored; show them to the user once.
 *
 * @return list<string>
 */
function auth_recovery_codes_create(int $userId, ?PDO $pdo = null): array
{
    db_run('DELETE FROM auth_recovery_codes WHERE user_id = ?', [$userId], $pdo);
    $codes = [];
    for ($i = 0; $i < AUTH_RECOVERY_CODES; $i++) {
        $code = auth_base32_encode(random_bytes(15));
        db_run('INSERT INTO auth_recovery_codes (id, user_id) VALUES (?, ?)', [hash('sha256', $code), $userId], $pdo);
        $codes[] = strtolower(implode('-', str_split($code, 4)));
    }
    log_security('auth.recovery_codes.created', ['user' => $userId]);
    return $codes;
}

/** Uses up the recovery code $code of the user (case, spaces and dashes ignored): true if it was valid. */
function auth_recovery_code_use(int $userId, string $code, ?PDO $pdo = null): bool
{
    $normalized = strtoupper((string) preg_replace('/[\s-]+/', '', $code));
    $used = db_run('DELETE FROM auth_recovery_codes WHERE id = ? AND user_id = ?', [hash('sha256', $normalized), $userId], $pdo) === 1;
    if ($used) {
        log_security('auth.recovery_code.used', ['user' => $userId, 'left' => auth_recovery_codes_left($userId, $pdo)]);
    }
    return $used;
}

/** How many unused recovery codes the user has. */
function auth_recovery_codes_left(int $userId, ?PDO $pdo = null): int
{
    return db_value('SELECT count(*) FROM auth_recovery_codes WHERE user_id = ?', [$userId], $pdo);
}

/**
 * Starts the second step of a login: the session remembers who passed the password, for AUTH_CHALLENGE_LIFETIME
 * seconds, and where to go next. For the 'email' factor a 6-digit code is emailed now; only its SHA-256 stays in the
 * session. The session is not logged in until auth_challenge_verify() succeeds.
 *
 * @param array{id: int, email: string, second_factor: ?string} $user
 */
function auth_challenge_start(array &$session, array $user, string $next, int $now, ?PDO $pdo = null): void
{
    $challenge = [
        'user' => $user['id'],
        'factor' => $user['second_factor'] ?? throw new InvalidArgumentException('The user has no second factor'),
        'next' => $next,
        'expires_at' => $now + AUTH_CHALLENGE_LIFETIME,
        'attempts' => 0,
        'code' => null,
    ];
    sess_set($session, '_challenge', $challenge);
    if ($challenge['factor'] === 'email') {
        auth_challenge_send($session, $user['email'], $now);
    }
    log_security('auth.challenge.started', ['user' => $user['id'], 'factor' => $challenge['factor']]);
}

/**
 * Emails a new code for the pending 'email' challenge, replacing the previous one, and restarts its time.
 * Throws if there is none.
 */
function auth_challenge_send(array &$session, string $email, int $now): void
{
    $challenge = auth_challenge($session, $now);
    if ($challenge === null || $challenge['factor'] !== 'email') {
        throw new LogicException('No email challenge to send a code for');
    }
    $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
    sess_set($session, '_challenge', [...$challenge, 'code' => hash('sha256', $code), 'expires_at' => $now + AUTH_CHALLENGE_LIFETIME]);
    $vars = ['code' => $code, 'minutes' => intdiv(AUTH_CHALLENGE_LIFETIME, 60)];
    $views = __DIR__ . '/views/emails/';
    mail_send(
        $email,
        'Your login code', // not in the subject: notifications and mail logs show subjects
        view_render($views . 'code.txt.php', $vars),
        view_render($views . 'code.html.php', $vars),
    );
}

/**
 * The pending challenge of the session, or null if there is none or its time is over.
 *
 * @return array{user: int, factor: string, next: string, expires_at: int, attempts: int, code: ?string}|null
 */
function auth_challenge(array $session, int $now): ?array
{
    $challenge = sess_get($session, '_challenge');
    return is_array($challenge) && $challenge['expires_at'] > $now ? $challenge : null;
}

/**
 * Checks $code against the pending challenge: the emailed code, or the authenticator's code (each usable once), or
 * one of its recovery codes. Returns the user's id when it is right; then call auth_login(). A wrong code counts:
 * after AUTH_CHALLENGE_ATTEMPTS the challenge ends and the login starts over. A disabled account never passes.
 */
function auth_challenge_verify(array &$session, string $code, int $now, ?PDO $pdo = null): ?int
{
    $challenge = auth_challenge($session, $now);
    if ($challenge === null) {
        return null;
    }
    $user = db_one(
        'SELECT id, totp_secret, totp_last_step FROM users WHERE id = ? AND disabled_at IS NULL AND second_factor = ?',
        [$challenge['user'], $challenge['factor']],
        $pdo,
    );
    $code = trim($code);
    $valid = $user !== null && match ($challenge['factor']) {
        'email' => $challenge['code'] !== null && hash_equals($challenge['code'], hash('sha256', $code)),
        'totp' => strlen((string) preg_replace('/[\s-]+/', '', $code)) > 6
            ? auth_recovery_code_use($user['id'], $code, $pdo)
            : auth_totp_use($user['id'], (string) $user['totp_secret'], $user['totp_last_step'], $code, $now, $pdo),
        default => false,
    };
    if ($valid) {
        sess_forget($session, '_challenge');
        return $challenge['user'];
    }
    $attempts = $challenge['attempts'] + 1;
    $attempts >= AUTH_CHALLENGE_ATTEMPTS
        ? sess_forget($session, '_challenge')
        : sess_set($session, '_challenge', [...$challenge, 'attempts' => $attempts]);
    log_security('auth.challenge.failed', ['user' => $challenge['user'], 'factor' => $challenge['factor'], 'attempts' => $attempts]);
    return null;
}

/**
 * true if $code is the user's authenticator code now and was not used yet; it is then marked as used, atomically,
 * so two requests with the same code cannot both pass.
 */
function auth_totp_use(int $userId, string $secret, ?int $usedStep, string $code, int $now, ?PDO $pdo = null): bool
{
    $step = auth_totp_match($secret, $code, $now, $usedStep);
    return $step !== null && db_run(
        'UPDATE users SET totp_last_step = ? WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)',
        [$step, $userId, $step],
        $pdo,
    ) === 1;
}

/**
 * The rate limits of second-factor codes for the user (AUTH_CHALLENGE_LIMITS), counting wrong codes.
 *
 * @return array<string, array{key: string, limit: int, window: int}>
 */
function auth_challenge_limits(int $userId): array
{
    return auth_limits(['user' => "challenge:user:$userId"], AUTH_CHALLENGE_LIMITS);
}

/**
 * The logged-in sessions of the user, the newest first: the session's key (sessions.id, the SHA-256 of its token,
 * which cannot be turned back into it), when it logged in, when it expires, and the device and IP of the login.
 *
 * @return list<array{id: string, created_at: int, expires_at: int, device: ?string, ip: ?string}>
 */
function auth_sessions(int $userId, int $now, ?PDO $pdo = null): array
{
    return db_all(
        "SELECT id, created_at, expires_at, json_extract(data, '$._device') AS device, json_extract(data, '$._ip') AS ip
         FROM sessions WHERE json_extract(data, '$." . AUTH_SESSION_KEY . "') = ? AND expires_at > ?
         ORDER BY created_at DESC, id",
        [$userId, $now],
        $pdo,
    );
}

/**
 * Ends the sessions $ids of the user (ASVS 7.5.2): keys from auth_sessions(); keys of other users' sessions are
 * ignored. Returns how many ended.
 *
 * @param list<string> $ids
 */
function auth_end_user_sessions(int $userId, array $ids, ?PDO $pdo = null): int
{
    $ended = 0;
    foreach (array_unique($ids) as $id) {
        $ended += db_run(
            "DELETE FROM sessions WHERE id = ? AND json_extract(data, '$." . AUTH_SESSION_KEY . "') = ?",
            [$id, $userId],
            $pdo,
        );
    }
    log_security('auth.sessions.ended', ['user' => $userId, 'sessions' => $ended, 'by' => 'user']);
    return $ended;
}
