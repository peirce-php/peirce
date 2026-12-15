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

/** `peirce new --local` of this framework, run from $cwd. */
$new = static fn(string $cwd, string ...$args): array => $run([PHP_BINARY, 'php-cli', config_root() . '/peirce', 'new', ...$args, '--local'], $cwd);

/**
 * A fake GitHub in $dir for `peirce new` without --local: this working tree as the release archive of $version
 * (with VERSION set to $versionFile), and $latest as the latest release (null: none). Returns the environment that
 * points `peirce new` to it.
 *
 * @return array<string, string>
 */
$fakeGithub = static function (string $dir, string $version, ?string $latest, ?string $versionFile = null) use ($run): array {
    $top = "$dir/build/peirce-$version";
    mkdir($top, 0700, true);
    $files = $run(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], config_root());
    $list = "$dir/files";
    file_put_contents($list, implode("\0", array_filter(explode("\0", $files['stdout']), static fn(string $f): bool => is_file(config_root() . "/$f"))));
    test_assert_same(0, $run(['tar', '-cf', "$dir/tree.tar", '--null', '-T', $list], config_root())['code']);
    test_assert_same(0, $run(['tar', '-xf', "$dir/tree.tar", '-C', $top], $dir)['code']);
    file_put_contents("$top/VERSION", ($versionFile ?? $version) . "\n");
    mkdir("$dir/github/peirce-php/peirce/archive/refs/tags", 0700, true);
    test_assert_same(0, $run(['tar', '-czf', "$dir/github/peirce-php/peirce/archive/refs/tags/v$version.tar.gz", '-C', "$dir/build", "peirce-$version"], $dir)['code']);
    mkdir("$dir/api/repos/peirce-php/peirce/releases", 0700, true);
    if ($latest !== null) {
        file_put_contents("$dir/api/repos/peirce-php/peirce/releases/latest", json_encode(['tag_name' => "v$latest"]));
    }
    return ['PEIRCE_GITHUB' => "file://$dir/github", 'PEIRCE_GITHUB_API' => "file://$dir/api"];
};

return [
    'cli_new_args reads the name, the modules, the version and --local' => static function (): void {
        $plain = ['version' => null, 'local' => false];
        test_assert_same(['name' => 'myblog', 'with' => [], ...$plain], cli_new_args(['myblog']));
        test_assert_same(['name' => 'myblog', 'with' => ['blog', 'shop'], ...$plain], cli_new_args(['myblog', '--with', 'blog,shop']));
        test_assert_same(['name' => 'my-blog2', 'with' => ['blog', 'auth'], ...$plain], cli_new_args(['--with=blog', 'my-blog2', '--with', 'auth,blog']));
        test_assert_same(['name' => 'x', 'with' => [], 'version' => '0.1.0', 'local' => false], cli_new_args(['x', '--version', '0.1.0']));
        test_assert_same(['name' => 'x', 'with' => [], 'version' => '1.2.3', 'local' => false], cli_new_args(['--version=1.2.3', 'x']));
        test_assert_same(['name' => 'x', 'with' => [], 'version' => null, 'local' => true], cli_new_args(['x', '--local']));
        foreach ([[], ['a', 'b'], ['MyBlog'], ['1blog'], ['my_blog'], ['x', '--with'], ['x', '--with=a,,b'], ['x', '--auth'],
            ['x', '--version'], ['x', '--version', 'v0.1.0'], ['x', '--version', '0.1'], ['x', '--version', '0.1.0', '--local']] as $args) {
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

    'the global peirce passes its commands to a clone of the framework, and outside any refuses them' => static function () use ($run, $tempDir): void {
        $dir = $tempDir();
        mkdir("$dir/clone/tests", 0700, true);
        file_put_contents("$dir/clone/peirce", '<?php echo "the clone runs: " . implode(" ", array_slice($argv, 1));');
        file_put_contents("$dir/clone/bootstrap.php", '<?php');
        $inside = $run([PHP_BINARY, 'php-cli', config_root() . '/peirce', 'test', 'tests'], "$dir/clone/tests");
        test_assert_same('the clone runs: test tests', $inside['stdout'], $inside['stderr']);

        $outside = $run([PHP_BINARY, 'php-cli', config_root() . '/peirce', 'test'], $dir);
        test_assert_same(2, $outside['code']);
        test_assert_contains('Not inside a Peirce project', $outside['stderr']);
        test_assert_same(0, $run([PHP_BINARY, 'php-cli', config_root() . '/peirce', 'help'], $dir)['code'], 'help works anywhere');
        test_assert_contains('inside a Peirce project', $run([PHP_BINARY, 'php-cli', config_root() . '/peirce', 'new', 'app', '--local'], "$dir/clone")['stderr'], 'no project inside a clone');
    },

    'generated projects pass their own tests, each module in the smallest project that has it' => static function () use ($new, $run, $tempDir): void {
        $dir = $tempDir();
        // The four suites run at the same time: one after the other they would take most of the whole run.
        $running = [];
        foreach (['core' => [], 'auth' => ['auth'], 'dashboard' => ['dashboard'], 'blog' => ['blog']] as $name => $with) {
            $created = $new($dir, "p-$name", ...($with === [] ? [] : ['--with', implode(',', $with)]));
            test_assert_same(0, $created['code'], $created['stderr']);
            $paths = $with === [] ? ['tests'] : ['tests/views', "tests/modules/$name"];
            $running[$name] = proc_open(
                [PHP_BINARY, 'php-cli', './peirce', 'test', ...$paths],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$dir/$name.out", 'w'], 2 => ['file', "$dir/$name.err", 'w']],
                $pipes,
                "$dir/p-$name",
                array_diff_key(getenv(), ['DB_PATH' => true]), // projects use their own <name>.sqlite
            );
        }
        foreach ($running as $name => $process) {
            $code = proc_close($process);
            $stdout = (string) file_get_contents("$dir/$name.out");
            test_assert_same(0, $code, "p-$name: " . $stdout . file_get_contents("$dir/$name.err"));
            test_assert_contains(' 0 failed, 0 errors', $stdout, "p-$name");
        }
    },

    'without --local, peirce new makes the project with the latest release from GitHub' => static function () use ($run, $tempDir, $fakeGithub): void {
        $dir = $tempDir();
        $env = $fakeGithub($dir, '9.8.7', '9.8.7');
        mkdir("$dir/work");
        $result = $run([PHP_BINARY, 'php-cli', config_root() . '/peirce', 'new', 'shop'], "$dir/work", $env);
        test_assert_same(0, $result['code'], $result['stderr']);
        test_assert_contains('Downloading Peirce 9.8.7 from GitHub', $result['stdout']);
        test_assert_contains('Created shop (Peirce 9.8.7)', $result['stdout']);
        test_assert_same('9.8.7', json_decode((string) file_get_contents("$dir/work/shop/peirce.lock"), true)['version'] ?? null);
        test_assert_same([], glob(sys_get_temp_dir() . '/peirce-release-*') ?: [], 'the download is removed');
    },

    'peirce new refuses a missing release, a release without its VERSION, and no release at all' => static function () use ($run, $tempDir, $fakeGithub): void {
        $dir = $tempDir();
        $env = $fakeGithub($dir, '9.8.7', null, '9.8.7-dev');
        mkdir("$dir/work");
        $new = static fn(string ...$args): array => $run([PHP_BINARY, 'php-cli', config_root() . '/peirce', 'new', 'shop', ...$args], "$dir/work", $env);
        $none = $new();
        test_assert_same(1, $none['code']);
        test_assert_contains('No release of Peirce found on GitHub', $none['stderr']);
        test_assert_contains('--local', $none['stderr']);
        test_assert_contains('There is no Peirce 1.0.0 on GitHub', $new('--version', '1.0.0')['stderr']);
        $wrong = $new('--version', '9.8.7');
        test_assert_same(1, $wrong['code']);
        test_assert_contains('is not Peirce 9.8.7 (VERSION: 9.8.7-dev)', $wrong['stderr']);
        test_assert_true(!file_exists("$dir/work/shop"), 'nothing written');
    },

    'cli_fetch reads https and file URLs only' => static function () use ($tempDir): void {
        $dir = $tempDir();
        file_put_contents("$dir/a", 'body');
        test_assert_same('body', cli_fetch("file://$dir/a"));
        test_assert_same(null, cli_fetch("file://$dir/missing"));
        test_assert_throws(InvalidArgumentException::class, static fn() => cli_fetch('http://example.com/'));
    },
];
