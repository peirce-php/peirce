<?php

declare(strict_types=1);

/*
 * install.sh (D47), run with sh in a fake HOME, cloning this repository instead of GitHub's.
 */

/** Runs install.sh with $env on top of a PATH without the fake bin directory; returns exit code and output. */
$install = static function (string $home, array $env = []): array {
    $process = proc_open(
        ['sh', config_root() . '/install.sh'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $home,
        ['HOME' => $home, 'PATH' => (string) getenv('PATH'), 'SHELL' => '/bin/bash', 'PEIRCE_REPOSITORY' => config_root(), ...$env],
    );
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['code' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
};

/** A new empty directory as HOME, removed when the test run ends. */
$home = static function (): string {
    $dir = sys_get_temp_dir() . '/peirce-test-home-' . bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    register_shutdown_function(static fn() => test_remove_dir($dir));
    return $dir;
};

return [
    'install.sh is POSIX sh' => static function (): void {
        foreach (array_filter(['sh', 'dash'], static fn(string $s): bool => is_executable("/bin/$s") || is_executable("/usr/bin/$s")) as $shell) {
            exec("$shell -n " . escapeshellarg(config_root() . '/install.sh') . ' 2>&1', $output, $code);
            test_assert_same(0, $code, "$shell: " . implode("\n", $output));
        }
        test_assert_true(is_executable(config_root() . '/install.sh'));
    },

    'it clones, links peirce and adds the bin directory to the PATH of bash, once' => static function () use ($install, $home): void {
        $dir = $home();
        $first = $install($dir);
        test_assert_same(0, $first['code'], $first['stderr']);
        test_assert_true(is_dir("$dir/.peirce/.git"), 'cloned');
        test_assert_same("$dir/.peirce/peirce", readlink("$dir/.local/bin/peirce"));
        test_assert_contains("export PATH=\"$dir/.local/bin:\$PATH\"", (string) file_get_contents("$dir/.bashrc"));
        test_assert_contains('Peirce ' . trim((string) file_get_contents(config_root() . '/VERSION')) . ' is installed', $first['stdout']);

        $again = $install($dir);
        test_assert_same(0, $again['code'], $again['stderr']);
        test_assert_contains("Updating $dir/.peirce", $again['stdout']);
        test_assert_same(1, substr_count((string) file_get_contents("$dir/.bashrc"), '.local/bin'), 'the line is added once');
    },

    'zsh, fish and other shells get the line in their own file; nothing when the PATH has it already' => static function () use ($install, $home): void {
        foreach (['/usr/bin/zsh' => ['.zshrc', 'export PATH='], '/usr/bin/fish' => ['.config/fish/config.fish', 'fish_add_path '], '/bin/ksh' => ['.profile', 'export PATH=']] as $shell => [$file, $line]) {
            $dir = $home();
            $result = $install($dir, ['SHELL' => $shell]);
            test_assert_same(0, $result['code'], $result['stderr']);
            test_assert_contains($line . "\"$dir/.local/bin", (string) @file_get_contents("$dir/$file"), $shell);
        }
        $dir = $home();
        mkdir("$dir/.local/bin", 0700, true);
        $result = $install($dir, ['PATH' => "$dir/.local/bin:" . getenv('PATH')]);
        test_assert_same(0, $result['code'], $result['stderr']);
        test_assert_true(!file_exists("$dir/.bashrc"), 'no startup file touched');
    },

    'it refuses a PEIRCE_HOME that is not a clone, and other places can be chosen' => static function () use ($install, $home): void {
        $dir = $home();
        mkdir("$dir/.peirce");
        $refused = $install($dir);
        test_assert_same(1, $refused['code']);
        test_assert_contains('is not a clone of Peirce', $refused['stderr']);

        $result = $install($dir, ['PEIRCE_HOME' => "$dir/tools/peirce", 'PEIRCE_BIN' => "$dir/bin"]);
        test_assert_same(0, $result['code'], $result['stderr']);
        test_assert_same("$dir/tools/peirce/peirce", readlink("$dir/bin/peirce"));
    },
];
