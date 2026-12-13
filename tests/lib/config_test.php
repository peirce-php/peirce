<?php

declare(strict_types=1);

$unset = static function (string $name): void {
    putenv($name);
    unset($_SERVER[$name]);
};

return [
    'config_get reads the process environment' => static function () use ($unset): void {
        putenv('PEIRCE_TEST_VAR=from-process');
        test_assert_same('from-process', config_get('PEIRCE_TEST_VAR'));
        $unset('PEIRCE_TEST_VAR');
    },

    'config_get prefers $_SERVER (the Caddyfile env directive)' => static function () use ($unset): void {
        putenv('PEIRCE_TEST_VAR=from-process');
        $_SERVER['PEIRCE_TEST_VAR'] = 'from-server';
        test_assert_same('from-server', config_get('PEIRCE_TEST_VAR'));
        $unset('PEIRCE_TEST_VAR');
    },

    'config_get uses the default when the variable is missing or empty' => static function () use ($unset): void {
        test_assert_same('default', config_get('PEIRCE_TEST_MISSING', 'default'));
        putenv('PEIRCE_TEST_VAR=');
        test_assert_same('default', config_get('PEIRCE_TEST_VAR', 'default'));
        $unset('PEIRCE_TEST_VAR');
    },

    'config_get throws with no value and no default' => static function (): void {
        $e = test_assert_throws(RuntimeException::class, static fn() => config_get('PEIRCE_TEST_MISSING'));
        test_assert_contains('PEIRCE_TEST_MISSING', $e->getMessage());
    },

    'config_root is the directory of bootstrap.php and app.php' => static function (): void {
        test_assert_true(is_file(config_root() . '/bootstrap.php'));
        test_assert_true(is_file(config_root() . '/app.php'));
    },

    'config_modules accepts the module list as written' => static function (): void {
        test_assert_same(['auth', 'dashboard', 'blog', 'shop-2'], config_modules(['auth', 'dashboard', 'blog', 'shop-2']));
        test_assert_same([], config_modules([]));
        test_assert_same(PEIRCE_MODULES, config_modules(PEIRCE_MODULES));
    },

    'config_modules refuses names that are not safe paths and URL prefixes' => static function (): void {
        foreach (['', 'Auth', '../lib', 'a/b', '2fa', 'blog ', 'my_module'] as $name) {
            test_assert_throws(LogicException::class, static fn() => config_modules(['auth', $name]), var_export($name, true));
        }
    },

    'config_modules refuses duplicates' => static function (): void {
        test_assert_throws(LogicException::class, static fn() => config_modules(['auth', 'auth']));
    },

    'config_is_development: production unless APP_ENV says development' => static function (): void {
        $check = static fn(string $value): array => test_php('require "bootstrap.php"; var_export(config_is_development());', ['APP_ENV' => $value]);
        test_assert_same('false', $check('')['stdout'], 'missing: production');
        test_assert_same('false', $check('production')['stdout']);
        test_assert_same('true', $check('development')['stdout']);
        test_assert_same(1, $check('dev')['code'], 'a typo throws');
    },

    'config_app accepts lowercase names with dashes only' => static function (): void {
        test_assert_same('my-blog2', config_app('my-blog2'));
        foreach (['', 'MyBlog', 'my_blog', '2blog', '../db', 'my blog'] as $name) {
            test_assert_throws(LogicException::class, static fn() => config_app($name), var_export($name, true));
        }
    },

    'config_pages accepts exact paths to files in views/' => static function (): void {
        $pages = ['/' => 'home.php', '/about' => 'about.php', '/legal/privacy' => 'privacy-policy.php'];
        test_assert_same($pages, config_pages($pages, ['auth']));
        test_assert_same(PEIRCE_PAGES, config_pages(PEIRCE_PAGES, PEIRCE_MODULES));
    },

    'config_pages refuses unsafe paths and files' => static function (): void {
        $cases = [
            ['about' => 'about.php'], ['/about/' => 'about.php'], ['/About' => 'about.php'], ['/a//b' => 'a.php'],
            ['/about' => '../lib/db.php'], ['/about' => 'sub/about.php'], ['/about' => 'about.html'], ['/about' => ''],
        ];
        foreach ($cases as $pages) {
            test_assert_throws(LogicException::class, static fn() => config_pages($pages, []), test_export($pages));
        }
    },

    'config_pages refuses a page a module would take' => static function (): void {
        $e = test_assert_throws(LogicException::class, static fn() => config_pages(['/blog/archive' => 'archive.php'], ['auth', 'blog']));
        test_assert_contains('under the module blog', $e->getMessage());
    },

    'db_path: DB_PATH, or the project name in the root' => static function (): void {
        $path = static fn(string $value): string => test_php('require "bootstrap.php"; echo db_path();', ['DB_PATH' => $value])['stdout'];
        test_assert_same(config_root() . '/' . PEIRCE_APP . '.sqlite', $path(''));
        test_assert_same('/tmp/other.sqlite', $path('/tmp/other.sqlite'));
    },

    'the site is named after the project unless APP_NAME says otherwise' => static function (): void {
        $name = static fn(string $value): string => test_php('require "bootstrap.php"; echo view_site_name();', ['APP_NAME' => $value])['stdout'];
        test_assert_same(ucfirst(str_replace('-', ' ', PEIRCE_APP)), $name(''));
        test_assert_same('My Blog', $name('My Blog'));
    },

    'config_module reads the manifests of the modules' => static function (): void {
        test_assert_same(['requires' => ['auth', 'dashboard'], 'test_env' => ['BLOG_COMMENTS' => 'everyone']], config_module(config_root(), 'blog'));
        test_assert_same(['requires' => ['auth'], 'test_env' => []], config_module(config_root(), 'dashboard'));
        foreach (PEIRCE_MODULES as $module) {
            test_assert_true(is_array(config_module(config_root(), $module)), "$module has a manifest");
        }
    },

    'config_module refuses a missing or invalid manifest' => static function (): void {
        $root = sys_get_temp_dir() . '/peirce-test-' . bin2hex(random_bytes(6));
        $write = static function (string $name, string $code) use ($root): void {
            mkdir("$root/modules/$name", 0700, true);
            file_put_contents("$root/modules/$name/module.php", "<?php\n\nreturn $code;\n");
        };
        try {
            $write('empty', '[]');
            test_assert_same(['requires' => [], 'test_env' => []], config_module($root, 'empty'), 'both keys are optional');
            $write('scalar', "'auth'");
            $write('unknown-key', "['requires' => [], 'routes' => []]");
            $write('not-list', "['requires' => ['a' => 'auth']]");
            $write('bad-name', "['requires' => ['Auth']]");
            $write('itself', "['requires' => ['itself']]");
            $write('bad-env', "['test_env' => ['lower' => 'x']]");
            $write('env-value', "['test_env' => ['X' => 1]]");
            foreach (['missing', '../x', 'scalar', 'unknown-key', 'not-list', 'bad-name', 'itself', 'bad-env', 'env-value'] as $name) {
                test_assert_throws(UnexpectedValueException::class, static fn() => config_module($root, $name), $name);
            }
        } finally {
            test_remove_dir($root);
        }
    },

    'config_module_order adds the required modules, each after what it needs' => static function (): void {
        $requires = ['auth' => [], 'dashboard' => ['auth'], 'blog' => ['auth', 'dashboard'], 'shop' => ['auth'], 'gallery' => []];
        $manifest = static fn(string $m): array => ['requires' => $requires[$m] ?? throw new UnexpectedValueException("Unknown module: $m"), 'test_env' => []];
        test_assert_same([], config_module_order([], $manifest));
        test_assert_same(['auth', 'dashboard', 'blog'], config_module_order(['blog'], $manifest));
        test_assert_same(['auth', 'dashboard', 'blog'], config_module_order(['blog', 'auth', 'dashboard'], $manifest));
        test_assert_same(['gallery', 'auth', 'shop', 'dashboard', 'blog'], config_module_order(['gallery', 'shop', 'blog'], $manifest));
        test_assert_throws(UnexpectedValueException::class, static fn() => config_module_order(['nope'], $manifest));
        $cycle = static fn(string $m): array => ['requires' => ['a' => ['b'], 'b' => ['a']][$m], 'test_env' => []];
        $e = test_assert_throws(UnexpectedValueException::class, static fn() => config_module_order(['a'], $cycle));
        test_assert_contains('a → b → a', $e->getMessage());
    },

    'the modules of app.php are in the order their manifests require' => static function (): void {
        test_assert_same(PEIRCE_MODULES, config_module_order(PEIRCE_MODULES, static fn(string $m): array => config_module(config_root(), $m)));
    },

    'config_env_parse reads NAME=value lines' => static function (): void {
        $text = "# comment\n\nAPP_ENV=development\r\nexport MAIL_FROM=noreply@example.com \nEMPTY=\nQUOTED=\"two words # not a comment\"\nSINGLE='a=b'\nlower_case=ok\n";
        test_assert_same([
            'APP_ENV' => 'development',
            'MAIL_FROM' => 'noreply@example.com',
            'EMPTY' => '',
            'QUOTED' => 'two words # not a comment',
            'SINGLE' => 'a=b',
            'lower_case' => 'ok',
        ], config_env_parse($text));
        test_assert_same([], config_env_parse(''));
    },

    'config_env_parse refuses malformed lines without showing their values' => static function (): void {
        foreach (["zq9secret\n", "1X=zq9secret\n", "A B=zq9secret\n", "A = zq9secret\n", "X=\"zq9secret\n", "X='zq9secret\"\n", "X=1\nX=zq9secret\n"] as $text) {
            $e = test_assert_throws(UnexpectedValueException::class, static fn() => config_env_parse($text), $text);
            test_assert_true(!str_contains($e->getMessage(), 'zq9secret'), 'no value in the message: ' . $e->getMessage());
        }
        test_assert_contains('line 2', test_assert_throws(UnexpectedValueException::class, static fn() => config_env_parse("A=1\nbad"))->getMessage());
    },
];

