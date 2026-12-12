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
