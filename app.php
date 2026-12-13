<?php

declare(strict_types=1);

/*
 * Configuration of this project (D35). An application file: the project owns it, `peirce new` writes it,
 * a framework update never overwrites it. Values that change between deploys are environment variables instead
 * (see docs/structure.md); these describe what the application is.
 */

/** Name of the project: lowercase letters, digits and dashes. The database is <name>.sqlite (D19) and, without APP_NAME, the site is called after it. */
const PEIRCE_APP = 'peirce';

/** The modules, in dependency order (D24): functions, migrations, routes /<module>/… (D29) and dashboard sections (D30). */
const PEIRCE_MODULES = ['auth', 'dashboard', 'blog'];

/** Core pages: exact path => file in views/. A path cannot start with a module's name: the module would take it. */
const PEIRCE_PAGES = [
    '/' => 'home.php',
    '/about' => 'about.php',
];
