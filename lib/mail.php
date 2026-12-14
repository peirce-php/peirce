<?php

declare(strict_types=1);

/*
 * Sending email (D26): our own SMTP client on PHP streams, configured by MAIL_URL (a backing service, 12-factor).
 *
 *   smtp://user:password@host:587    STARTTLS, required unless the host is a loopback address (Mailpit in development)
 *   smtps://user:password@host:465   TLS from the start
 *   log://                           nothing is sent: the message goes to the log (development and CI only)
 *
 * Certificates are always verified. The sender is MAIL_FROM, with APP_NAME as display name.
 */

/**
 * Sends an email. $text is required; $html, if given, is a fragment wrapped in views/_email.php.
 * Both are usually made with view_render(). Throws if the server refuses the message.
 */
function mail_send(string $to, string $subject, string $text, ?string $html = null): void
{
    $config = mail_config(config_get('MAIL_URL'));
    $from = config_get('MAIL_FROM');
    $htmlPage = $html === null ? null : view_render(config_root() . '/views/_email.php', ['subject' => $subject, 'content' => $html]);
    $message = mail_message($from, view_site_name(), $to, $subject, $text, $htmlPage, time());

    if ($config['transport'] === 'log') {
        // The text may hold a link with a token (a password reset): only development logs it (ASVS 16.2.5).
        log_info('Mail not sent (MAIL_URL=log://)', ['to' => $to, 'subject' => $subject]
            + (config_is_development() ? ['text' => $text] : []));
        return;
    }
    mail_smtp_send($config, $from, $to, $message);
}

/**
 * Parses MAIL_URL.
 *
 * @return array{transport: 'smtp'|'log', tls: 'implicit'|'starttls'|'none', host: string, port: int, user: ?string, password: ?string}
 */
function mail_config(string $url): array
{
    if ($url === 'log://') {
        return ['transport' => 'log', 'tls' => 'none', 'host' => '', 'port' => 0, 'user' => null, 'password' => null];
    }
    $parts = parse_url($url);
    $scheme = is_array($parts) ? ($parts['scheme'] ?? '') : '';
    if (!in_array($scheme, ['smtp', 'smtps'], true) || !isset($parts['host'])) {
        throw new UnexpectedValueException('MAIL_URL must be smtp://…, smtps://… or log://');
    }
    $host = trim($parts['host'], '[]');
    return [
        'transport' => 'smtp',
        'tls' => match (true) {
            $scheme === 'smtps' => 'implicit',
            mail_is_loopback($host) => 'none',
            default => 'starttls',
        },
        'host' => $host,
        'port' => $parts['port'] ?? ($scheme === 'smtps' ? 465 : 587),
        'user' => isset($parts['user']) ? rawurldecode($parts['user']) : null,
        'password' => isset($parts['pass']) ? rawurldecode($parts['pass']) : null,
    ];
}

/** true for localhost and loopback addresses: the only hosts reached without TLS, since nothing leaves the machine. */
function mail_is_loopback(string $host): bool
{
    if ($host === 'localhost') {
        return true;
    }
    $binary = filter_var($host, FILTER_VALIDATE_IP) === false ? false : inet_pton($host);
    return $binary !== false && (
        (strlen($binary) === 4 && $binary[0] === "\x7F")
        || $binary === str_repeat("\0", 15) . "\x01"
    );
}

/**
 * An email address that can go in a header: valid, no line breaks (header injection).
 */
function mail_address(string $address): string
{
    if (strlen($address) > 254 || filter_var($address, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n]/', $address) === 1) {
        throw new InvalidArgumentException('Not a valid email address: ' . json_encode($address));
    }
    return $address;
}

/**
 * The whole message (RFC 5322 + MIME), with CRLF line endings: a text part and, if given, an HTML alternative.
 * Bodies are base64, so any UTF-8 text travels safely and no line is too long.
 */
function mail_message(string $from, string $fromName, string $to, string $subject, string $text, ?string $html, int $now): string
{
    if (preg_match('/[\r\n]/', $subject . $fromName) === 1) {
        throw new InvalidArgumentException('Line breaks are not allowed in the subject or the sender name');
    }
    $from = mail_address($from);
    $to = mail_address($to);
    $encode = static fn(string $value): string => mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n");
    $body = static fn(string $type, string $content): string =>
        "Content-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
        . chunk_split(base64_encode($content), 76, "\r\n");

    $headers = [
        'Date: ' . date(DATE_RFC2822, $now),
        'From: ' . $encode($fromName) . " <$from>",
        "To: <$to>",
        'Subject: ' . $encode($subject),
        'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . substr(strrchr($from, '@'), 1) . '>',
        'MIME-Version: 1.0',
    ];
    if ($html === null) {
        return implode("\r\n", $headers) . "\r\n" . $body('text/plain', $text);
    }
    $boundary = 'peirce-' . bin2hex(random_bytes(12));
    return implode("\r\n", $headers) . "\r\n"
        . "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n"
        . "--$boundary\r\n" . $body('text/plain', $text)
        . "--$boundary\r\n" . $body('text/html', $html)
        . "--$boundary--\r\n";
}

/**
 * Delivers a message over SMTP. Every step that the server refuses throws RuntimeException with the server's reply
 * (never the credentials).
 *
 * @param array{transport: 'smtp'|'log', tls: 'implicit'|'starttls'|'none', host: string, port: int, user: ?string, password: ?string} $config
 */
function mail_smtp_send(array $config, string $from, string $to, string $message): void
{
    $context = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $config['host'],
        'SNI_enabled' => true,
    ]]);
    $host = str_contains($config['host'], ':') ? '[' . $config['host'] . ']' : $config['host'];
    $remote = ($config['tls'] === 'implicit' ? 'tls://' : 'tcp://') . $host . ':' . $config['port'];
    $socket = stream_socket_client($remote, $errno, $error, 10, STREAM_CLIENT_CONNECT, $context);
    if ($socket === false) {
        throw new RuntimeException("Cannot connect to the mail server $remote: $error");
    }
    stream_set_timeout($socket, 30);
    try {
        $domain = substr(strrchr(mail_address($from), '@'), 1);
        mail_smtp_command($socket, null, [220]);
        $features = mail_smtp_command($socket, "EHLO $domain", [250]);
        if ($config['tls'] === 'starttls') {
            if (!in_array('STARTTLS', array_map(strtoupper(...), $features), true)) {
                throw new RuntimeException('The mail server does not offer STARTTLS: refusing to send in clear text');
            }
            mail_smtp_command($socket, 'STARTTLS', [220]);
            if (stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                throw new RuntimeException('TLS negotiation with the mail server failed');
            }
            mail_smtp_command($socket, "EHLO $domain", [250]);
        }
        if ($config['user'] !== null) {
            $credentials = base64_encode("\0" . $config['user'] . "\0" . ($config['password'] ?? ''));
            mail_smtp_command($socket, "AUTH PLAIN $credentials", [235], 'AUTH PLAIN');
        }
        mail_smtp_command($socket, 'MAIL FROM:<' . $from . '>', [250]);
        mail_smtp_command($socket, 'RCPT TO:<' . mail_address($to) . '>', [250, 251]);
        mail_smtp_command($socket, 'DATA', [354]);
        // Dot-stuffing (RFC 5321): a line that starts with "." gets another one, then "." alone ends the data.
        mail_smtp_command($socket, preg_replace('/^\./m', '..', rtrim($message, "\r\n")) . "\r\n.", [250], 'the message');
        mail_smtp_command($socket, 'QUIT', [221]);
    } finally {
        fclose($socket);
    }
}

/**
 * Sends a command (null: only reads the greeting) and reads the reply, which may span several lines.
 * Returns the text of the reply lines; throws if the code is not one of $expected.
 * $shown replaces the command in error messages, so credentials never reach a log.
 *
 * @param resource $socket
 * @param list<int> $expected
 * @return list<string>
 */
function mail_smtp_command($socket, ?string $command, array $expected, ?string $shown = null): array
{
    if ($command !== null) {
        fwrite($socket, $command . "\r\n");
    }
    $lines = [];
    do {
        $line = fgets($socket, 4096);
        if ($line === false) {
            throw new RuntimeException('The mail server closed the connection or timed out after ' . ($shown ?? mail_smtp_label($command)));
        }
        $code = (int) substr($line, 0, 3);
        $lines[] = rtrim(substr($line, 4), "\r\n");
    } while (($line[3] ?? ' ') === '-');

    if (!in_array($code, $expected, true)) {
        throw new RuntimeException('The mail server refused ' . ($shown ?? mail_smtp_label($command)) . ": $code " . implode(' ', $lines));
    }
    return $lines;
}

/** A short name for a command in error messages: its verb, never its data. */
function mail_smtp_label(?string $command): string
{
    return $command === null ? 'the connection' : strtok($command, " :\r\n");
}
