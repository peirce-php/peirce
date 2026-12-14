<?php

declare(strict_types=1);

/**
 * Starts the fake SMTP server (tests/fixtures/smtp-server.php) and returns its port, transcript file and process.
 *
 * @return array{port: int, transcript: string, process: resource}
 */
$smtpServer = static function (string $mode = 'ok'): array {
    $port = test_free_port();
    $transcript = tempnam(sys_get_temp_dir(), 'peirce-test-smtp-');
    $process = proc_open(
        [PHP_BINARY, 'php-cli', config_root() . '/tests/fixtures/smtp-server.php', (string) $port, $transcript, $mode],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    stream_set_timeout($pipes[1], 10);
    if (fgets($pipes[1]) !== "ready\n") {
        throw new RuntimeException('The fake SMTP server did not start');
    }
    fclose($pipes[1]);
    return ['port' => $port, 'transcript' => $transcript, 'process' => $process];
};

/** Waits for the fake server to end and returns what it received. */
$transcript = static function (array $server): string {
    proc_close($server['process']);
    $received = (string) file_get_contents($server['transcript']);
    unlink($server['transcript']);
    return $received;
};

$config = static fn(int $port, array $overrides = []): array => [
    'transport' => 'smtp', 'tls' => 'none', 'host' => '127.0.0.1', 'port' => $port, 'user' => null, 'password' => null,
    ...$overrides,
];

return [
    'mail_config parses the three transports' => static function (): void {
        test_assert_same(
            ['transport' => 'smtp', 'tls' => 'starttls', 'host' => 'mail.example.com', 'port' => 587, 'user' => 'us@er', 'password' => 'p:ss'],
            mail_config('smtp://us%40er:p%3Ass@mail.example.com'),
        );
        test_assert_same(['implicit', 465], array_values(array_intersect_key(mail_config('smtps://mail.example.com'), ['tls' => 0, 'port' => 0])));
        test_assert_same('log', mail_config('log://')['transport']);
    },

    'only loopback hosts are reached without TLS' => static function (): void {
        foreach (['localhost', '127.0.0.1', '127.1.2.3', '[::1]'] as $host) {
            test_assert_same('none', mail_config("smtp://$host:1025")['tls'], $host);
        }
        foreach (['mail.example.com', '10.0.0.1', '[2001:db8::1]', 'localhost.example.com'] as $host) {
            test_assert_same('starttls', mail_config("smtp://$host:587")['tls'], $host);
        }
    },

    'mail_config rejects other schemes' => static function (): void {
        foreach (['', 'http://mail.example.com', 'smtp://', 'sendmail://x'] as $bad) {
            test_assert_throws(UnexpectedValueException::class, static fn() => mail_config($bad), test_export($bad));
        }
    },

    'addresses with line breaks or invalid are refused (header injection)' => static function (): void {
        test_assert_same('ada@example.com', mail_address('ada@example.com'));
        foreach (["ada@example.com\r\nBcc: eve@example.com", 'ada', 'ada@example.com>'] as $bad) {
            test_assert_throws(InvalidArgumentException::class, static fn() => mail_address($bad), test_export($bad));
        }
        test_assert_throws(InvalidArgumentException::class, static fn() => mail_message('a@example.com', 'Site', 'b@example.com', "Hi\r\nBcc: eve@example.com", 'x', null, 0));
    },

    'a text-only message has the expected headers and a base64 body' => static function (): void {
        $message = mail_message('noreply@example.com', 'My Blog', 'ada@example.com', 'Reset your password', "Hello Ada,\n.\nbye", null, 1_800_000_000);
        [$head, $body] = explode("\r\n\r\n", $message, 2);
        test_assert_contains('From: My Blog <noreply@example.com>', $head);
        test_assert_contains('To: <ada@example.com>', $head);
        test_assert_contains('Subject: Reset your password', $head);
        test_assert_contains('Date: ' . date(DATE_RFC2822, 1_800_000_000), $head);
        test_assert_true(preg_match('/^Message-ID: <[0-9a-f]{32}@example\.com>\r$/m', $head) === 1, $head);
        test_assert_contains('Content-Type: text/plain; charset=UTF-8', $head);
        test_assert_same("Hello Ada,\n.\nbye", base64_decode($body));
        test_assert_true(!preg_match("/(?<!\r)\n/", $message), 'CRLF line endings only');
    },

    'non-ASCII subjects are encoded' => static function (): void {
        $message = mail_message('noreply@example.com', 'Café', 'ada@example.com', 'Réinitialisez votre mot de passe', 'x', null, 0);
        test_assert_contains('Subject: =?UTF-8?B?', $message);
        test_assert_contains('From: =?UTF-8?B?' . base64_encode('Café') . '?= <noreply@example.com>', $message);
    },

    'with HTML the message is multipart/alternative, text first' => static function (): void {
        $message = mail_message('noreply@example.com', 'Site', 'ada@example.com', 'Hi', 'plain', '<p>rich</p>', 0);
        preg_match('/boundary="([^"]+)"/', $message, $match);
        $parts = explode('--' . $match[1], $message);
        test_assert_same(4, count($parts), 'preamble, text, html, end');
        test_assert_contains('text/plain', $parts[1]);
        test_assert_contains('text/html', $parts[2]);
        test_assert_same('<p>rich</p>', base64_decode(explode("\r\n\r\n", $parts[2], 2)[1]));
        test_assert_same("--\r\n", $parts[3]);
    },

    'the HTML layout wraps the fragment and escapes the subject' => static function (): void {
        $page = view_render(config_root() . '/views/_email.php', ['subject' => '<Reset>', 'content' => '<p>Hi</p>']);
        test_assert_contains('<title>&lt;Reset&gt;</title>', $page);
        test_assert_contains('<p>Hi</p>', $page);
    },

    'mail_smtp_send speaks SMTP: auth, envelope, dot-stuffed data' => static function () use ($smtpServer, $transcript, $config): void {
        $server = $smtpServer();
        $message = mail_message('noreply@example.com', 'Site', 'ada@example.com', 'Hi', "line\n.starts with a dot", null, 0);
        mail_smtp_send($config($server['port'], ['user' => 'ada', 'password' => 'p@ss:word']), 'noreply@example.com', 'ada@example.com', $message);
        $received = $transcript($server);
        test_assert_contains("EHLO example.com\nAUTH PLAIN ", $received);
        test_assert_contains("MAIL FROM:<noreply@example.com>\nRCPT TO:<ada@example.com>\nDATA\n", $received);
        test_assert_contains("Subject: Hi\n", $received);
        test_assert_contains("\n.\nQUIT\n", $received);
    },

    'a refused step throws with the server reply, never the credentials' => static function () use ($smtpServer, $transcript, $config): void {
        $server = $smtpServer();
        $e = test_assert_throws(RuntimeException::class, static fn() => mail_smtp_send(
            $config($server['port'], ['user' => 'ada', 'password' => 'wrong-secret']),
            'noreply@example.com', 'ada@example.com', 'x',
        ));
        $transcript($server);
        test_assert_same('The mail server refused AUTH PLAIN: 535 bad credentials', $e->getMessage());
    },

    'a refused recipient throws' => static function () use ($smtpServer, $transcript, $config): void {
        $server = $smtpServer('reject-rcpt');
        $e = test_assert_throws(RuntimeException::class, static fn() => mail_smtp_send(
            $config($server['port']), 'noreply@example.com', 'nobody@example.com', 'x',
        ));
        $transcript($server);
        test_assert_same('The mail server refused RCPT: 550 no such user', $e->getMessage());
    },

    'without STARTTLS on a remote server nothing is sent in clear text' => static function () use ($smtpServer, $transcript, $config): void {
        $server = $smtpServer();
        $e = test_assert_throws(RuntimeException::class, static fn() => mail_smtp_send(
            $config($server['port'], ['tls' => 'starttls', 'user' => 'ada', 'password' => 'p@ss:word']),
            'noreply@example.com', 'ada@example.com', 'x',
        ));
        $received = $transcript($server);
        test_assert_contains('does not offer STARTTLS', $e->getMessage());
        test_assert_true(!str_contains($received, 'AUTH'), 'credentials never sent');
        test_assert_true(!str_contains($received, 'MAIL FROM'), 'nothing sent');
    },

    'mail_send with log:// writes to the log and sends nothing' => static function (): void {
        $run = test_php(
            'require "bootstrap.php"; mail_send("ada@example.com", "Reset your password", "Open the link", "<p>Open</p>");',
            ['MAIL_URL' => 'log://', 'MAIL_FROM' => 'noreply@example.com'],
        );
        test_assert_same(0, $run['code'], $run['stderr']);
        test_assert_contains('"msg":"Mail not sent (MAIL_URL=log://)"', $run['stderr']);
        test_assert_contains('"subject":"Reset your password"', $run['stderr']);
        test_assert_true(!str_contains($run['stderr'], 'Open the link'), 'outside development the text, with its links, stays out of the log');
        $dev = test_php(
            'require "bootstrap.php"; mail_send("ada@example.com", "Reset your password", "Open the link", "<p>Open</p>");',
            ['MAIL_URL' => 'log://', 'MAIL_FROM' => 'noreply@example.com', 'APP_ENV' => 'development'],
        );
        test_assert_contains('"text":"Open the link"', $dev['stderr'], 'in development it is how you follow the links');
    },

    'mail_send without configuration throws' => static function (): void {
        $run = test_php('require "bootstrap.php"; mail_send("ada@example.com", "Hi", "x");', ['MAIL_URL' => '', 'MAIL_FROM' => '']);
        test_assert_same(1, $run['code']);
        test_assert_contains('Missing environment variable: MAIL_URL', $run['stderr']);
    },
];
