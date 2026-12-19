<?php
// Читання старого формату Excel (.xls, BIFF8): саме так вивантажує RO App.
final class Xls {
    static function read(string $f, int $max = 0): array {
        $wb = self::stream(file_get_contents($f));
        $p = 0; $n = strlen($wb); $sst = []; $first = null;
        while ($p + 4 <= $n) {
            ['t' => $t, 'l' => $l] = unpack('vt/vl', $wb, $p);
            if ($t === 0x85 && $first === null) $first = unpack('V', $wb, $p + 4)[1];
            if ($t === 0xFC) {
                $seg = [substr($wb, $p + 4, $l)]; $q = $p + 4 + $l;
                while ($q + 4 <= $n && unpack('v', $wb, $q)[1] === 0x3C) { $sl = unpack('v', $wb, $q + 2)[1]; $seg[] = substr($wb, $q + 4, $sl); $q += 4 + $sl; }
                $sst = self::sst($seg);
            }
            if ($t === 0x0A) break;
            $p += 4 + $l;
        }
        if ($first === null) throw new UserError('Не вдалося прочитати файл .xls');
        $rows = []; $p = $first; $fr = null;
        while ($p + 4 <= $n) {
            ['t' => $t, 'l' => $l] = unpack('vt/vl', $wb, $p); $d = $p + 4;
            if ($t === 0x0A) break;
            if (in_array($t, [0xFD, 0x203, 0x27E, 0xBD, 0x204, 0x06], true)) {
                ['r' => $r, 'c' => $c] = unpack('vr/vc', $wb, $d);
                if ($max && $r > $max + 15) break;
                if ($t === 0xFD) $rows[$r][$c] = $sst[unpack('V', $wb, $d + 6)[1]] ?? '';
                elseif ($t === 0x203) $rows[$r][$c] = self::num(unpack('e', $wb, $d + 6)[1]);
                elseif ($t === 0x27E) $rows[$r][$c] = self::num(self::rk(unpack('V', $wb, $d + 6)[1]));
                elseif ($t === 0xBD) for ($i = 0, $k = intdiv($l - 6, 6); $i < $k; $i++) $rows[$r][$c + $i] = self::num(self::rk(unpack('V', $wb, $d + 6 + $i * 6)[1]));
                elseif ($t === 0x204) { $w = ord($wb[$d + 8]) & 1; $cch = unpack('v', $wb, $d + 6)[1]; $rows[$r][$c] = self::str(substr($wb, $d + 9, $cch * ($w ? 2 : 1)), $w); }
                elseif (substr($wb, $d + 12, 2) !== "\xFF\xFF") $rows[$r][$c] = self::num(unpack('e', $wb, $d + 6)[1]);
                else $fr = [$r, $c];
            } elseif ($t === 0x207 && $fr) { $w = ord($wb[$d + 2]) & 1; $rows[$fr[0]][$fr[1]] = self::str(substr($wb, $d + 3, unpack('v', $wb, $d)[1] * ($w ? 2 : 1)), $w); $fr = null; }
            $p += 4 + $l;
        }
        ksort($rows); $o = [];
        foreach ($rows as $r) { if (trim(implode('', $r)) === '') continue; $line = []; for ($i = 0, $m = min(200, max(array_keys($r))); $i <= $m; $i++) $line[] = trim((string)($r[$i] ?? '')); $o[] = $line; if ($max && count($o) >= $max) break; }
        return $o;
    }
    private static function num(float $v): string { return $v == floor($v) && abs($v) < 1e15 ? (string)(int)$v : rtrim(rtrim(sprintf('%.10F', $v), '0'), '.'); }
    private static function rk(int $k): float { if ($k & 2) { $v = $k >> 2; if ($v & 0x20000000) $v -= 0x40000000; } else $v = unpack('e', "\0\0\0\0" . pack('V', $k & 0xFFFFFFFC))[1]; return $k & 1 ? $v / 100 : $v; }
    private static function str(string $b, int $wide): string { return $wide ? mb_convert_encoding($b, 'UTF-8', 'UTF-16LE') : mb_convert_encoding($b, 'UTF-8', 'ISO-8859-1'); }
    private static function sst(array $seg): array {
        $s = 0; $p = 8; $o = []; $n = unpack('V', $seg[0], 4)[1]; $cnt = count($seg);
        $fix = function () use (&$s, &$p, $seg, $cnt) { while ($s < $cnt && $p >= strlen($seg[$s])) { $p -= strlen($seg[$s]); $s++; } };
        for ($i = 0; $i < $n; $i++) {
            $fix(); if ($s >= $cnt) break;
            $len = unpack('v', $seg[$s], $p)[1]; $fl = ord($seg[$s][$p + 2]); $p += 3; $runs = 0; $ext = 0;
            if ($fl & 8) { $runs = unpack('v', $seg[$s], $p)[1]; $p += 2; }
            if ($fl & 4) { $ext = unpack('V', $seg[$s], $p)[1]; $p += 4; }
            $w = $fl & 1; $t = '';
            while ($len > 0) {
                if ($p >= strlen($seg[$s])) { if (++$s >= $cnt) break; $w = ord($seg[$s][0]) & 1; $p = 1; }
                $b = $w ? 2 : 1; $take = min($len, intdiv(strlen($seg[$s]) - $p, $b));
                if ($take === 0) { $p = strlen($seg[$s]); continue; }
                $t .= self::str(substr($seg[$s], $p, $take * $b), $w); $p += $take * $b; $len -= $take;
            }
            $o[] = $t; $p += $runs * 4 + $ext;
        }
        return $o;
    }
    /** Дістає потік книги з контейнера OLE2. */
    private static function stream(string $d): string {
        $u = fn(int $o) => unpack('V', $d, $o)[1];
        $ss = 1 << unpack('v', $d, 30)[1]; $ms = 1 << unpack('v', $d, 32)[1]; $at = fn(int $s) => ($s + 1) * $ss; $end = 0xFFFFFFF0;
        $fs = []; for ($i = 0; $i < 109; $i++) if (($x = $u(76 + $i * 4)) < $end) $fs[] = $x;
        for ($x = $u(68), $g = 0; $x < $end && $g < 10000; $g++) { for ($i = 0; $i < $ss / 4 - 1; $i++) if (($y = $u($at($x) + $i * 4)) < $end) $fs[] = $y; $x = $u($at($x) + $ss - 4); }
        $fat = []; foreach ($fs as $x) array_push($fat, ...array_values(unpack('V*', substr($d, $at($x), $ss))));
        $chain = function (int $s) use ($d, $at, $ss, $fat, $end) { $r = []; for ($g = 0; $s < $end && isset($fat[$s]) && $g < count($fat); $g++) { $r[] = substr($d, $at($s), $ss); $s = $fat[$s]; } return implode('', $r); };
        $dir = $chain($u(48)); $root = null; $wb = null;
        for ($i = 0; $i + 128 <= strlen($dir); $i += 128) {
            $nl = unpack('v', $dir, $i + 64)[1]; $nm = $nl > 2 ? mb_convert_encoding(substr($dir, $i, $nl - 2), 'UTF-8', 'UTF-16LE') : ''; $e = [unpack('V', $dir, $i + 116)[1], unpack('V', $dir, $i + 120)[1]];
            if (ord($dir[$i + 66]) === 5) $root = $e;
            if ($nm === 'Workbook' || $nm === 'Book') $wb = $e;
        }
        if (!$wb) throw new UserError('Це не таблиця Excel');
        if ($wb[1] >= $u(56) || !$root) return substr($chain($wb[0]), 0, $wb[1]);
        $mini = $chain($root[0]); $mf = array_values(unpack('V*', $chain($u(60)))); $o = '';
        for ($s = $wb[0], $g = 0; $s < $end && isset($mf[$s]) && $g < count($mf); $g++) { $o .= substr($mini, $s * $ms, $ms); $s = $mf[$s]; }
        return substr($o, 0, $wb[1]);
    }
}
