<?php
defined('MINEGATE') or exit;

/* Minimal QR Code encoder: byte mode, error correction level M, versions 1-10 (up to 213 bytes). Outputs SVG. */

final class Qr
{
    // version => [ecCodewordsPerBlock, [[blockCount, dataCodewords], ...], alignmentPositions]
    private const V = [
        1  => [10, [[1, 16]],           []],
        2  => [16, [[1, 28]],           [6, 18]],
        3  => [26, [[1, 44]],           [6, 22]],
        4  => [18, [[2, 32]],           [6, 26]],
        5  => [24, [[2, 43]],           [6, 30]],
        6  => [16, [[4, 27]],           [6, 34]],
        7  => [18, [[4, 31]],           [6, 22, 38]],
        8  => [22, [[2, 38], [2, 39]],  [6, 24, 42]],
        9  => [22, [[3, 36], [2, 37]],  [6, 26, 46]],
        10 => [26, [[4, 43], [1, 44]],  [6, 28, 50]],
    ];

    private int $size;
    private array $m;   // [y][x] 0/1
    private array $fn;  // [y][x] bool, function module
    public int $mask = 0;

    /** @return array<int,array<int,int>> module matrix */
    public static function matrix(string $text, ?int $forceMask = null): array
    {
        $q = new self();
        $q->build($text, $forceMask);
        return $q->m;
    }

    public static function svg(string $text, int $margin = 1): string
    {
        $m = self::matrix($text);
        $n = count($m);
        $d = '';
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if (!$m[$y][$x]) continue;
                $x0 = $x;
                while ($x < $n && $m[$y][$x]) $x++;
                $d .= 'M' . ($x0 + $margin) . ' ' . ($y + $margin) . 'h' . ($x - $x0) . 'v1h-' . ($x - $x0) . 'z';
            }
        }
        $s = $n + 2 * $margin;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $s . ' ' . $s . '" shape-rendering="crispEdges">'
            . '<path fill="#fff" d="M0 0h' . $s . 'v' . $s . 'H0z"/><path fill="#000" d="' . $d . '"/></svg>';
    }

    private function build(string $text, ?int $forceMask): void
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        $len = count($bytes);
        $ver = 0;
        foreach (self::V as $v => [$ecw, $groups]) {
            $data = 0;
            foreach ($groups as [$cnt, $dcw]) $data += $cnt * $dcw;
            $ccBits = $v < 10 ? 8 : 16;
            if (4 + $ccBits + 8 * $len <= $data * 8) { $ver = $v; break; }
        }
        if (!$ver) throw new RuntimeException('Text too long for QR encoder');
        [$ecw, $groups, $align] = self::V[$ver];
        $dataTotal = 0;
        foreach ($groups as [$cnt, $dcw]) $dataTotal += $cnt * $dcw;

        // bit stream
        $bits = [];
        $put = function (int $val, int $n) use (&$bits) { for ($i = $n - 1; $i >= 0; $i--) $bits[] = ($val >> $i) & 1; };
        $put(0b0100, 4);
        $put($len, $ver < 10 ? 8 : 16);
        foreach ($bytes as $b) $put($b, 8);
        $cap = $dataTotal * 8;
        for ($i = 0; $i < 4 && count($bits) < $cap; $i++) $bits[] = 0;
        while (count($bits) % 8) $bits[] = 0;
        $cw = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $v = 0;
            for ($j = 0; $j < 8; $j++) $v = ($v << 1) | $bits[$i + $j];
            $cw[] = $v;
        }
        for ($pad = 0xEC; count($cw) < $dataTotal; $pad ^= 0xEC ^ 0x11) $cw[] = $pad;

        // split into blocks, add Reed-Solomon, interleave
        $gen = self::rsGenerator($ecw);
        $blocks = [];
        $pos = 0;
        foreach ($groups as [$cnt, $dcw]) {
            for ($i = 0; $i < $cnt; $i++) {
                $d = array_slice($cw, $pos, $dcw);
                $pos += $dcw;
                $blocks[] = [$d, self::rsRemainder($d, $gen)];
            }
        }
        $final = [];
        $maxD = max(array_map(fn($b) => count($b[0]), $blocks));
        for ($i = 0; $i < $maxD; $i++) foreach ($blocks as $b) if ($i < count($b[0])) $final[] = $b[0][$i];
        for ($i = 0; $i < $ecw; $i++) foreach ($blocks as $b) $final[] = $b[1][$i];
        $stream = [];
        foreach ($final as $b) for ($i = 7; $i >= 0; $i--) $stream[] = ($b >> $i) & 1;

        // matrix
        $n = $this->size = 17 + 4 * $ver;
        $this->m = array_fill(0, $n, array_fill(0, $n, 0));
        $this->fn = array_fill(0, $n, array_fill(0, $n, false));
        for ($i = 0; $i < $n; $i++) { $this->setFn(6, $i, $i % 2 == 0); $this->setFn($i, 6, $i % 2 == 0); }
        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) for ($dx = -4; $dx <= 4; $dx++) {
                $dist = max(abs($dx), abs($dy));
                $x = $cx + $dx; $y = $cy + $dy;
                if ($x >= 0 && $x < $n && $y >= 0 && $y < $n) $this->setFn($x, $y, $dist != 2 && $dist != 4);
            }
        }
        $na = count($align);
        for ($i = 0; $i < $na; $i++) for ($j = 0; $j < $na; $j++) {
            if (($i == 0 && $j == 0) || ($i == 0 && $j == $na - 1) || ($i == $na - 1 && $j == 0)) continue;
            for ($dy = -2; $dy <= 2; $dy++) for ($dx = -2; $dx <= 2; $dx++)
                $this->setFn($align[$i] + $dx, $align[$j] + $dy, max(abs($dx), abs($dy)) != 1);
        }
        $this->drawFormat(0);
        if ($ver >= 7) {
            $rem = $ver;
            for ($i = 0; $i < 12; $i++) $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            $vb = ($ver << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = ($vb >> $i) & 1;
                $a = $n - 11 + $i % 3; $b = intdiv($i, 3);
                $this->setFn($a, $b, $bit); $this->setFn($b, $a, $bit);
            }
        }

        // zigzag data placement
        $k = 0; $total = count($stream);
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right == 6) $right = 5;
            for ($vert = 0; $vert < $n; $vert++) for ($j = 0; $j < 2; $j++) {
                $x = $right - $j;
                $y = ((($right + 1) & 2) == 0) ? $n - 1 - $vert : $vert;
                if (!$this->fn[$y][$x]) { $this->m[$y][$x] = $k < $total ? $stream[$k] : 0; $k++; }
            }
        }

        // choose mask
        $base = $this->m;
        $best = null; $bestScore = PHP_INT_MAX;
        foreach ($forceMask === null ? range(0, 7) : [$forceMask] as $mask) {
            $this->m = $base;
            $this->applyMask($mask);
            $this->drawFormat($mask);
            $score = $forceMask === null ? $this->penalty() : 0;
            if ($score < $bestScore) { $bestScore = $score; $best = [$mask, $this->m]; }
        }
        $this->mask = $best[0];
        $this->m = $best[1];
    }

    private function setFn(int $x, int $y, $dark): void
    {
        $this->m[$y][$x] = $dark ? 1 : 0;
        $this->fn[$y][$x] = true;
    }

    private function drawFormat(int $mask): void
    {
        $n = $this->size;
        $data = (0b00 << 3) | $mask; // EC level M = 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = fn(int $i) => (($bits >> $i) & 1) == 1;
        for ($i = 0; $i <= 5; $i++) $this->setFn(8, $i, $bit($i));
        $this->setFn(8, 7, $bit(6));
        $this->setFn(8, 8, $bit(7));
        $this->setFn(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) $this->setFn(14 - $i, 8, $bit($i));
        for ($i = 0; $i < 8; $i++) $this->setFn($n - 1 - $i, 8, $bit($i));
        for ($i = 8; $i < 15; $i++) $this->setFn(8, $n - 15 + $i, $bit($i));
        $this->setFn(8, $n - 8, true); // dark module
    }

    private function applyMask(int $mask): void
    {
        $n = $this->size;
        for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
            if ($this->fn[$y][$x]) continue;
            $inv = match ($mask) {
                0 => ($x + $y) % 2 == 0,
                1 => $y % 2 == 0,
                2 => $x % 3 == 0,
                3 => ($x + $y) % 3 == 0,
                4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 == 0,
                5 => $x * $y % 2 + $x * $y % 3 == 0,
                6 => ($x * $y % 2 + $x * $y % 3) % 2 == 0,
                7 => (($x + $y) % 2 + $x * $y % 3) % 2 == 0,
            };
            if ($inv) $this->m[$y][$x] ^= 1;
        }
    }

    private function penalty(): int
    {
        $n = $this->size; $m = $this->m; $p = 0;
        $lines = [];
        for ($i = 0; $i < $n; $i++) { $lines[] = $m[$i]; $lines[] = array_column($m, $i); }
        foreach ($lines as $l) {
            $run = 1;
            for ($i = 1; $i <= $n; $i++) {
                if ($i < $n && $l[$i] === $l[$i - 1]) { $run++; continue; }
                if ($run >= 5) $p += 3 + $run - 5;
                $run = 1;
            }
            $s = implode('', $l);
            $p += 40 * (substr_count($s, '10111010000') + substr_count($s, '00001011101')); // overlapping not counted; close enough
        }
        for ($y = 0; $y < $n - 1; $y++) for ($x = 0; $x < $n - 1; $x++) {
            $c = $m[$y][$x];
            if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) $p += 3;
        }
        $dark = 0;
        foreach ($m as $r) $dark += array_sum($r);
        $p += 10 * (int)floor(abs($dark * 20 - $n * $n * 10) / ($n * $n));
        return $p;
    }

    // ---- Reed-Solomon over GF(256), poly 0x11D
    private static function gfMul(int $a, int $b): int
    {
        $r = 0;
        while ($b) { if ($b & 1) $r ^= $a; $a <<= 1; if ($a & 0x100) $a ^= 0x11D; $b >>= 1; }
        return $r;
    }

    private static function rsGenerator(int $deg): array
    {
        $g = [1]; $root = 1;
        for ($i = 0; $i < $deg; $i++) {
            $ng = array_fill(0, count($g) + 1, 0);
            foreach ($g as $j => $c) { $ng[$j] ^= $c; $ng[$j + 1] ^= self::gfMul($c, $root); }
            $g = $ng;
            $root = self::gfMul($root, 2);
        }
        return $g; // highest degree first, leading 1
    }

    private static function rsRemainder(array $data, array $gen): array
    {
        $deg = count($gen) - 1;
        $rem = array_fill(0, $deg, 0);
        foreach ($data as $b) {
            $f = $b ^ array_shift($rem);
            $rem[] = 0;
            if ($f) for ($i = 0; $i < $deg; $i++) $rem[$i] ^= self::gfMul($gen[$i + 1], $f);
        }
        return $rem;
    }
}

function qr_svg(string $text): string { return Qr::svg($text); }
