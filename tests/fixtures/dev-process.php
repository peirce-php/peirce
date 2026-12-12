<?php

declare(strict_types=1);

/*
 * Fake process for the `peirce dev` tests: frankenphp php-cli dev-process.php <pid file> <mode>
 * It writes its pid, prints a line with the MAIL_URL it received, then waits ("wait", until a signal)
 * or exits with code 3 ("exit").
 */

[, $pidFile, $mode] = $argv;
file_put_contents($pidFile, (string) getmypid());
fwrite(STDOUT, 'started, MAIL_URL=' . getenv('MAIL_URL') . "\n");
fwrite(STDERR, "a line on stderr\n");
if ($mode === 'exit') {
    exit(3);
}
while (true) {
    sleep(1);
}
