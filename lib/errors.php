<?php

declare(strict_types=1);

/*
 * Centralized error handling. The handlers are registered by bootstrap.php.
 * Users only get a generic page (ASVS: no error details); the details go to the logs.
 */

/** Error types that stop the script and never reach the exception handler. */
const ERRORS_FATAL_TYPES = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];

/**
 * Error handler: turns warnings and notices into ErrorException, so no error goes unnoticed.
 * Respects error_reporting() and the @ operator.
 */
function errors_handle_error(int $severity, string $message, string $file, int $line): bool
{
    if ((error_reporting() & $severity) === 0) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
}

/** Exception handler: log with details, then a 500 page (HTTP) or exit code 1 (CLI). */
function errors_handle_exception(Throwable $throwable): void
{
    log_error($throwable->getMessage(), log_exception_context($throwable));
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, 'Error: ' . $throwable->getMessage() . PHP_EOL);
        exit(1);
    }
    errors_respond_500();
}

/**
 * Shutdown: fatal errors never reach the exception handler, this function catches them.
 * Over HTTP it also logs the outcome of the request.
 */
function errors_handle_shutdown(): void
{
    $error = error_get_last();
    $fatal = $error !== null && in_array($error['type'], ERRORS_FATAL_TYPES, true);

    if ($fatal) {
        log_error($error['message'], ['file' => $error['file'], 'line' => $error['line']]);
        if (PHP_SAPI !== 'cli') {
            errors_respond_500();
        }
    }
    if (PHP_SAPI !== 'cli') {
        $status = http_response_code();
        $path = http_path($_SERVER['REQUEST_URI'] ?? '/');
        $fatal || $status >= 500
            ? log_error('Request failed', ['status' => $status, 'method' => http_method(), 'path' => $path])
            : log_info('Request completed', ['status' => $status, 'method' => http_method(), 'path' => $path]);
    }
}

/** Discards any output produced so far and sends the generic error page with status 500. */
function errors_respond_500(): void
{
    errors_respond(500, '500.php');
}

/**
 * Discards any output produced so far and sends $view (a file in views/) with $status:
 * inside the default layout, or alone for a partial htmx request.
 * The page goes into a new buffer, so later shutdown functions can still send headers (the session cookie).
 */
function errors_respond(int $status, string $view): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($status);
    }
    ob_start();
    echo errors_page($view, http_wants_fragment($_SERVER));
}

/** An error page from views/ ($view, default the generic 500 page), inside the default layout unless $fragment. */
function errors_page(string $view = '500.php', bool $fragment = false): string
{
    $views = config_root() . '/views/';
    ob_start();
    require $views . $view;
    $g_content = ob_get_clean();
    if ($fragment) {
        return $g_content;
    }
    ob_start();
    require $views . '_layout.php';
    return ob_get_clean();
}
