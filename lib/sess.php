<?php

declare(strict_types=1);

/*
 * Sessions in SQLite (D21), without PHP's session extension.
 *
 * The front controller owns the state as $g_session: it loads it with sess_load() and saves it at shutdown
 * with sess_respond(). Pages change it through the functions below, which take it by reference.
 * The prefix is "sess_" because PHP's own session_* functions already exist.
 *
 * Shape of the state:
 * array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>}
 */

const SESS_COOKIE = '__Host-sid';

/**
 * Session timeouts in seconds, from the environment.
 *
 * @return array{idle: int, lifetime: int}
 */
function sess_settings(): array
{
    $seconds = static function (string $name, string $default): int {
        $value = config_get($name, $default);
        if (!ctype_digit($value) || (int) $value <= 0) {
            throw new UnexpectedValueException("$name must be a positive number of seconds");
        }
        return (int) $value;
    };
    return [
        'idle' => $seconds('SESSION_IDLE_TIMEOUT', '7200'),  // 2 hours without requests
        'lifetime' => $seconds('SESSION_LIFETIME', '43200'), // 12 hours at most, however active
    ];
}

/** true if $token has the shape of a session token (43 base64url characters). */
function sess_token_valid(string $token): bool
{
    return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
}

/** A new random session token. */
function sess_new_token(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

/** Database key of a token: only its hash is stored. */
function sess_key(string $token): string
{
    return hash('sha256', $token);
}

/**
 * Loads the session of the cookie token, if it is valid and not expired.
 * Otherwise the session is empty: it gets a new token only if something is stored in it.
 *
 * @return array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>}
 */
function sess_load(?string $cookie, int $now, ?PDO $pdo = null): array
{
    $session = ['token' => null, 'data' => [], 'created_at' => null, 'had_cookie' => $cookie !== null, 'new_token' => false, 'stale' => []];
    if ($cookie === null || !sess_token_valid($cookie)) {
        return $session;
    }
    $row = db_one('SELECT data, created_at, expires_at FROM sessions WHERE id = ?', [sess_key($cookie)], $pdo);
    if ($row === null) {
        return $session;
    }
    if ($row['expires_at'] <= $now) {
        db_run('DELETE FROM sessions WHERE id = ?', [sess_key($cookie)], $pdo);
        return $session;
    }
    return [
        ...$session,
        'token' => $cookie,
        'data' => json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR),
        'created_at' => $row['created_at'],
    ];
}

/** A value from the session, or $default. */
function sess_get(array $session, string $key, mixed $default = null): mixed
{
    return $session['data'][$key] ?? $default;
}

/**
 * Stores a value in the session. It must be JSON-serializable (scalars, arrays, null).
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function sess_set(array &$session, string $key, mixed $value): void
{
    $session['data'][$key] = $value;
}

/**
 * Removes a value from the session.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function sess_forget(array &$session, string $key): void
{
    unset($session['data'][$key]);
}

/**
 * Gives the session a new token and drops the old one (session fixation, ASVS):
 * call it on login, logout and every privilege change. The CSRF token is dropped too.
 * The absolute lifetime restarts from now.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function sess_regenerate(array &$session): void
{
    if ($session['token'] !== null) {
        $session['stale'][] = $session['token'];
    }
    $session['token'] = null;
    $session['created_at'] = null;
    unset($session['data']['_csrf']);
}

/**
 * Empties the session and deletes it, cookie included.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @param-out array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 */
function sess_destroy(array &$session): void
{
    sess_regenerate($session);
    $session['data'] = [];
}

/**
 * Writes the session to the database and returns it updated.
 * An empty session is deleted; a non-empty one without token gets a new one.
 * Every save pushes the idle expiry forward, never beyond the absolute lifetime.
 *
 * @param array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>} $session
 * @return array{token: ?string, data: array<string, mixed>, created_at: ?int, had_cookie: bool, new_token: bool, stale: list<string>}
 */
function sess_save(array $session, int $now, ?PDO $pdo = null): array
{
    foreach ($session['stale'] as $token) {
        db_run('DELETE FROM sessions WHERE id = ?', [sess_key($token)], $pdo);
    }
    $session['stale'] = [];

    if ($session['data'] === []) {
        if ($session['token'] !== null) {
            db_run('DELETE FROM sessions WHERE id = ?', [sess_key($session['token'])], $pdo);
        }
        return [...$session, 'token' => null, 'created_at' => null];
    }

    if ($session['token'] === null) {
        $session = [...$session, 'token' => sess_new_token(), 'created_at' => $now, 'new_token' => true];
    }
    $settings = sess_settings();
    db_run(
        'INSERT INTO sessions (id, data, created_at, expires_at) VALUES (:id, :data, :created_at, :expires_at)
         ON CONFLICT (id) DO UPDATE SET data = excluded.data, expires_at = excluded.expires_at',
        [
            'id' => sess_key($session['token']),
            'data' => json_encode($session['data'], JSON_THROW_ON_ERROR),
            'created_at' => $session['created_at'],
            'expires_at' => min($now + $settings['idle'], $session['created_at'] + $settings['lifetime']),
        ],
        $pdo,
    );
    return $session;
}

/**
 * The Set-Cookie header value the response needs, or null if the cookie does not change:
 * a new token is sent once, an emptied session clears the cookie the browser still has.
 */
function sess_cookie(array $session): ?string
{
    $attributes = '; Path=/; Secure; HttpOnly; SameSite=Lax';
    if ($session['new_token'] && $session['token'] !== null) {
        return SESS_COOKIE . '=' . $session['token'] . $attributes;
    }
    if ($session['token'] === null && $session['had_cookie']) {
        return SESS_COOKIE . '=' . $attributes . '; Max-Age=0';
    }
    return null;
}

/** Deletes expired sessions and returns how many. */
function sess_gc(int $now, ?PDO $pdo = null): int
{
    return db_run('DELETE FROM sessions WHERE expires_at <= ?', [$now], $pdo);
}

/**
 * End of the request: saves the session, sends the cookie if needed (with Cache-Control: no-store, as every response
 * of a session) and, once every hundred requests,
 * deletes the expired sessions. Called by the front controller at shutdown.
 */
function sess_respond(array $session, int $now): void
{
    $session = sess_save($session, $now);
    $cookie = sess_cookie($session);
    if ($cookie !== null || $session['data'] !== []) {
        if (headers_sent($file, $line)) {
            throw new LogicException("Session headers not sent: output already started at $file:$line");
        }
        // A response for one session (a logged-in page, a form with its token) is never kept by a browser or a
        // cache (ASVS 14.3.2). Anonymous pages without a session stay cacheable.
        header('Cache-Control: no-store');
    }
    if ($cookie !== null) {
        header('Set-Cookie: ' . $cookie, false);
    }
    if (random_int(1, 100) === 1) {
        sess_gc($now);
    }
}
