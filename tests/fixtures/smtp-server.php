<?php

declare(strict_types=1);

/*
 * Fake SMTP server for tests/lib/mail_test.php: frankenphp php-cli smtp-server.php <port> <transcript file> [mode]
 * It prints "ready" once it listens, serves one connection on 127.0.0.1 and appends every line it receives to the transcript.
 * Modes: "ok" (default) accepts everything; "reject-rcpt" refuses the recipient.
 * It never offers STARTTLS, so it also shows that the client refuses to go on in clear text when TLS is required.
 * Credentials accepted by AUTH PLAIN: user "ada", password "p@ss:word".
 */

[, $port, $transcript] = $argv;
$mode = $argv[3] ?? 'ok';

$server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $error);
if ($server === false) {
    fwrite(STDERR, "cannot listen: $error\n");
    exit(1);
}
fwrite(STDOUT, "ready\n"); // the test waits for this line: probing the port would use up the only connection
$client = stream_socket_accept($server, 10);
if ($client === false) {
    exit(1);
}
$log = static fn(string $line): int|false => file_put_contents($transcript, $line . "\n", FILE_APPEND);
$reply = static fn(string $text): int|false => fwrite($client, $text . "\r\n");

$reply('220 fake.test ESMTP');
$inData = false;
while (($line = fgets($client)) !== false) {
    $line = rtrim($line, "\r\n");
    $log($line);
    if ($inData) {
        if ($line === '.') {
            $inData = false;
            $reply('250 queued');
        }
        continue;
    }
    $verb = strtoupper(strtok($line, ' :'));
    match ($verb) {
        'EHLO' => $reply("250-fake.test\r\n250-AUTH PLAIN\r\n250 8BITMIME"),
        'AUTH' => $reply(base64_decode(substr($line, 11)) === "\0ada\0p@ss:word" ? '235 ok' : '535 bad credentials'),
        'MAIL' => $reply('250 ok'),
        'RCPT' => $reply($mode === 'reject-rcpt' ? '550 no such user' : '250 ok'),
        'DATA' => $reply('354 go on'),
        'QUIT' => $reply('221 bye'),
        default => $reply('502 unknown'),
    };
    if ($verb === 'DATA') {
        $inData = true;
    }
    if ($verb === 'QUIT') {
        break;
    }
}
fclose($client);
