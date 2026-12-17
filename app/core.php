<?php
// Основа: база, налаштування, сесія, відповіді.
declare(strict_types=1);
const CRM_VERSION = '1.7.3';
const CRM_NAME = 'VM Parts CRM';
mb_internal_encoding('UTF-8');
date_default_timezone_set(in_array('Europe/Kyiv', DateTimeZone::listIdentifiers(), true) ? 'Europe/Kyiv' : 'Europe/Kiev');
error_reporting(E_ALL);
ini_set('display_errors', '0');

class UserError extends RuntimeException {}

function cfg(?string $k = null) {
    static $c = null;
    if ($c === null) $c = is_file(__DIR__ . '/config.php') ? require __DIR__ . '/config.php' : [];
    return $k === null ? $c : ($c[$k] ?? null);
}
function dataDir(string $sub = ''): string {
    $d = (cfg('data_dir') ?: dirname(__DIR__) . '/storage') . ($sub ? "/$sub" : '');
    if (!is_dir($d)) @mkdir($d, 0750, true);
    return $d;
}
function logErr(string $m): void {
    @file_put_contents(dataDir() . '/error.log', date('Y-m-d H:i:s') . ' ' . $m . "\n", FILE_APPEND);
}
function now(): string { return date('Y-m-d H:i:s'); }
function s($v, int $max = 255): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function n($v): float { return round((float)str_replace([' ', "\u{a0}", "\u{202f}", ','], ['', '', '', '.'], (string)($v ?? 0)), 2); }
function idOrNull($v): ?int { $i = (int)$v; return $i > 0 ? $i : null; }
function phoneN($v): string {
    $d = preg_replace('/\D+/', '', (string)$v);
    if (strlen($d) === 10 && $d[0] === '0') return '38' . $d;
    if (strlen($d) === 11 && $d[0] === '8') return '3' . $d;
    if (strlen($d) === 9) return '380' . $d;
    return substr($d, 0, 20);
}
function phoneF($v): string {
    $d = phoneN($v);
    if (strlen($d) === 12 && str_starts_with($d, '380')) {
        return substr($d, 2, 3) . ' ' . substr($d, 5, 3) . ' ' . substr($d, 8, 2) . ' ' . substr($d, 10, 2);
    }
    return s($v, 40);
}
function skuN($v): string { return mb_substr(mb_strtoupper(preg_replace('/[^\p{L}\p{N}]+/u', '', (string)$v)), 0, 80); }
function like(string $v): string { return '%' . addcslashes($v, '%_\\') . '%'; }
/** Фільтр-список: ['1','2'] → col IN (?,?) */
function inF(array $f, string $k, string $col, array &$w, array &$p): void {
    $v = $f[$k] ?? []; $v = array_values(array_filter(is_array($v) ? $v : [$v], fn($x) => is_scalar($x) && (string)$x !== '')); if (!$v) return;
    $w[] = "$col IN(" . implode(',', array_fill(0, count($v), '?')) . ')'; array_push($p, ...array_map('strval', array_slice($v, 0, 500)));
}
function rangeF(array $f, string $k, string $expr, array &$w, array &$p): void {
    if (($v = s($f[$k . '_from'] ?? '', 20)) !== '') { $w[] = "$expr>=?"; $p[] = preg_match('/^\d{4}-/', $v) ? "$v 00:00:00" : n($v); }
    if (($v = s($f[$k . '_to'] ?? '', 20)) !== '') { $w[] = "$expr<=?"; $p[] = preg_match('/^\d{4}-/', $v) ? "$v 23:59:59" : n($v); }
}
function money($v): string { return str_replace(',00', '', number_format((float)$v, 2, ',', ' ')) . ' ₴'; }

final class Db {
    private static ?PDO $pdo = null;
    private static int $depth = 0;
    private const NUM = ['total','cost','price','qty','amount','paid','profit','fee','discount','min_qty','balance','debt','sum','revenue','reserved','free','margin','buy_sum','price2','balance0','paid0','ret','expected','fact','have','pay_pct','pay_fix','plus','minus','returned','debt0','road','adv','bal','change'];
    static function pdo(): PDO {
        if (!self::$pdo) self::connect(cfg('db'));
        return self::$pdo;
    }
    static function connect(array $c): void {
        self::$pdo = new PDO("mysql:host={$c['host']};" . (!empty($c['port']) ? "port={$c['port']};" : '') . "dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        self::$pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone='" . date('P') . "', sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
        self::$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    }
    static function run(string $sql, array $p = []): PDOStatement {
        $st = self::pdo()->prepare($sql);
        $st->execute(array_map(fn($v) => is_bool($v) ? (int)$v : $v, $p));
        return $st;
    }
    private static function cast(array $r): array {
        foreach (self::NUM as $k) if (isset($r[$k]) && is_string($r[$k])) $r[$k] = (float)$r[$k];
        return $r;
    }
    static function all(string $sql, array $p = []): array { return array_map([self::class, 'cast'], self::run($sql, $p)->fetchAll()); }
    static function one(string $sql, array $p = []): ?array { $r = self::run($sql, $p)->fetch(); return $r ? self::cast($r) : null; }
    static function val(string $sql, array $p = []) { $v = self::run($sql, $p)->fetchColumn(); return $v === false ? null : $v; }
    static function col(string $sql, array $p = []): array { return self::run($sql, $p)->fetchAll(PDO::FETCH_COLUMN); }
    static function insert(string $t, array $d): int {
        self::run("INSERT INTO `$t` (`" . implode('`,`', array_keys($d)) . '`) VALUES (' . implode(',', array_fill(0, count($d), '?')) . ')', array_values($d));
        return (int)self::pdo()->lastInsertId();
    }
    static function update(string $t, int $id, array $d): void {
        if (!$d) return;
        self::run("UPDATE `$t` SET " . implode(',', array_map(fn($k) => "`$k`=?", array_keys($d))) . ' WHERE id=?', [...array_values($d), $id]);
    }
    static function in(array $a): string { return implode(',', array_fill(0, max(1, count($a)), '?')); }
    /** Спільна черга для номерів: двоє працівників не отримають однаковий. */
    static function lockNum(): void { self::val("SELECT v FROM settings WHERE k='schema' FOR UPDATE"); }
    static function tx(callable $f) {
        if (self::$depth === 0) for ($try = 0; $try < 3; $try++) try { return self::txOnce($f); } catch (PDOException $e) {
            if ($try === 2 || !in_array($e->errorInfo[1] ?? 0, [1213, 1205], true)) throw $e;
            usleep(60000 * ($try + 1));
        }
        return self::txOnce($f);
    }
    private static function txOnce(callable $f) {
        if (self::$depth++ === 0) self::pdo()->beginTransaction();
        try {
            $r = $f();
            if (--self::$depth === 0) self::pdo()->commit();
            return $r;
        } catch (Throwable $e) {
            if (--self::$depth === 0 && self::pdo()->inTransaction()) self::pdo()->rollBack();
            throw $e;
        }
    }
}

final class Set {
    private static ?array $c = null;
    static function all(): array {
        if (self::$c === null) { self::$c = []; foreach (Db::all('SELECT k,v FROM settings') as $r) self::$c[$r['k']] = json_decode($r['v'], true); }
        return self::$c;
    }
    static function get(string $k, $def = null) { return self::all()[$k] ?? $def; }
    static function put(string $k, $v): void {
        self::all(); self::$c[$k] = $v;
        Db::run('INSERT INTO settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)', [$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
    }
}

final class Auth {
    const PERMS = ['money' => 'Каси та гроші', 'profit' => 'Закупівельні ціни та прибуток', 'stock' => 'Склад і приходи', 'reports' => 'Звіти', 'delete' => 'Видалення', 'settings' => 'Налаштування'];
    static ?array $u = null;
    static function start(): void {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
        session_name('vmpartscrm');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', '2592000');
        session_save_path(dataDir('sessions'));
        session_set_cookie_params(['lifetime' => 2592000, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
    }
    static function user(): ?array {
        if (self::$u) return self::$u;
        $id = (int)($_SESSION['uid'] ?? 0);
        if (!$id) return null;
        $u = Db::one('SELECT * FROM users WHERE id=? AND active=1', [$id]);
        // зміна пароля закриває всі старі входи
        if (!$u || !hash_equals(substr(hash('sha256', $u['pass']), 0, 24), (string)($_SESSION['ph'] ?? ''))) return null;
        $u['perms'] = $u['role'] === 'owner' ? array_keys(self::PERMS) : (json_decode($u['perms'] ?: '[]', true) ?: []);
        return self::$u = $u;
    }
    static function id(): ?int { return self::$u['id'] ?? null; }
    static function can(string $p): bool { return self::$u !== null && in_array($p, self::$u['perms'], true); }
    static function need(string $p): void { if (!self::can($p)) throw new UserError('Немає доступу: ' . (self::PERMS[$p] ?? $p)); }
    static function login(array $d): array {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        Db::run('DELETE FROM login_fails WHERE at < ?', [date('Y-m-d H:i:s', time() - 900)]);
        if ((int)Db::val('SELECT COUNT(*) FROM login_fails WHERE ip=?', [$ip]) >= 10) throw new UserError('Забагато спроб. Спробуйте за 15 хвилин.');
        $u = Db::one('SELECT * FROM users WHERE login=? AND active=1', [mb_strtolower(s($d['login'] ?? ''))]);
        if (!password_verify((string)($d['pass'] ?? ''), $u['pass'] ?? '$2y$10$abcdefghijklmnopqrstuuWz1dQm0u0y0y0y0y0y0y0y0y0y0y0y0')) {
            Db::insert('login_fails', ['ip' => $ip, 'at' => now()]);
            throw new UserError('Невірний логін або пароль');
        }
        session_regenerate_id(true);
        $_SESSION = ['uid' => $u['id'], 'ph' => substr(hash('sha256', $u['pass']), 0, 24), 'csrf' => bin2hex(random_bytes(16))];
        Db::update('users', $u['id'], ['seen_at' => now()]);
        return ['csrf' => $_SESSION['csrf']];
    }
}

function httpJson(string $url, ?array $body = null, array $headers = [], int $timeout = 25): array {
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json', 'Accept: application/json'], $headers)]);
    if ($body !== null) curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE)]);
    $r = curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    $err = curl_error($c);
    if ($r === false) throw new UserError('Немає зв’язку з ' . parse_url($url, PHP_URL_HOST) . ($err ? ": $err" : ''));
    $j = json_decode((string)$r, true);
    return ['code' => $code, 'json' => is_array($j) ? $j : [], 'raw' => mb_substr((string)$r, 0, 500)];
}
