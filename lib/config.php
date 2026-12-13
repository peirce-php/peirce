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

/**
 * The manifest of a module (D38): modules/<name>/module.php returns ['requires' => list of modules it needs,
 * 'test_env' => environment variables of the test server]. Both keys may be left out. Read by the CLI, never by
 * requests. A missing file or a wrong value throws.
 *
 * @return array{requires: list<string>, test_env: array<string, string>}
 */
function config_module(string $root, string $name): array
{
    $file = $root . '/modules/' . $name . '/module.php';
    if (preg_match('/^[a-z][a-z0-9-]*$/', $name) !== 1 || !is_file($file)) {
        throw new UnexpectedValueException("Module without a manifest: modules/$name/module.php");
    }
    $manifest = (static fn(string $__file): mixed => require $__file)($file);
    $unknown = is_array($manifest) ? array_diff(array_keys($manifest), ['requires', 'test_env']) : [];
    $requires = is_array($manifest) ? ($manifest['requires'] ?? []) : null;
    $env = is_array($manifest) ? ($manifest['test_env'] ?? []) : null;
    $valid = $unknown === []
        && is_array($requires) && array_is_list($requires)
        && array_all($requires, static fn(mixed $r): bool => is_string($r) && $r !== $name && preg_match('/^[a-z][a-z0-9-]*$/', $r) === 1)
        && is_array($env)
        && array_all($env, static fn(mixed $v, mixed $k): bool => is_string($k) && preg_match('/^[A-Z][A-Z0-9_]*$/', $k) === 1 && is_string($v));
    if (!$valid) {
        throw new UnexpectedValueException("Invalid manifest: modules/$name/module.php (requires: list of modules, test_env: NAME => string)");
    }
    return ['requires' => $requires, 'test_env' => $env];
}

/**
 * $modules with every module they require, each after the modules it needs: the order of PEIRCE_MODULES (D24, D38).
 * Modules keep the order given where the requirements allow it. A cycle or an unknown module throws.
 *
 * @param list<string> $modules
 * @param callable(string): array{requires: list<string>, test_env: array<string, string>} $manifest
 * @return list<string>
 */
function config_module_order(array $modules, callable $manifest): array
{
    $order = [];
    $visit = static function (string $module, array $path) use (&$visit, &$order, $manifest): void {
        if (in_array($module, $order, true)) {
            return;
        }
        if (in_array($module, $path, true)) {
            throw new UnexpectedValueException('Modules require each other: ' . implode(' → ', [...$path, $module]));
        }
        foreach ($manifest($module)['requires'] as $required) {
            $visit($required, [...$path, $module]);
        }
        $order[] = $module;
    };
    foreach ($modules as $module) {
        $visit($module, []);
    }
    return $order;
}

/**
 * The variables of an env file (D39): one NAME=value per line, `#` comment lines and blank lines ignored, an optional
 * `export ` prefix, a value optionally in single or double quotes. Nothing else: no interpolation, no escapes, no
 * multi-line values, no comments after a value. A malformed line or a repeated name throws; the message gives the line
 * number only, never the value, which may be a secret.
 *
 * @return array<string, string>
 */
function config_env_parse(string $text): array
{
    $vars = [];
    foreach (explode("\n", str_replace("\r\n", "\n", $text)) as $i => $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $number = $i + 1;
        if (preg_match('/^(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)=(.*)$/', $line, $match) !== 1) {
            throw new UnexpectedValueException("Env file, line $number: expected NAME=value");
        }
        [, $name, $value] = $match;
        $value = trim($value);
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            if (strlen($value) < 2 || $value[-1] !== $value[0]) {
                throw new UnexpectedValueException("Env file, line $number: unclosed quote");
            }
            $value = substr($value, 1, -1);
        }
        if (array_key_exists($name, $vars)) {
            throw new UnexpectedValueException("Env file, line $number: $name is already set");
        }
        $vars[$name] = $value;
    }
    return $vars;
}

