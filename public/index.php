<?php

declare(strict_types=1);

$g_viewDir = dirname(__DIR__) . '/views/';

$g_layout = $g_viewDir . '_layout.php';

$g_route = $_SERVER['REQUEST_URI'];
$g_hxRequest = isset($_SERVER['HTTP_HX_REQUEST']) && $_SERVER['HTTP_HX_REQUEST'] == 'true';

register_shutdown_function(static function () use ($g_route): void {
    $error = error_get_last();

    $fatalTypes = [
        E_ERROR,
        E_PARSE,
        E_CORE_ERROR,
        E_COMPILE_ERROR,
        E_USER_ERROR,
    ];

    $isFatal = $error !== null && in_array($error['type'], $fatalTypes, true);

    $status = http_response_code();

    $message = sprintf('Request completed:     %d     %s', $status, $g_route);

    if ($isFatal) {
        $message = sprintf('Request failed:     %d     %s', $status, $g_route);

        frankenphp_log($message, FRANKENPHP_LOG_LEVEL_ERROR, [
            'fatal_error' => $error['message'],
            'file' => $error['file'],
            'line' => $error['line'],
        ]);

        return;
    }

    frankenphp_log($message, FRANKENPHP_LOG_LEVEL_INFO);
});

function errors_exception_handler(Throwable $throwable): void
{
    global $g_layout, $g_content;
    frankenphp_log($throwable->getMessage(), FRANKENPHP_LOG_LEVEL_ERROR, [
        'exception' => $throwable::class,
        'file' => $throwable->getFile(),
        'line' => $throwable->getLine(),
    ]);
    $g_content = 'An unexpected error occurred. Please check the logs for more information.' . PHP_EOL;
    require $g_layout;
}

set_exception_handler('errors_exception_handler');

function db_connection(): PDO
{
    $sqliteFile = dirname(__DIR__) . '/database.sqlite';
    $conn = new PDO('sqlite:' . $sqliteFile);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    return $conn;
}

ob_start();
switch ($g_route) {
    case '':
    case '/':
        require $g_viewDir . 'home.php';
        break;

    case '/about':
        require $g_viewDir . 'about.php';
        break;

    case '/styleguide':
        require $g_viewDir . 'styleguide.php';
        break;

    case '/htmx':
        echo '<p>Hello</p>';
        break;

    default:
        http_response_code(404);
        require $g_viewDir . '404.php';
}
$g_content = ob_get_clean();

if ($g_hxRequest) {
    echo $g_content;
} else {
    require $g_layout;
}
