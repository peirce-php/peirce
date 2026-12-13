<?php

declare(strict_types=1);

/*
 * Configuration from environment variables (12-factor, factor III).
 */

/**
 * Value of an environment variable. Looks in $_SERVER first (where FrankenPHP puts the variables
 * of the Caddyfile's `env` directive), then in the process environment.
 * With no value and no default it throws: missing configuration is never hidden.
 */
function config_get(string $name, ?string $default = null): string
{
    $value = $_SERVER[$name] ?? getenv($name);
    if (is_string($value) && $value !== '') {
        return $value;
    }
    if ($default !== null) {
        return $default;
    }
    throw new RuntimeException("Missing environment variable: $name");
}

/** Project root (the directory that contains bootstrap.php and app.php). */
function config_root(): string
{
    return dirname(__DIR__);
}

/**
 * The module list (PEIRCE_MODULES), checked: the names become directories and URL prefixes (D24, D29),
 * so each one must be lowercase letters, digits and dashes, starting with a letter, and appear once.
 * A wrong list is a bug: it throws.
 *
 * @param list<string> $modules
 * @return list<string>
 */
function config_modules(array $modules): array
{
    foreach ($modules as $module) {
        if (!is_string($module) || preg_match('/^[a-z][a-z0-9-]*$/', $module) !== 1) {
            throw new LogicException('Invalid module name in PEIRCE_MODULES: ' . var_export($module, true));
        }
    }
    if (count(array_unique($modules)) !== count($modules) || !array_is_list($modules)) {
        throw new LogicException('PEIRCE_MODULES must be a list of distinct names');
    }
    return $modules;
}

/**
 * true in development: APP_ENV=development, which `peirce dev` sets. Without APP_ENV the environment is production,
 * so a forgotten variable never exposes development pages. Any other value is a mistake: it throws.
 */
function config_is_development(): bool
{
    return match (config_get('APP_ENV', 'production')) {
        'development' => true,
        'production' => false,
        default => throw new UnexpectedValueException('APP_ENV must be "development" or "production"'),
    };
}

/**
 * The project's name (PEIRCE_APP in app.php), checked: it names the database file and the default site name,
 * so it must be lowercase letters, digits and dashes, starting with a letter. A wrong name is a bug: it throws.
 */
function config_app(string $name): string
{
    if (preg_match('/^[a-z][a-z0-9-]*$/', $name) !== 1) {
        throw new LogicException('Invalid project name in PEIRCE_APP: ' . var_export($name, true));
    }
    return $name;
}

/**
 * The core pages (PEIRCE_PAGES in app.php), checked: each path is "/" or lowercase segments, each file a PHP file
 * directly in views/, and no path starts with the name of a module in $modules, which would take it (D29).
 *
 * @param array<string, string> $pages path => file
 * @param list<string> $modules
 * @return array<string, string>
 */
function config_pages(array $pages, array $modules): array
{
    foreach ($pages as $path => $file) {
        if (!is_string($path) || preg_match('#^/(?:[a-z0-9-]+(?:/[a-z0-9-]+)*)?$#', $path) !== 1) {
            throw new LogicException('Invalid path in PEIRCE_PAGES: ' . var_export($path, true));
        }
        if (!is_string($file) || preg_match('/^[a-z0-9][a-z0-9_-]*\.php$/', $file) !== 1) {
            throw new LogicException("Invalid view for $path in PEIRCE_PAGES: " . var_export($file, true));
        }
        if (in_array(http_segment($path), $modules, true)) {
            throw new LogicException("The page $path is under the module " . http_segment($path) . ', which would take it');
        }
    }
    return $pages;
}

