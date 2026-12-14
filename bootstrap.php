<?php

declare(strict_types=1);

/*
 * The only place with side effects (D6): loads the libraries and the modules' functions in an explicit order
 * and registers the handlers.
 * Used by both the front controller and the CLI: nothing here may assume an HTTP request.
 */

require __DIR__ . '/lib/config.php';
require __DIR__ . '/lib/log.php';
require __DIR__ . '/lib/http.php';
require __DIR__ . '/lib/errors.php';
require __DIR__ . '/lib/db.php';
require __DIR__ . '/lib/sess.php';
require __DIR__ . '/lib/security.php';
require __DIR__ . '/lib/validate.php';
require __DIR__ . '/lib/flash.php';
require __DIR__ . '/lib/ratelimit.php';
require __DIR__ . '/lib/view.php';
require __DIR__ . '/lib/mail.php';
require __DIR__ . '/lib/sitemap.php';
require __DIR__ . '/lib/qr.php';

// The project's configuration (D35): name, modules and core pages, checked before anything uses them.
require __DIR__ . '/app.php';
config_app(PEIRCE_APP);
config_pages(PEIRCE_PAGES, PEIRCE_MODULES);

foreach (config_modules(PEIRCE_MODULES) as $module) {
    require __DIR__ . '/modules/' . $module . '/functions.php';
}
unset($module);

set_error_handler(errors_handle_error(...));
set_exception_handler(errors_handle_exception(...));
register_shutdown_function(errors_handle_shutdown(...));
