<?php

declare(strict_types=1);

/*
 * Logs as a stream (12-factor, factor XI; D7): everything goes through frankenphp_log, which writes JSON
 * to stderr both in the server and from the CLI. Never log files.
 */

/** @param array<string, mixed> $context */
function log_info(string $message, array $context = []): void
{
    frankenphp_log($message, FRANKENPHP_LOG_LEVEL_INFO, $context);
}

/** @param array<string, mixed> $context */
function log_warning(string $message, array $context = []): void
{
    frankenphp_log($message, FRANKENPHP_LOG_LEVEL_WARN, $context);
}

/** @param array<string, mixed> $context */
function log_error(string $message, array $context = []): void
{
    frankenphp_log($message, FRANKENPHP_LOG_LEVEL_ERROR, $context);
}

/**
 * Log context of an exception: class, file and line, chain of causes.
 *
 * @return array<string, mixed>
 */
function log_exception_context(Throwable $throwable): array
{
    $context = [
        'exception' => $throwable::class,
        'file' => $throwable->getFile(),
        'line' => $throwable->getLine(),
    ];
    if ($throwable->getPrevious() !== null) {
        $context['previous'] = log_exception_context($throwable->getPrevious())
            + ['message' => $throwable->getPrevious()->getMessage()];
    }
    return $context;
}

/**
 * A security event (ASVS V16.3): what happened, to whom, from where. $event is a dotted name, such as
 * 'auth.login.failed'; names ending in '.failed' or '.denied' are logged as warnings, the others as info.
 * Over HTTP the client's IP, the method and the path (never the query string, which may carry a token) are added.
 * $context says who (a user id, or log_account() for an email) and nothing secret: no passwords, tokens or emails.
 *
 * @param array<string, mixed> $context
 */
function log_security(string $event, array $context = []): void
{
    $request = PHP_SAPI === 'cli' ? [] : [
        'ip' => $_SERVER['REMOTE_ADDR'] ?? null,
        'method' => http_method(),
        'path' => http_path($_SERVER['REQUEST_URI'] ?? '/'),
    ];
    $failure = str_ends_with($event, '.failed') || str_ends_with($event, '.denied');
    frankenphp_log(
        "Security event: $event",
        $failure ? FRANKENPHP_LOG_LEVEL_WARN : FRANKENPHP_LOG_LEVEL_INFO,
        ['event' => $event, ...$request, ...$context],
    );
}

/**
 * A pseudonym of an email address for the logs: the first 16 hex characters of the SHA-256 of its lowercase form.
 * The same address always gives the same pseudonym, so events about one account can be followed, without writing
 * the address itself into the logs.
 */
function log_account(string $email): string
{
    return substr(hash('sha256', strtolower(trim($email))), 0, 16);
}
