<?php

declare(strict_types=1);

/*
 * Rate limiting in SQLite (D25): a fixed-window counter per key, shared by every process (12-factor: no local state).
 *
 * The page decides what a key is and what counts as a hit, e.g. for a login, the failed attempts
 * per IP and per account:
 *
 *   $keys = ['login:ip:' . ratelimit_ip(http_client_ip($_SERVER)), 'login:account:' . $email];
 *
 * Keys are stored as their SHA-256: the table holds no email addresses or IPs.
 */

/** Database id of a key. */
function ratelimit_id(string $key): string
{
    return hash('sha256', $key);
}

/**
 * Records a hit for $key and returns the hits in the current window (1 for the first one).
 * A window starts with the first hit and lasts $window seconds. Expired counters of every key are deleted here,
 * so the table stays as small as the attacks in progress.
 */
function ratelimit_hit(string $key, int $window, int $now, ?PDO $pdo = null): int
{
    if ($window <= 0) {
        throw new InvalidArgumentException('The window must be a positive number of seconds');
    }
    db_run('DELETE FROM rate_limits WHERE reset_at <= ?', [$now], $pdo);
    // One statement, so concurrent requests cannot both read the same count.
    return db_value(
        'INSERT INTO rate_limits (id, hits, reset_at) VALUES (:id, 1, :now + :window)
         ON CONFLICT (id) DO UPDATE SET
             hits = CASE WHEN reset_at <= :now THEN 1 ELSE hits + 1 END,
             reset_at = CASE WHEN reset_at <= :now THEN :now + :window ELSE reset_at END
         RETURNING hits',
        ['id' => ratelimit_id($key), 'now' => $now, 'window' => $window],
        $pdo,
    );
}

/**
 * Seconds before $key may try again: 0 while it has fewer than $limit hits in its window, otherwise
 * the time left until the window ends. Check it before doing the work the limit protects.
 */
function ratelimit_retry_after(string $key, int $limit, int $now, ?PDO $pdo = null): int
{
    $row = db_one('SELECT hits, reset_at FROM rate_limits WHERE id = ?', [ratelimit_id($key)], $pdo);
    if ($row === null || $row['reset_at'] <= $now || $row['hits'] < $limit) {
        return 0;
    }
    return $row['reset_at'] - $now;
}

/** Forgets the hits of $key, e.g. the failed attempts of an account after a successful login. */
function ratelimit_clear(string $key, ?PDO $pdo = null): void
{
    db_run('DELETE FROM rate_limits WHERE id = ?', [ratelimit_id($key)], $pdo);
}

/**
 * The part of an IP address to limit: an IPv4 address as is, an IPv6 address as its /64 network,
 * because a single client usually controls a whole /64.
 */
function ratelimit_ip(string $ip): string
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        return $ip;
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
        throw new InvalidArgumentException("Not an IP address: $ip");
    }
    return inet_ntop(substr(inet_pton($ip), 0, 8) . str_repeat("\0", 8)) . '/64';
}

/**
 * Stops the page with 429 Too Many Requests and a Retry-After header: anything printed so far is discarded
 * and the generic 429 page is sent.
 */
function ratelimit_deny(int $retryAfter): never
{
    if (!headers_sent()) {
        header('Retry-After: ' . max(1, $retryAfter));
    }
    log_security('ratelimit.denied', ['retry_after' => $retryAfter]);
    errors_respond(429, '429.php');
    exit;
}
