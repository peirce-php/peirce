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

/** Project root (the directory that contains bootstrap.php). */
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

