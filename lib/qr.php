<?php

declare(strict_types=1);

/*
 * QR codes as SVG (ISO/IEC 18004), drawn on the server: no JavaScript, no image library, no external service.
 * Byte mode, error correction level M, versions 1 to 10 (up to 213 bytes): enough for links and otpauth:// URIs.
 */

/**
 * Error correction blocks of level M by version: list of [codewords in the block, data codewords in the block].
 *
 * @var array<int, list<array{int, int}>>
 */
const QR_BLOCKS = [
    1 => [[26, 16]],
    2 => [[44, 28]],
    3 => [[70, 44]],
    4 => [[50, 32], [50, 32]],
    5 => [[67, 43], [67, 43]],
    6 => [[43, 27], [43, 27], [43, 27], [43, 27]],
    7 => [[49, 31], [49, 31], [49, 31], [49, 31]],
    8 => [[60, 38], [60, 38], [61, 39], [61, 39]],
    9 => [[58, 36], [58, 36], [58, 36], [59, 37], [59, 37]],
    10 => [[69, 43], [69, 43], [69, 43], [69, 43], [70, 44]],
];

/**
 * Centres of the alignment patterns by version, on both axes.
 *
 * @var array<int, list<int>>
 */
const QR_ALIGNMENT = [
    1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
    6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
];

/**
 * SVG of the QR code of $data: dark modules as one path, a quiet zone of 4 modules, scalable (no width or height:
 * size it with CSS). $label is its accessible name, e.g. what the code contains in words.
 */
function qr_svg(string $data, string $label): string
{
    $matrix = qr_matrix($data);
    $size = count($matrix) + 8;
    $path = '';
    foreach ($matrix as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
            }
        }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" role="img" aria-label="'
        . e($label) . '" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/>'
        . '<path fill="#000" d="' . $path . '"/></svg>';
}

/**
 * The modules of the QR code of $data, row by row (true is dark), without the quiet zone.
 * The smallest version that fits is used; $mask (0-7) forces a mask, otherwise the one with the lowest penalty wins.
 * Throws if $data is longer than version 10 holds.
 *
 * @return list<list<bool>>
 */
function qr_matrix(string $data, ?int $mask = null): array
{
    $version = qr_version(strlen($data));
    [$base, $reserved] = qr_function_patterns($version);
    $modules = qr_place($base, $reserved, qr_codewords($data, $version));
    $candidates = array_map(
        static fn(int $m): array => qr_format(qr_apply_mask($modules, $reserved, $m), $m, $version),
        $mask === null ? range(0, 7) : [$mask],
    );
    if (count($candidates) === 1) {
        return $candidates[0];
    }
    $penalties = array_map(qr_penalty(...), $candidates);
    return $candidates[array_search(min($penalties), $penalties, true)];
}

/** The smallest version whose level M holds $length bytes in byte mode. */
function qr_version(int $length): int
{
    foreach (QR_BLOCKS as $version => $blocks) {
        $bits = 8 * array_sum(array_column($blocks, 1)) - 4 - ($version < 10 ? 8 : 16);
        if ($length * 8 <= $bits) {
            return $version;
        }
    }
    throw new LengthException("Too long for a QR code up to version 10: $length bytes");
}

/**
 * The codewords to place: data in byte mode with terminator and padding, split into blocks, each with its
 * Reed-Solomon error correction, then interleaved.
 *
 * @return list<int>
 */
function qr_codewords(string $data, int $version): array
{
    $blocks = QR_BLOCKS[$version];
    $capacity = array_sum(array_column($blocks, 1));
    $bits = '0100' . str_pad(decbin(strlen($data)), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
    foreach (str_split($data) as $char) {
        $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
    }
    $bits .= str_repeat('0', min(4, $capacity * 8 - strlen($bits)));
    $bits = str_pad($bits, (int) ceil(strlen($bits) / 8) * 8, '0');
    $bytes = array_map(static fn(string $byte): int => (int) bindec($byte), str_split($bits, 8));
    for ($i = 0; count($bytes) < $capacity; $i++) {
        $bytes[] = $i % 2 === 0 ? 0xEC : 0x11;
    }

    $data = [];
    $ecc = [];
    $offset = 0;
    foreach ($blocks as [$total, $count]) {
        $block = array_slice($bytes, $offset, $count);
        $offset += $count;
        $data[] = $block;
        $ecc[] = qr_reed_solomon($block, $total - $count);
    }
    $interleave = static function (array $lists): array {
        $out = [];
        for ($i = 0, $max = max(array_map(count(...), $lists)); $i < $max; $i++) {
            foreach ($lists as $list) {
                if (isset($list[$i])) {
                    $out[] = $list[$i];
                }
            }
        }
        return $out;
    };
    return [...$interleave($data), ...$interleave($ecc)];
}

/**
 * The $degree error correction codewords of $data: the remainder of its division by the generator polynomial,
 * in GF(256) with the polynomial 0x11D.
 *
 * @param list<int> $data
 * @return list<int>
 */
function qr_reed_solomon(array $data, int $degree): array
{
    static $exp = [], $log = [];
    if ($exp === []) {
        for ($i = 0, $x = 1; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
    }
    $multiply = static fn(int $a, int $b): int => $a === 0 || $b === 0 ? 0 : $exp[($log[$a] + $log[$b]) % 255];

    $generator = [1];
    for ($i = 0; $i < $degree; $i++) {
        $next = array_fill(0, count($generator) + 1, 0);
        foreach ($generator as $j => $coefficient) {
            $next[$j] ^= $coefficient;
            $next[$j + 1] ^= $multiply($coefficient, $exp[$i]);
        }
        $generator = $next;
    }

    $remainder = array_fill(0, $degree, 0);
    foreach ($data as $byte) {
        $factor = $byte ^ array_shift($remainder);
        $remainder[] = 0;
        for ($j = 0; $j < $degree; $j++) {
            $remainder[$j] ^= $multiply($generator[$j + 1], $factor);
        }
    }
    return $remainder;
}

/**
 * The function patterns of $version: finders with their separators, timing, alignment, the dark module, and the
 * areas reserved for format and version information. Returns the modules and which of them are reserved.
 *
 * @return array{list<list<bool>>, list<list<bool>>}
 */
function qr_function_patterns(int $version): array
{
    $size = 17 + 4 * $version;
    $modules = array_fill(0, $size, array_fill(0, $size, false));
    $reserved = $modules;
    $set = static function (int $x, int $y, bool $dark) use (&$modules, &$reserved): void {
        $modules[$y][$x] = $dark;
        $reserved[$y][$x] = true;
    };

    foreach ([[0, 0], [$size - 7, 0], [0, $size - 7]] as [$fx, $fy]) {
        for ($dy = -1; $dy <= 7; $dy++) {
            for ($dx = -1; $dx <= 7; $dx++) {
                [$x, $y] = [$fx + $dx, $fy + $dy];
                if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) {
                    continue;
                }
                $ring = max(abs($dx - 3), abs($dy - 3));
                $set($x, $y, $ring !== 2 && $ring !== 4);
            }
        }
    }
    for ($i = 8; $i < $size - 8; $i++) {
        $set($i, 6, $i % 2 === 0);
        $set(6, $i, $i % 2 === 0);
    }
    $centres = QR_ALIGNMENT[$version];
    $last = count($centres) - 1;
    foreach ($centres as $i => $cy) {
        foreach ($centres as $j => $cx) {
            if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                continue; // on a finder
            }
            for ($dy = -2; $dy <= 2; $dy++) {
                for ($dx = -2; $dx <= 2; $dx++) {
                    $set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                }
            }
        }
    }
    for ($i = 0; $i <= 8; $i++) {
        foreach ([[8, $i], [$i, 8]] as [$x, $y]) {
            if (!$reserved[$y][$x]) {
                $set($x, $y, false);
            }
        }
    }
    for ($i = 0; $i < 8; $i++) {
        $set($size - 1 - $i, 8, false);
        $set(8, $size - 1 - $i, false);
    }
    $set(8, $size - 8, true); // the dark module
    if ($version >= 7) {
        for ($i = 0; $i < 18; $i++) {
            $set(intdiv($i, 3), $size - 11 + $i % 3, false);
            $set($size - 11 + $i % 3, intdiv($i, 3), false);
        }
    }
    return [$modules, $reserved];
}

/**
 * The codewords placed in the free modules: two columns at a time from the bottom right, up and down in turn,
 * skipping the vertical timing column. Leftover modules stay light.
 *
 * @param list<list<bool>> $modules
 * @param list<list<bool>> $reserved
 * @param list<int> $codewords
 * @return list<list<bool>>
 */
function qr_place(array $modules, array $reserved, array $codewords): array
{
    $size = count($modules);
    $bits = implode('', array_map(static fn(int $c): string => str_pad(decbin($c), 8, '0', STR_PAD_LEFT), $codewords));
    $index = 0;
    $upward = true;
    for ($right = $size - 1; $right >= 1; $right -= 2) {
        if ($right === 6) {
            $right = 5;
        }
        for ($i = 0; $i < $size; $i++) {
            $y = $upward ? $size - 1 - $i : $i;
            foreach ([$right, $right - 1] as $x) {
                if (!$reserved[$y][$x]) {
                    $modules[$y][$x] = ($bits[$index] ?? '0') === '1';
                    $index++;
                }
            }
        }
        $upward = !$upward;
    }
    return $modules;
}

/**
 * The data modules flipped by mask $mask; function patterns stay as they are.
 *
 * @param list<list<bool>> $modules
 * @param list<list<bool>> $reserved
 * @return list<list<bool>>
 */
function qr_apply_mask(array $modules, array $reserved, int $mask): array
{
    $flip = match ($mask) {
        0 => static fn(int $x, int $y): bool => ($x + $y) % 2 === 0,
        1 => static fn(int $x, int $y): bool => $y % 2 === 0,
        2 => static fn(int $x, int $y): bool => $x % 3 === 0,
        3 => static fn(int $x, int $y): bool => ($x + $y) % 3 === 0,
        4 => static fn(int $x, int $y): bool => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
        5 => static fn(int $x, int $y): bool => ($x * $y) % 2 + ($x * $y) % 3 === 0,
        6 => static fn(int $x, int $y): bool => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
        7 => static fn(int $x, int $y): bool => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
        default => throw new InvalidArgumentException("No such mask: $mask"),
    };
    foreach ($modules as $y => $row) {
        foreach ($row as $x => $dark) {
            if (!$reserved[$y][$x] && $flip($x, $y)) {
                $modules[$y][$x] = !$dark;
            }
        }
    }
    return $modules;
}

/**
 * The format information (level M and $mask, BCH-coded) and, from version 7, the version information,
 * written in their reserved areas.
 *
 * @param list<list<bool>> $modules
 * @return list<list<bool>>
 */
function qr_format(array $modules, int $mask, int $version): array
{
    $size = count($modules);
    $remainder = $mask; // level M is 00
    for ($i = 0; $i < 10; $i++) {
        $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
    }
    $format = (($mask << 10) | $remainder) ^ 0x5412;
    $bit = static fn(int $value, int $i): bool => (($value >> $i) & 1) === 1;
    for ($i = 0; $i < 15; $i++) {
        // Around the top-left finder: down column 8, then left along row 8.
        [$x, $y] = match (true) {
            $i < 6 => [8, $i],
            $i < 8 => [8, $i + 1],
            $i === 8 => [7, 8],
            default => [14 - $i, 8],
        };
        $modules[$y][$x] = $bit($format, $i);
        // The copy: right to left along row 8 under the top-right finder, then down column 8 by the bottom-left one.
        [$x, $y] = $i < 8 ? [$size - 1 - $i, 8] : [8, $size - 15 + $i];
        $modules[$y][$x] = $bit($format, $i);
    }
    if ($version >= 7) {
        $remainder = $version;
        for ($i = 0; $i < 12; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
        }
        $info = ($version << 12) | $remainder;
        for ($i = 0; $i < 18; $i++) {
            $modules[$size - 11 + $i % 3][intdiv($i, 3)] = $bit($info, $i);
            $modules[intdiv($i, 3)][$size - 11 + $i % 3] = $bit($info, $i);
        }
    }
    return $modules;
}

/**
 * The penalty of a finished symbol (the four rules of the standard): the mask with the lowest one is used.
 *
 * @param list<list<bool>> $modules
 */
function qr_penalty(array $modules): int
{
    $size = count($modules);
    $columns = array_map(null, ...$modules);
    $lines = [...$modules, ...array_map(array_values(...), $columns)];
    $penalty = 0;
    foreach ($lines as $line) {
        $text = implode('', array_map(static fn(bool $d): string => $d ? '1' : '0', $line));
        preg_match_all('/0{5,}|1{5,}/', $text, $runs);
        foreach ($runs[0] as $run) {
            $penalty += strlen($run) - 2;
        }
        $penalty += 40 * (preg_match_all('/(?=00001011101|10111010000)/', $text));
    }
    for ($y = 0; $y < $size - 1; $y++) {
        for ($x = 0; $x < $size - 1; $x++) {
            $dark = $modules[$y][$x];
            if ($modules[$y][$x + 1] === $dark && $modules[$y + 1][$x] === $dark && $modules[$y + 1][$x + 1] === $dark) {
                $penalty += 3;
            }
        }
    }
    $darkCount = array_sum(array_map(static fn(array $row): int => count(array_filter($row)), $modules));
    return $penalty + 10 * intdiv(abs($darkCount * 20 - $size * $size * 10), $size * $size);
}
