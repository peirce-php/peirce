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
function auth_require(array $session, string $loginPath = '/login'): int
{
    return auth_user_id($session) ?? http_redirect($loginPath);
}

/**
 * true if $role grants $permission according to $policy (role => list of permissions).
 * Deny by default: no role, an unknown role or a permission not listed is false.
 *
 * @param array<string, list<string>> $policy
 */
function auth_can(array $policy, ?string $role, string $permission): bool
{
    return $role !== null && in_array($permission, $policy[$role] ?? [], true);
}

/**
 * Stops the page with 403 Forbidden: anything printed so far is discarded and the generic 403 page is sent.
 * Use it for every failed authorization check: `auth_can(...) || auth_deny();`.
 */
function auth_deny(): never
{
    errors_respond(403, '403.php');
    exit;
}
