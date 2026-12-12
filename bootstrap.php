<?php

declare(strict_types=1);

/*
 * The only place with side effects (D6): loads the libraries in an explicit order and registers the handlers.
 * Used by both the front controller and the CLI: nothing here may assume an HTTP request.
 */

require __DIR__ . '/lib/config.php';
require __DIR__ . '/lib/log.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/errors.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/sess.php';
require __DIR__ . '/lib/security.php';

set_error_handler(errors_handle_error(...));
set_exception_handler(errors_handle_exception(...));
register_shutdown_function(errors_handle_shutdown(...));
