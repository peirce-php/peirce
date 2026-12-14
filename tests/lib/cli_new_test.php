<?php

declare(strict_types=1);

/*
 * `peirce new` (D38) and the global `peirce` passing commands to a project. The last tests generate real projects in a
 * temporary directory and run their own tests: what a developer gets is what is tested.
 */

/** Runs a command in $cwd; returns exit code and output. */
$run = static function (array $command, string $cwd, array $env = []): array {
    $base = array_diff_key(getenv(), ['DB_PATH' => true]); // projects use their own <name>.sqlite
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, [...$base, ...$env]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
};

/** A new empty temporary directory, removed when the test run ends. */
$tempDir = static function (): string {
    $dir = sys_get_temp_dir() . '/peirce-test-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    register_shutdown_function(static fn() => test_remove_dir($dir));
    return $dir;
};

/** `peirce new` of this framework, run from $cwd. */
$new = static fn(string $cwd, string ...$args): array => $run([PHP_BINARY, 'php-cli', config_root() . '/peirce', 'new', ...$args], $cwd);

return [
    'cli_new_args reads the name and the modules' => static function (): void {
        test_assert_same(['name' => 'myblog', 'with' => []], cli_new_args(['myblog']));
        test_assert_same(['name' => 'myblog', 'with' => ['blog', 'shop']], cli_new_args(['myblog', '--with', 'blog,shop']));
        test_assert_same(['name' => 'my-blog2', 'with' => ['blog', 'auth']], cli_new_args(['--with=blog', 'my-blog2', '--with', 'auth,blog']));
        foreach ([[], ['a', 'b'], ['MyBlog'], ['1blog'], ['my_blog'], ['x', '--with'], ['x', '--with=a,,b'], ['x', '--auth']] as $args) {
            test_assert_true(is_string(cli_new_args($args)), json_encode($args));
        }
    },

    'cli_new_app writes the name and the modules, keeping the rest of app.php' => static function (): void {
        $app = cli_new_app((string) file_get_contents(config_root() . '/app.php'), 'myblog', ['auth', 'dashboard']);
        test_assert_contains("const PEIRCE_APP = 'myblog';", $app);
        test_assert_contains("const PEIRCE_MODULES = ['auth', 'dashboard'];", $app);
        test_assert_contains("'/about' => 'about.php',", $app);
        test_assert_contains("const PEIRCE_MODULES = [];", cli_new_app($app, 'x', []));
        test_assert_throws(UnexpectedValueException::class, static fn() => cli_new_app('<?php', 'x', []));
    },

    'cli_new_robots drops the rules of the modules left out' => static function (): void {
        $robots = "User-agent: *\nDisallow: /auth/\nDisallow: /dashboard\nDisallow: /blog/dashboard\nDisallow: /private\n";
        test_assert_same("User-agent: *\nDisallow: /auth/\nDisallow: /private\n", cli_new_robots($robots, ['auth', 'blog', 'dashboard'], ['auth']));
        test_assert_same($robots, cli_new_robots($robots, ['auth', 'blog', 'dashboard'], ['auth', 'dashboard', 'blog']));
    },

    'cli_new_gitignore keeps the lines before the marker' => static function (): void {
        $gitignore = cli_new_gitignore((string) file_get_contents(config_root() . '/.gitignore'));
        test_assert_contains('*.sqlite', $gitignore);
        test_assert_contains('public/css/style.css', $gitignore);
        test_assert_true(!str_contains($gitignore, 'docs/'), 'no lines of the framework repository');
        test_assert_throws(UnexpectedValueException::class, static fn() => cli_new_gitignore("*.sqlite\n"));
    },

    'every framework path exists and the modules offered have a manifest' => static function (): void {
        foreach ([...CLI_FRAMEWORK_PATHS, 'input.css', 'Caddyfile.dev', 'public/favicon.svg', 'tests/views'] as $path) {
            test_assert_true(file_exists(config_root() . '/' . $path), $path);
        }
        test_assert_same(['auth', 'blog', 'dashboard'], cli_new_available_modules(config_root()));
    },

    'cli_new_files: framework files in peirce.lock, application files apart, nothing of other modules' => static function (): void {
        $files = cli_new_files(config_root(), 'myapp', ['auth']);
        $lock = json_decode($files['peirce.lock']['content'], true, flags: JSON_THROW_ON_ERROR);
        test_assert_same(trim((string) file_get_contents(config_root() . '/VERSION')), $lock['version']);
        $framework = array_keys(array_filter($files, static fn(array $f): bool => $f['framework']));
        test_assert_same($framework, array_keys($lock['files']), 'the lock lists exactly the framework files');
        foreach ($lock['files'] as $path => $hash) {
            $source = $path === 'PEIRCE-LICENSE' ? 'LICENSE' : $path; // the one file renamed in a project
            test_assert_same(hash_file('sha256', config_root() . '/' . $source), $hash, $path);
        }
        foreach (['lib/db.php', 'public/index.php', 'views/_head.php', 'migrations/0001_sessions.sql', 'dev/hot-reload/index.js'] as $path) {
            test_assert_true($files[$path]['framework'] ?? false, "$path is a framework file");
        }
        foreach (['app.php', 'views/home.php', 'views/_layout.php', 'input.css', 'modules/auth/module.php', 'tests/modules/auth/pages_test.php',
                  'tests/fixtures/auth/pwned/5BAA6.txt', 'tests/views/pages_test.php', 'public/robots.txt', '.gitignore', 'README.md', '.env'] as $path) {
            test_assert_true(isset($files[$path]) && !$files[$path]['framework'], "$path is an application file");
        }
        foreach (array_keys($files) as $path) {
            test_assert_true(
                !preg_match('#^(modules|tests/modules|tests/fixtures)/(blog|dashboard)/|^(docs|tests/lib|tests/public)/|^public/css/|^(TODO|PRD|DECISIONS|CLAUDE)\.md$|\.sqlite$#', $path),
                "$path is not copied",
            );
        }
    },

    'peirce new refuses bad names, unknown modules, existing directories and the framework directory' => static function () use ($new, $tempDir): void {
        $dir = $tempDir();
        test_assert_same(2, $new($dir, 'Bad_Name')['code']);
        $unknown = $new($dir, 'app', '--with', 'shop');
        test_assert_same(1, $unknown['code']);
        test_assert_contains('Unknown module: shop (available: auth, blog, dashboard)', $unknown['stderr']);
        mkdir($dir . '/taken');
        test_assert_contains('taken already exists', $new($dir, 'taken')['stderr']);
        $inside = $new(config_root() . '/tests', 'app');
        test_assert_same(1, $inside['code']);
        test_assert_contains('outside the framework', $inside['stderr']);
        test_assert_true(!file_exists(config_root() . '/tests/app'), 'nothing written');
    },

    'a new project refuses `new` and receives the commands of the global peirce' => static function () use ($new, $run, $tempDir): void {
        $dir = $tempDir();
        $created = $new($dir, 'shop');
        test_assert_same(0, $created['code'], $created['stderr']);
        test_assert_contains('Created shop (Peirce ', $created['stdout']);
        test_assert_true(is_executable($dir . '/shop/peirce'), './peirce is executable');
        test_assert_true(is_executable($dir . '/shop/.githooks/pre-push'), 'the pre-push hook is executable');
        test_assert_same(file_get_contents(config_root() . '/LICENSE'), file_get_contents($dir . '/shop/PEIRCE-LICENSE'), 'the framework\'s license');
        test_assert_true(!file_exists($dir . '/shop/LICENSE'), 'LICENSE is the project\'s to write');
        test_assert_true(is_file($dir . '/shop/.github/workflows/ci.yml'), 'the CI workflow');
        test_assert_true(isset(json_decode((string) file_get_contents($dir . '/shop/peirce.lock'), true)['files']['PEIRCE-LICENSE']), 'a framework file');
        test_assert_same(cli_env_development(), file_get_contents($dir . '/shop/.env'), 'the development .env');
        test_assert_contains('.env', (string) file_get_contents($dir . '/shop/.gitignore'));
        test_assert_same(realpath($dir . '/shop'), cli_project_root($dir . '/shop/views'));
        test_assert_same(null, cli_project_root($dir));

        test_assert_contains('inside a Peirce project', $new($dir . '/shop', 'other')['stderr']);
        $local = $run([PHP_BINARY, 'php-cli', $dir . '/shop/peirce', 'new', 'other'], $dir);
        test_assert_contains('runs from the framework, not from a project', $local['stderr']);

        // The global peirce, run inside the project, works on the project: its database is shop.sqlite, there.
        $migrate = $run([PHP_BINARY, 'php-cli', config_root() . '/peirce', 'migrate'], $dir . '/shop/views');
        test_assert_same(0, $migrate['code'], $migrate['stderr']);
        test_assert_contains('Applied core/0001_sessions.sql', $migrate['stdout']);
        test_assert_true(is_file($dir . '/shop/shop.sqlite'), 'the project\'s database');
    },

    'generated projects pass their own tests, each module in the smallest project that has it' => static function () use ($new, $run, $tempDir): void {
        $dir = $tempDir();
        foreach (['core' => [], 'auth' => ['auth'], 'dashboard' => ['dashboard'], 'blog' => ['blog']] as $name => $with) {
            $created = $new($dir, "p-$name", ...($with === [] ? [] : ['--with', implode(',', $with)]));
            test_assert_same(0, $created['code'], $created['stderr']);
            $paths = $with === [] ? ['tests'] : ['tests/views', "tests/modules/$name"];
            $tests = $run([PHP_BINARY, 'php-cli', './peirce', 'test', ...$paths], "$dir/p-$name");
            test_assert_same(0, $tests['code'], "p-$name: " . $tests['stdout'] . $tests['stderr']);
            test_assert_contains(' 0 failed, 0 errors', $tests['stdout'], "p-$name");
        }
    },
];
