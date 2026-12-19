<?php
// Основа: база, налаштування, сесія, відповіді.
declare(strict_types=1);
const CRM_VERSION = '1.15.1';
const CRM_NAME = 'VM Parts CRM';
mb_internal_encoding('UTF-8');
date_default_timezone_set(in_array('Europe/Kyiv', DateTimeZone::listIdentifiers(), true) ? 'Europe/Kyiv' : 'Europe/Kiev');
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1'); // паролі й ключі не потрапляють у журнал помилок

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
    $f = dataDir() . '/error.log'; if (@filesize($f) > 2e6) @rename($f, "$f.1");
    @file_put_contents($f, date('Y-m-d H:i:s') . ' ' . $m . "\n", FILE_APPEND);
}
/** Дата з поля вибору: порожньо, якщо її не вказали; неіснуюча або майбутня зупиняє запис. */
function day($v): string {
    if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $v = trim((string)($v ?? '')), $m)) return '';
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || $m[1] < 2000) throw new UserError('Такої дати немає');
    if ($v > date('Y-m-d')) throw new UserError('Дата ще не настала');
    return $v;
}
function now(): string { return date('Y-m-d H:i:s'); }
function s($v, int $max = 255): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function n($v): float { $x = round((float)str_replace([' ', "\u{a0}", "\u{202f}", ','], ['', '', '', '.'], (string)($v ?? 0)), 2); if (!is_finite($x)) throw new UserError('Завелике число'); return $x; }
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
    const SECRET = ['np_key', 'tg_token', 'prom', 'ro_key', 'bk_pass', 'nv_key', 'cb_key', 'cb_pin']; // у базі й копіях лежать зашифрованими
    private static ?array $c = null;
    static function all(): array {
        if (self::$c === null) { self::$c = []; foreach (Db::all('SELECT k,v FROM settings') as $r) { $v = json_decode($r['v'], true); if (is_array($v) && isset($v['$enc'])) $v = json_decode((string)Sec::open((string)$v['$enc']), true); self::$c[$r['k']] = $v; } }
        return self::$c;
    }
    static function get(string $k, $def = null) { return self::all()[$k] ?? $def; }
    static function put(string $k, $v): void {
        self::all(); self::$c[$k] = $v;
        if (in_array($k, self::SECRET, true) && $v && function_exists('openssl_encrypt')) $v = ['$enc' => Sec::seal(json_encode($v, JSON_UNESCAPED_UNICODE))];
        self::raw($k, $v);
    }
    private static function raw(string $k, $v): void {
        Db::run('INSERT INTO settings (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)', [$k, json_encode($v, JSON_UNESCAPED_UNICODE)]);
    }
    /** Ключі, що ще лежать відкритим текстом. */
    static function bare(): array { return array_values(array_filter(self::SECRET, function ($k) { $v = json_decode((string)Db::val('SELECT v FROM settings WHERE k=?', [$k]), true); return $v && !(is_array($v) && isset($v['$enc'])); })); }
    static function sealAll(): void { foreach (self::bare() as $k) self::put($k, self::get($k)); }
    /** Старі версії шифру не знають: перед поверненням до них ключі записуються як раніше. */
    static function unseal(): void { foreach (self::SECRET as $k) if (self::get($k)) self::raw($k, self::get($k)); }
}

final class Auth {
    const PERMS = ['money' => 'Каси та гроші', 'profit' => 'Закупівельні ціни та прибуток', 'stock' => 'Склад і приходи', 'reports' => 'Звіти', 'delete' => 'Видалення', 'export' => 'Вивантаження клієнтів, товарів і замовлень у файл', 'settings' => 'Налаштування'];
    static ?array $u = null;
    static function start(): void {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $https = Sec::https();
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
        if (!$u || !hash_equals(substr(hash('sha256', $u['pass']), 0, 24), (string)($_SESSION['ph'] ?? '')) || (int)($u['sess'] ?? 1) !== (int)($_SESSION['sn'] ?? 1) || !Sec::alive($u)) return null;
        $u['perms'] = $u['role'] === 'owner' ? array_keys(self::PERMS) : (json_decode($u['perms'] ?: '[]', true) ?: []);
        return self::$u = $u;
    }
    static function id(): ?int { return self::$u['id'] ?? null; }
    static function can(string $p): bool { return self::$u !== null && in_array($p, self::$u['perms'], true); }
    static function need(string $p): void { if (!self::can($p)) throw new UserError('Немає доступу: ' . (self::PERMS[$p] ?? $p)); }
    /** Повторна перевірка пароля (і коду, якщо він увімкнений) перед важливою дією. */
    static function confirm(string $pass, ?string $code = null): void {
        $k = 'u:' . self::id(); if ((int)Db::val('SELECT COUNT(*) FROM login_fails WHERE ip=? AND at>?', [$k, date('Y-m-d H:i:s', time() - 900)]) >= 10) throw new UserError('Забагато спроб. Спробуйте за 15 хвилин.');
        if (!password_verify($pass, self::$u['pass'])) { Sec::fail($k, ''); throw new UserError('Пароль невірний'); }
        if ($code !== null && self::$u['totp'] !== '' && !Sec::second(self::$u, $code)) { Sec::fail($k, ''); throw new UserError('Код невірний'); }
    }
    static function weak(string $p, string $login): void {
        if (mb_strlen($p) < 8) throw new UserError('Пароль має бути не коротший за 8 символів');
        $l = mb_strtolower($p); if (count(array_unique(mb_str_split($l))) < 4 || ($login !== '' && str_contains($l, $login)) || preg_match('/^(\d{1,10}|1?q?2?w?3?e?4?r?5?t?6?y?|qwerty\w*|password\w*|parol\w*|йцукен\w*|пароль\w*|1234567\w*)$/u', $l)) throw new UserError('Такий пароль легко вгадати. Додайте слово, цифри або зробіть довшим; логін у паролі не підходить.');
    }
    static function login(array $d): array {
        $lg = mb_strtolower(s($d['login'] ?? '', 80));
        $u = Db::one('SELECT * FROM users WHERE login=? AND active=1', [$lg]); $k = Sec::guard($lg, $u);
        if (!password_verify((string)($d['pass'] ?? ''), $u['pass'] ?? '$2y$10$abcdefghijklmnopqrstuuWz1dQm0u0y0y0y0y0y0y0y0y0y0y0y0')) {
            Sec::fail($k, $lg); Sec::log('fail', 'Невірний пароль для «' . s($lg, 40) . '»', $u['id'] ?? 0);
            throw new UserError('Невірний логін або пароль');
        }
        if ($u['totp'] !== '' && !Sec::rescue($u)) {
            if (trim((string)($d['code'] ?? '')) === '') return ['need' => 'code'];
            if (!Sec::second($u, (string)$d['code'])) { Sec::fail($k, $lg); Sec::log('fail', 'Невірний код із телефона', (int)$u['id']); throw new UserError('Код невірний або вже використаний. Дочекайтеся наступного.'); }
        }
        if (password_needs_rehash($u['pass'], PASSWORD_DEFAULT)) { $u['pass'] = password_hash((string)$d['pass'], PASSWORD_DEFAULT); Db::update('users', $u['id'], ['pass' => $u['pass']]); }
        session_regenerate_id(true);
        $_SESSION = ['uid' => $u['id'], 'ph' => substr(hash('sha256', $u['pass']), 0, 24), 'sn' => (int)$u['sess'], 'csrf' => bin2hex(random_bytes(16))];
        $new = !Sec::known($u); Sec::remember($u); Sec::opened((int)$u['id']); Db::update('users', $u['id'], ['seen_at' => now()]);
        Sec::log('login', $new ? 'Вхід із нового пристрою' : 'Вхід', (int)$u['id']);
        if ($new && $u['seen_at']) { $t = "🔐 Вхід у CRM із нового пристрою\n{$u['name']}, " . Sec::ua() . ', ' . Sec::ip() . "\nЯкщо це не ви, змініть пароль."; register_shutdown_function(function () use ($t) { if (function_exists('fastcgi_finish_request')) fastcgi_finish_request(); TG::send($t); }); }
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
