<?php

declare(strict_types=1);

namespace App\Support\FundsCenter;

use InvalidArgumentException;

/**
 * Dependency-free QR Code encoder (ISO/IEC 18004, Model 2) that renders SVG.
 *
 * Why it exists: the Funds Center must show the PromptPay QR that the payment
 * gateway returns as an EMV payload string (`qr_payload`). The application ships
 * no QR library, and the payload must never be sent to a third-party QR web
 * service (it carries the merchant account and the bill reference). This class
 * turns the payload into an inline SVG on the server, with no Composer package.
 *
 * Scope: byte mode (UTF-8 safe), versions 1-40, error-correction levels L/M/Q/H,
 * automatic version selection, automatic mask selection using the standard
 * penalty rules. Output is a single <path>, so it stays small and scales to any
 * container without blurring.
 *
 * The result is built only from digits, spaces and a fixed set of SVG tags — no
 * part of the payload is ever copied into the markup — so it is safe to print
 * with {!! !!} in Blade.
 */
final class QrSvg
{
    public const LEVEL_L = 'L';

    public const LEVEL_M = 'M';

    public const LEVEL_Q = 'Q';

    public const LEVEL_H = 'H';

    /** Position of each level inside RS_BLOCKS. */
    private const LEVEL_INDEX = ['L' => 0, 'M' => 1, 'Q' => 2, 'H' => 3];

    /** The 2-bit level indicator that goes into the format information. */
    private const LEVEL_FORMAT_BITS = ['L' => 1, 'M' => 0, 'Q' => 3, 'H' => 2];

    /**
     * Reed-Solomon block layout per version (1..40) and level (L, M, Q, H).
     * Each entry is a flat list of [blockCount, totalCodewordsPerBlock, dataCodewordsPerBlock] triples.
     *
     * @var list<list<list<int>>>
     */
    private const RS_BLOCKS = [
        /* v1 */ [[1, 26, 19], [1, 26, 16], [1, 26, 13], [1, 26, 9]],
        /* v2 */ [[1, 44, 34], [1, 44, 28], [1, 44, 22], [1, 44, 16]],
        /* v3 */ [[1, 70, 55], [1, 70, 44], [2, 35, 17], [2, 35, 13]],
        /* v4 */ [[1, 100, 80], [2, 50, 32], [2, 50, 24], [4, 25, 9]],
        /* v5 */ [[1, 134, 108], [2, 67, 43], [2, 33, 15, 2, 34, 16], [2, 33, 11, 2, 34, 12]],
        /* v6 */ [[2, 86, 68], [4, 43, 27], [4, 43, 19], [4, 43, 15]],
        /* v7 */ [[2, 98, 78], [4, 49, 31], [2, 32, 14, 4, 33, 15], [4, 39, 13, 1, 40, 14]],
        /* v8 */ [[2, 121, 97], [2, 60, 38, 2, 61, 39], [4, 40, 18, 2, 41, 19], [4, 40, 14, 2, 41, 15]],
        /* v9 */ [[2, 146, 116], [3, 58, 36, 2, 59, 37], [4, 36, 16, 4, 37, 17], [4, 36, 12, 4, 37, 13]],
        /* v10 */ [[2, 86, 68, 2, 87, 69], [4, 69, 43, 1, 70, 44], [6, 43, 19, 2, 44, 20], [6, 43, 15, 2, 44, 16]],
        /* v11 */ [[4, 101, 81], [1, 80, 50, 4, 81, 51], [4, 50, 22, 4, 51, 23], [3, 36, 12, 8, 37, 13]],
        /* v12 */ [[2, 116, 92, 2, 117, 93], [6, 58, 36, 2, 59, 37], [4, 46, 20, 6, 47, 21], [7, 42, 14, 4, 43, 15]],
        /* v13 */ [[4, 133, 107], [8, 59, 37, 1, 60, 38], [8, 44, 20, 4, 45, 21], [12, 33, 11, 4, 34, 12]],
        /* v14 */ [[3, 145, 115, 1, 146, 116], [4, 64, 40, 5, 65, 41], [11, 36, 16, 5, 37, 17], [11, 36, 12, 5, 37, 13]],
        /* v15 */ [[5, 109, 87, 1, 110, 88], [5, 65, 41, 5, 66, 42], [5, 54, 24, 7, 55, 25], [11, 36, 12, 7, 37, 13]],
        /* v16 */ [[5, 122, 98, 1, 123, 99], [7, 73, 45, 3, 74, 46], [15, 43, 19, 2, 44, 20], [3, 45, 15, 13, 46, 16]],
        /* v17 */ [[1, 135, 107, 5, 136, 108], [10, 74, 46, 1, 75, 47], [1, 50, 22, 15, 51, 23], [2, 42, 14, 17, 43, 15]],
        /* v18 */ [[5, 150, 120, 1, 151, 121], [9, 69, 43, 4, 70, 44], [17, 50, 22, 1, 51, 23], [2, 42, 14, 19, 43, 15]],
        /* v19 */ [[3, 141, 113, 4, 142, 114], [3, 70, 44, 11, 71, 45], [17, 47, 21, 4, 48, 22], [9, 39, 13, 16, 40, 14]],
        /* v20 */ [[3, 135, 107, 5, 136, 108], [3, 67, 41, 13, 68, 42], [15, 54, 24, 5, 55, 25], [15, 43, 15, 10, 44, 16]],
        /* v21 */ [[4, 144, 116, 4, 145, 117], [17, 68, 42], [17, 50, 22, 6, 51, 23], [19, 46, 16, 6, 47, 17]],
        /* v22 */ [[2, 139, 111, 7, 140, 112], [17, 74, 46], [7, 54, 24, 16, 55, 25], [34, 37, 13]],
        /* v23 */ [[4, 151, 121, 5, 152, 122], [4, 75, 47, 14, 76, 48], [11, 54, 24, 14, 55, 25], [16, 45, 15, 14, 46, 16]],
        /* v24 */ [[6, 147, 117, 4, 148, 118], [6, 73, 45, 14, 74, 46], [11, 54, 24, 16, 55, 25], [30, 46, 16, 2, 47, 17]],
        /* v25 */ [[8, 132, 106, 4, 133, 107], [8, 75, 47, 13, 76, 48], [7, 54, 24, 22, 55, 25], [22, 45, 15, 13, 46, 16]],
        /* v26 */ [[10, 142, 114, 2, 143, 115], [19, 74, 46, 4, 75, 47], [28, 50, 22, 6, 51, 23], [33, 46, 16, 4, 47, 17]],
        /* v27 */ [[8, 152, 122, 4, 153, 123], [22, 73, 45, 3, 74, 46], [8, 53, 23, 26, 54, 24], [12, 45, 15, 28, 46, 16]],
        /* v28 */ [[3, 147, 117, 10, 148, 118], [3, 73, 45, 23, 74, 46], [4, 54, 24, 31, 55, 25], [11, 45, 15, 31, 46, 16]],
        /* v29 */ [[7, 146, 116, 7, 147, 117], [21, 73, 45, 7, 74, 46], [1, 53, 23, 37, 54, 24], [19, 45, 15, 26, 46, 16]],
        /* v30 */ [[5, 145, 115, 10, 146, 116], [19, 75, 47, 10, 76, 48], [15, 54, 24, 25, 55, 25], [23, 45, 15, 25, 46, 16]],
        /* v31 */ [[13, 145, 115, 3, 146, 116], [2, 74, 46, 29, 75, 47], [42, 54, 24, 1, 55, 25], [23, 45, 15, 28, 46, 16]],
        /* v32 */ [[17, 145, 115], [10, 74, 46, 23, 75, 47], [10, 54, 24, 35, 55, 25], [19, 45, 15, 35, 46, 16]],
        /* v33 */ [[17, 145, 115, 1, 146, 116], [14, 74, 46, 21, 75, 47], [29, 54, 24, 19, 55, 25], [11, 45, 15, 46, 46, 16]],
        /* v34 */ [[13, 145, 115, 6, 146, 116], [14, 74, 46, 23, 75, 47], [44, 54, 24, 7, 55, 25], [59, 46, 16, 1, 47, 17]],
        /* v35 */ [[12, 151, 121, 7, 152, 122], [12, 75, 47, 26, 76, 48], [39, 54, 24, 14, 55, 25], [22, 45, 15, 41, 46, 16]],
        /* v36 */ [[6, 151, 121, 14, 152, 122], [6, 75, 47, 34, 76, 48], [46, 54, 24, 10, 55, 25], [2, 45, 15, 64, 46, 16]],
        /* v37 */ [[17, 152, 122, 4, 153, 123], [29, 74, 46, 14, 75, 47], [49, 54, 24, 10, 55, 25], [24, 45, 15, 46, 46, 16]],
        /* v38 */ [[4, 152, 122, 18, 153, 123], [13, 74, 46, 32, 75, 47], [48, 54, 24, 14, 55, 25], [42, 45, 15, 32, 46, 16]],
        /* v39 */ [[20, 147, 117, 4, 148, 118], [40, 75, 47, 7, 76, 48], [43, 54, 24, 22, 55, 25], [10, 45, 15, 67, 46, 16]],
        /* v40 */ [[19, 148, 118, 6, 149, 119], [18, 75, 47, 31, 76, 48], [34, 54, 24, 34, 55, 25], [20, 45, 15, 61, 46, 16]],
    ];

    /**
     * Alignment pattern centre coordinates per version (index 0 = version 1).
     *
     * @var list<list<int>>
     */
    private const ALIGNMENT = [
        /* v1 */ [],
        /* v2 */ [6, 18],
        /* v3 */ [6, 22],
        /* v4 */ [6, 26],
        /* v5 */ [6, 30],
        /* v6 */ [6, 34],
        /* v7 */ [6, 22, 38],
        /* v8 */ [6, 24, 42],
        /* v9 */ [6, 26, 46],
        /* v10 */ [6, 28, 50],
        /* v11 */ [6, 30, 54],
        /* v12 */ [6, 32, 58],
        /* v13 */ [6, 34, 62],
        /* v14 */ [6, 26, 46, 66],
        /* v15 */ [6, 26, 48, 70],
        /* v16 */ [6, 26, 50, 74],
        /* v17 */ [6, 30, 54, 78],
        /* v18 */ [6, 30, 56, 82],
        /* v19 */ [6, 30, 58, 86],
        /* v20 */ [6, 34, 62, 90],
        /* v21 */ [6, 28, 50, 72, 94],
        /* v22 */ [6, 26, 50, 74, 98],
        /* v23 */ [6, 30, 54, 78, 102],
        /* v24 */ [6, 28, 54, 80, 106],
        /* v25 */ [6, 32, 58, 84, 110],
        /* v26 */ [6, 30, 58, 86, 114],
        /* v27 */ [6, 34, 62, 90, 118],
        /* v28 */ [6, 26, 50, 74, 98, 122],
        /* v29 */ [6, 30, 54, 78, 102, 126],
        /* v30 */ [6, 26, 52, 78, 104, 130],
        /* v31 */ [6, 30, 56, 82, 108, 134],
        /* v32 */ [6, 34, 60, 86, 112, 138],
        /* v33 */ [6, 30, 58, 86, 114, 142],
        /* v34 */ [6, 34, 62, 90, 118, 146],
        /* v35 */ [6, 30, 54, 78, 102, 126, 150],
        /* v36 */ [6, 24, 50, 76, 102, 128, 154],
        /* v37 */ [6, 28, 54, 80, 106, 132, 158],
        /* v38 */ [6, 32, 58, 84, 110, 136, 162],
        /* v39 */ [6, 26, 54, 82, 110, 138, 166],
        /* v40 */ [6, 30, 58, 86, 114, 142, 170],
    ];

    /** @var list<int> */
    private static array $exp = [];

    /** @var list<int> */
    private static array $log = [];

    /**
     * Encode $text and return it as an SVG string.
     *
     * @param  string  $text  Payload (any bytes; UTF-8 text is the normal case).
     * @param  string  $level  L, M, Q or H.
     * @param  int  $quietZone  Light border in modules (the standard asks for 4).
     * @param  string  $label  Accessible name of the image.
     */
    public static function svg(
        string $text,
        string $level = self::LEVEL_M,
        int $quietZone = 4,
        string $label = 'QR code',
        string $dark = '#000000',
        string $light = '#ffffff',
    ): string {
        if ($quietZone < 0 || $quietZone > 16) {
            throw new InvalidArgumentException('The quiet zone must be between 0 and 16 modules.');
        }
        foreach ([$dark, $light] as $colour) {
            if (preg_match('/\A#[0-9a-fA-F]{3,8}\z/D', $colour) !== 1) {
                throw new InvalidArgumentException('Colours must be hex values such as #000000.');
            }
        }

        $modules = self::matrix($text, $level);
        $size = count($modules);
        $box = $size + 2 * $quietZone;

        $path = '';
        for ($row = 0; $row < $size; $row++) {
            $col = 0;
            while ($col < $size) {
                if (! $modules[$row][$col]) {
                    $col++;

                    continue;
                }
                $start = $col;
                while ($col < $size && $modules[$row][$col]) {
                    $col++;
                }
                $run = $col - $start;
                $path .= 'M'.($start + $quietZone).' '.($row + $quietZone).'h'.$run.'v1h-'.$run.'z';
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$box.' '.$box.'" width="100%" height="100%"'
            .' shape-rendering="crispEdges" role="img" aria-label="'.htmlspecialchars($label, ENT_QUOTES, 'UTF-8').'">'
            .'<rect width="'.$box.'" height="'.$box.'" fill="'.$light.'"/>'
            .'<path d="'.$path.'" fill="'.$dark.'"/></svg>';
    }

    /**
     * Build the module matrix (true = dark). Row 0 is the top row.
     *
     * $mask forces one mask pattern (0-7). Leave it null in production so the
     * best mask is chosen; tests use it to compare against a reference encoder.
     *
     * @return list<list<bool>>
     */
    public static function matrix(string $text, string $level = self::LEVEL_M, ?int $mask = null): array
    {
        $level = strtoupper($level);
        if (! isset(self::LEVEL_INDEX[$level])) {
            throw new InvalidArgumentException('The error-correction level must be L, M, Q or H.');
        }
        if ($text === '') {
            throw new InvalidArgumentException('There is nothing to encode.');
        }
        if ($mask !== null && ($mask < 0 || $mask > 7)) {
            throw new InvalidArgumentException('The mask must be between 0 and 7.');
        }

        $levelIndex = self::LEVEL_INDEX[$level];
        $length = strlen($text);

        $version = 0;
        for ($candidate = 1; $candidate <= 40; $candidate++) {
            $countBits = $candidate < 10 ? 8 : 16;
            if (4 + $countBits + 8 * $length <= 8 * self::dataCapacity($candidate, $levelIndex)) {
                $version = $candidate;
                break;
            }
        }
        if ($version === 0) {
            throw new InvalidArgumentException('The payload is too long for a QR code at this error-correction level.');
        }

        $codewords = self::codewords($text, $version, $levelIndex);
        $size = 17 + 4 * $version;

        [$modules, $reserved] = self::functionPatterns($version, $size);
        self::placeData($modules, $reserved, $codewords, $size);

        if ($mask === null) {
            $bestPenalty = PHP_INT_MAX;
            $best = 0;
            for ($candidate = 0; $candidate < 8; $candidate++) {
                $trial = self::masked($modules, $reserved, $candidate, $size);
                self::drawFormat($trial, $level, $candidate, $size);
                $penalty = self::penalty($trial, $size);
                if ($penalty < $bestPenalty) {
                    $bestPenalty = $penalty;
                    $best = $candidate;
                }
            }
            $mask = $best;
        }

        $result = self::masked($modules, $reserved, $mask, $size);
        self::drawFormat($result, $level, $mask, $size);

        return $result;
    }

    // ------------------------------------------------------------------
    // Data -> codewords
    // ------------------------------------------------------------------

    private static function dataCapacity(int $version, int $levelIndex): int
    {
        $triples = self::RS_BLOCKS[$version - 1][$levelIndex];
        $total = 0;
        for ($i = 0; $i < count($triples); $i += 3) {
            $total += $triples[$i] * $triples[$i + 2];
        }

        return $total;
    }

    /**
     * @return list<int>
     */
    private static function codewords(string $text, int $version, int $levelIndex): array
    {
        $capacityBits = 8 * self::dataCapacity($version, $levelIndex);

        $bits = [];
        self::appendBits($bits, 0b0100, 4); // byte mode
        self::appendBits($bits, strlen($text), $version < 10 ? 8 : 16);
        foreach (array_values(unpack('C*', $text) ?: []) as $byte) {
            self::appendBits($bits, $byte, 8);
        }
        self::appendBits($bits, 0, min(4, $capacityBits - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        for ($pad = 0; count($bits) < $capacityBits; $pad ^= 1) {
            self::appendBits($bits, $pad === 0 ? 0xEC : 0x11, 8);
        }

        $data = [];
        for ($i = 0, $n = count($bits); $i < $n; $i += 8) {
            $value = 0;
            for ($j = 0; $j < 8; $j++) {
                $value = ($value << 1) | $bits[$i + $j];
            }
            $data[] = $value;
        }

        $blocks = [];
        $offset = 0;
        $triples = self::RS_BLOCKS[$version - 1][$levelIndex];
        for ($t = 0; $t < count($triples); $t += 3) {
            for ($k = 0; $k < $triples[$t]; $k++) {
                $chunk = array_slice($data, $offset, $triples[$t + 2]);
                $offset += $triples[$t + 2];
                $blocks[] = [$chunk, self::reedSolomon($chunk, $triples[$t + 1] - $triples[$t + 2])];
            }
        }

        $result = [];
        $longest = 0;
        foreach ($blocks as [$chunk]) {
            $longest = max($longest, count($chunk));
        }
        for ($i = 0; $i < $longest; $i++) {
            foreach ($blocks as [$chunk]) {
                if (array_key_exists($i, $chunk)) {
                    $result[] = $chunk[$i];
                }
            }
        }
        $ecLength = count($blocks[0][1]);
        for ($i = 0; $i < $ecLength; $i++) {
            foreach ($blocks as [, $ec]) {
                $result[] = $ec[$i];
            }
        }

        return $result;
    }

    /**
     * @param  list<int>  $bits
     */
    private static function appendBits(array &$bits, int $value, int $count): void
    {
        for ($i = $count - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    }

    // ------------------------------------------------------------------
    // Reed-Solomon over GF(256), polynomial 0x11D
    // ------------------------------------------------------------------

    private static function initField(): void
    {
        if (self::$exp !== []) {
            return;
        }
        $x = 1;
        $exp = array_fill(0, 512, 0);
        $log = array_fill(0, 256, 0);
        for ($i = 0; $i < 255; $i++) {
            $exp[$i] = $x;
            $log[$x] = $i;
            $x <<= 1;
            if (($x & 0x100) !== 0) {
                $x ^= 0x11D;
            }
        }
        for ($i = 255; $i < 512; $i++) {
            $exp[$i] = $exp[$i - 255];
        }
        self::$exp = $exp;
        self::$log = $log;
    }

    private static function multiply(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }

        return self::$exp[self::$log[$a] + self::$log[$b]];
    }

    /**
     * @param  list<int>  $data
     * @return list<int>
     */
    private static function reedSolomon(array $data, int $degree): array
    {
        self::initField();

        // Divisor polynomial (highest degree first, leading 1 omitted).
        $divisor = array_fill(0, $degree, 0);
        $divisor[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $divisor[$j] = self::multiply($divisor[$j], $root);
                if ($j + 1 < $degree) {
                    $divisor[$j] ^= $divisor[$j + 1];
                }
            }
            $root = self::multiply($root, 0x02);
        }

        $remainder = array_fill(0, $degree, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($remainder);
            $remainder[] = 0;
            if ($factor !== 0) {
                foreach ($divisor as $i => $coefficient) {
                    $remainder[$i] ^= self::multiply($coefficient, $factor);
                }
            }
        }

        return $remainder;
    }

    // ------------------------------------------------------------------
    // Matrix construction
    // ------------------------------------------------------------------

    /**
     * Finder, timing and alignment patterns plus the areas reserved for the
     * format and version information.
     *
     * @return array{0: list<list<bool>>, 1: list<list<bool>>}
     */
    private static function functionPatterns(int $version, int $size): array
    {
        $modules = array_fill(0, $size, array_fill(0, $size, false));
        $reserved = array_fill(0, $size, array_fill(0, $size, false));

        $set = static function (int $x, int $y, bool $dark) use (&$modules, &$reserved): void {
            $modules[$y][$x] = $dark;
            $reserved[$y][$x] = true;
        };

        for ($i = 0; $i < $size; $i++) {
            $set(6, $i, $i % 2 === 0);
            $set($i, 6, $i % 2 === 0);
        }

        foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x < 0 || $x >= $size || $y < 0 || $y >= $size) {
                        continue;
                    }
                    $distance = max(abs($dx), abs($dy));
                    $set($x, $y, $distance !== 2 && $distance !== 4);
                }
            }
        }

        $positions = self::ALIGNMENT[$version - 1];
        $last = count($positions) - 1;
        foreach ($positions as $i => $cy) {
            foreach ($positions as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }

        // Format information areas (real bits are drawn later).
        for ($i = 0; $i <= 5; $i++) {
            $set(8, $i, false);
        }
        $set(8, 7, false);
        $set(8, 8, false);
        $set(7, 8, false);
        for ($i = 9; $i < 15; $i++) {
            $set(14 - $i, 8, false);
        }
        for ($i = 0; $i < 8; $i++) {
            $set($size - 1 - $i, 8, false);
        }
        for ($i = 8; $i < 15; $i++) {
            $set(8, $size - 15 + $i, false);
        }
        $set(8, $size - 8, true); // the always-dark module

        // Version information (versions 7 and up).
        if ($version >= 7) {
            $remainder = $version;
            for ($i = 0; $i < 12; $i++) {
                $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
            }
            $bits = ($version << 12) | $remainder;
            for ($i = 0; $i < 18; $i++) {
                $dark = (($bits >> $i) & 1) === 1;
                $a = $size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $set($a, $b, $dark);
                $set($b, $a, $dark);
            }
        }

        return [$modules, $reserved];
    }

    /**
     * @param  list<list<bool>>  $modules
     * @param  list<list<bool>>  $reserved
     * @param  list<int>  $codewords
     */
    private static function placeData(array &$modules, array $reserved, array $codewords, int $size): void
    {
        $totalBits = count($codewords) * 8;
        $index = 0;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vertical = 0; $vertical < $size; $vertical++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $size - 1 - $vertical : $vertical;
                    if (! $reserved[$y][$x] && $index < $totalBits) {
                        $modules[$y][$x] = (($codewords[$index >> 3] >> (7 - ($index & 7))) & 1) === 1;
                        $index++;
                    }
                }
            }
        }
    }

    /**
     * @param  list<list<bool>>  $modules
     * @param  list<list<bool>>  $reserved
     * @return list<list<bool>>
     */
    private static function masked(array $modules, array $reserved, int $mask, int $size): array
    {
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($reserved[$y][$x]) {
                    continue;
                }
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($invert) {
                    $modules[$y][$x] = ! $modules[$y][$x];
                }
            }
        }

        return $modules;
    }

    /**
     * @param  list<list<bool>>  $modules
     */
    private static function drawFormat(array &$modules, string $level, int $mask, int $size): void
    {
        $data = (self::LEVEL_FORMAT_BITS[$level] << 3) | $mask;
        $remainder = $data;
        for ($i = 0; $i < 10; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
        }
        $bits = (($data << 10) | $remainder) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) === 1;

        for ($i = 0; $i <= 5; $i++) {
            $modules[$i][8] = $bit($i);
        }
        $modules[7][8] = $bit(6);
        $modules[8][8] = $bit(7);
        $modules[8][7] = $bit(8);
        for ($i = 9; $i < 15; $i++) {
            $modules[8][14 - $i] = $bit($i);
        }
        for ($i = 0; $i < 8; $i++) {
            $modules[8][$size - 1 - $i] = $bit($i);
        }
        for ($i = 8; $i < 15; $i++) {
            $modules[$size - 15 + $i][8] = $bit($i);
        }
        $modules[$size - 8][8] = true;
    }

    // ------------------------------------------------------------------
    // Mask penalty (ISO/IEC 18004 rules 1-4)
    // ------------------------------------------------------------------

    /**
     * @param  list<list<bool>>  $modules
     */
    private static function penalty(array $modules, int $size): int
    {
        $score = 0;
        $dark = 0;

        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($modules[$y][$x]) {
                    $dark++;
                }
                // Rule 2: 2x2 blocks of one colour.
                if ($x + 1 < $size && $y + 1 < $size
                    && $modules[$y][$x] === $modules[$y][$x + 1]
                    && $modules[$y][$x] === $modules[$y + 1][$x]
                    && $modules[$y][$x] === $modules[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }

        for ($a = 0; $a < $size; $a++) {
            $row = [];
            $column = [];
            for ($b = 0; $b < $size; $b++) {
                $row[] = $modules[$a][$b] ? 1 : 0;
                $column[] = $modules[$b][$a] ? 1 : 0;
            }
            $score += self::linePenalty($row);
            $score += self::linePenalty($column);
        }

        $total = $size * $size;
        $steps = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        if ($steps > 0) {
            $score += $steps * 10;
        }

        return $score;
    }

    /**
     * Rule 1 (runs of five or more) and rule 3 (1:1:3:1:1 finder look-alikes
     * with a four-module light margin) for one row or column.
     *
     * @param  list<int>  $line
     */
    private static function linePenalty(array $line): int
    {
        $score = 0;
        $run = 1;
        $count = count($line);
        for ($i = 1; $i < $count; $i++) {
            if ($line[$i] === $line[$i - 1]) {
                $run++;
                if ($run === 5) {
                    $score += 3;
                } elseif ($run > 5) {
                    $score++;
                }
            } else {
                $run = 1;
            }
        }

        // The area outside the symbol counts as light.
        $padded = '0000'.implode('', $line).'0000';
        foreach (['10111010000', '00001011101'] as $needle) {
            $offset = 0;
            while (($found = strpos($padded, $needle, $offset)) !== false) {
                $score += 40;
                $offset = $found + 1;
            }
        }

        return $score;
    }
}
