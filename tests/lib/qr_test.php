<?php

declare(strict_types=1);

/*
 * The reference matrices in tests/fixtures/qr/ were made by the Python qrcode library (level M, byte mode, the same
 * mask), so these tests check the encoder against an independent implementation, version information included.
 */

/** The fixture as rows of booleans. */
$fixture = static fn(string $name): array => array_map(
    static fn(string $row): array => array_map(static fn(string $c): bool => $c === '1', str_split($row)),
    explode("\n", trim((string) file_get_contents(config_root() . "/tests/fixtures/qr/$name.txt"))),
);

return [
    'qr_matrix matches an independent encoder, version 2' => static function () use ($fixture): void {
        test_assert_same($fixture('hello'), qr_matrix('https://example.com/', 0));
    },

    'qr_matrix matches an independent encoder for an otpauth URI, version 6' => static function () use ($fixture): void {
        test_assert_same(
            $fixture('otpauth'),
            qr_matrix('otpauth://totp/My%20Blog:ada%40example.com?secret=JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP&issuer=My%20Blog', 5),
        );
    },

    'qr_matrix matches an independent encoder from version 7, with the version information' => static function () use ($fixture): void {
        $data = 'otpauth://totp/The%20Pragmaticist%20Journal:someone.with.a.long.name%40example.org'
            . '?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=The%20Pragmaticist%20Journal';
        $expected = $fixture('long');
        test_assert_true(count($expected) >= 45, 'version 7 or more');
        test_assert_same($expected, qr_matrix($data, 2));
    },

    'qr_version picks the smallest version that fits, and refuses more than version 10 holds' => static function (): void {
        test_assert_same(1, qr_version(14));
        test_assert_same(2, qr_version(15));
        test_assert_same(10, qr_version(213));
        test_assert_throws(LengthException::class, static fn() => qr_version(214));
    },

    'without a mask the symbol is still one of the eight, the one with the lowest penalty' => static function (): void {
        $all = array_map(static fn(int $m): array => qr_matrix('https://example.com/', $m), range(0, 7));
        $chosen = qr_matrix('https://example.com/');
        test_assert_true(in_array($chosen, $all, true));
        test_assert_same(min(array_map(qr_penalty(...), $all)), qr_penalty($chosen));
    },

    'qr_svg draws the dark modules with a quiet zone and an accessible name' => static function (): void {
        $svg = qr_svg('https://example.com/', 'Link to <example>');
        $size = count(qr_matrix('https://example.com/')) + 8;
        test_assert_contains("viewBox=\"0 0 $size $size\"", $svg);
        test_assert_contains('role="img" aria-label="Link to &lt;example&gt;"', $svg);
        test_assert_contains('M4 4h1v1h-1z', $svg, 'the top-left finder starts at the quiet zone');
        test_assert_true(!str_contains($svg, '<script'), 'only shapes');
    },
];
