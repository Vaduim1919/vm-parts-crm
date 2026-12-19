<?php
// Безпека: шифрування ключів, код із телефона (TOTP), знайомі пристрої, журнал дій.
final class Sec {
    private static ?string $k = null;
    /** Секрет цієї установки. Лежить окремо від бази й копій, тому сама копія бази ключів не видає. */
    private static function key(): string {
        if (self::$k !== null) return self::$k;
        $f = dataDir() . '/secret.key';
        if (!is_file($f)) {
            if ($h = @fopen($f, 'x')) { @chmod($f, 0600); fwrite($h, bin2hex(random_bytes(32))); fclose($h); } else usleep(50000);
        }
        $v = trim((string)@file_get_contents($f));
        if (!preg_match('/^[a-f0-9]{64}$/', $v)) throw new UserError('Немає доступу до файлу secret.key у папці даних. Перевірте права на папку.');
        return self::$k = hash('sha256', (string)hex2bin($v), true);
    }
    private static function sub(string $for): string { return hash_hmac('sha256', $for, self::key(), true); }
    static function seal(string $v, string $for = 'set'): string {
        $iv = random_bytes(12); $t = '';
        $c = openssl_encrypt($v, 'aes-256-gcm', self::sub($for), OPENSSL_RAW_DATA, $iv, $t, $for);
        return base64_encode($iv . $t . $c);
    }
    static function open(string $v, string $for = 'set'): ?string {
        $b = (string)base64_decode($v, true); if (strlen($b) < 28) return null;
        $r = openssl_decrypt(substr($b, 28), 'aes-256-gcm', self::sub($for), OPENSSL_RAW_DATA, substr($b, 0, 12), substr($b, 12, 16), $for);
        return $r === false ? null : $r;
    }
    static function mac(string $v): string { return hash_hmac('sha256', $v, self::sub('mac')); }
    static function ip(): string { return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45); }
    static function https(): bool { return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'; }
    static function headers(): void {
        if (self::https()) header('Strict-Transport-Security: max-age=15552000');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
        header('Cross-Origin-Opener-Policy: same-origin'); header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin');
    }

    /* Код із телефона: RFC 6238, 6 цифр, 30 секунд. */
    const B32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    static function newSecret(): string { $o = ''; foreach (str_split(random_bytes(32)) as $c) $o .= self::B32[ord($c) & 31]; return $o; }
    private static function b32(string $s): string {
        $b = ''; foreach (str_split($s) as $c) $b .= str_pad(decbin((int)strpos(self::B32, $c)), 5, '0', STR_PAD_LEFT);
        $o = ''; foreach (str_split($b, 8) as $x) if (strlen($x) === 8) $o .= chr((int)bindec($x)); return $o;
    }
    static function code(string $secret, int $step): string {
        $h = hash_hmac('sha1', pack('J', $step), self::b32($secret), true); $i = ord($h[19]) & 15;
        return str_pad((string)((unpack('N', substr($h, $i, 4))[1] & 0x7fffffff) % 1000000), 6, '0', STR_PAD_LEFT);
    }
    /** Повертає крок часу, якому відповідає код, або 0. Уже використаний крок не підходить. */
    static function match(string $secret, string $code, int $after = 0): int {
        $code = preg_replace('/\D/', '', $code); $n = intdiv(time(), 30); $hit = 0;
        for ($i = -1; $i <= 1; $i++) if (hash_equals(self::code($secret, $n + $i), $code) && $n + $i > $after) $hit = $n + $i;
        return $hit;
    }
    /** Другий крок входу: код із застосунку або одноразовий запасний. */
    static function second(array $u, string $code): bool {
        $code = strtolower(preg_replace('/[^a-z0-9]/i', '', $code));
        return Db::tx(function () use ($u, $code) {
            $u = Db::one('SELECT * FROM users WHERE id=? FOR UPDATE', [$u['id']]);
            if (preg_match('/^\d{6}$/', $code)) {
                $s = self::open((string)$u['totp'], 'totp') ?? throw new UserError('Код перевірити не вдалося: змінився файл secret.key. Увійдіть запасним кодом.');
                if (!$st = self::match($s, $code, (int)$u['totp_at'])) return false;
                Db::update('users', (int)$u['id'], ['totp_at' => $st]); return true;
            }
            $L = json_decode((string)$u['recovery'], true) ?: []; $h = self::mac("rec|{$u['id']}|$code");
            foreach ($L as $i => $x) if (hash_equals($x, $h)) { unset($L[$i]); Db::update('users', (int)$u['id'], ['recovery' => json_encode(array_values($L))]); self::log('login', 'Використано запасний код, лишилося ' . count($L), (int)$u['id']); return true; }
            return false;
        });
    }
    /** Якщо загублено й телефон, і запасні коди: власник хостингу створює у папці даних файл reset-2fa.txt зі своїм логіном. */
    static function rescue(array $u): bool {
        $f = dataDir() . '/reset-2fa.txt'; if (!is_file($f) || mb_strtolower(trim((string)@file_get_contents($f))) !== $u['login'] || !@unlink($f)) return false;
        Db::update('users', (int)$u['id'], ['totp' => '', 'recovery' => null]); self::log('2fa', 'Код із телефона вимкнено файлом на хостингу', (int)$u['id']); return true;
    }
    private static function codes(int $uid): array {
        $c = []; for ($i = 0; $i < 8; $i++) $c[] = substr(bin2hex(random_bytes(5)), 0, 5) . '-' . substr(bin2hex(random_bytes(5)), 0, 5);
        Db::update('users', $uid, ['recovery' => json_encode(array_map(fn($x) => self::mac("rec|$uid|" . str_replace('-', '', $x)), $c))]);
        return $c;
    }
    static function begin(array $d): array {
        Auth::confirm((string)($d['pass'] ?? '')); if (Auth::$u['totp'] !== '') throw new UserError('Код із телефона вже ввімкнено');
        $s = self::newSecret(); $n = rawurlencode(CRM_NAME) . ':' . rawurlencode(Auth::$u['login']);
        return ['secret' => trim(chunk_split($s, 4, ' ')), 'uri' => "otpauth://totp/$n?secret=$s&issuer=" . rawurlencode(CRM_NAME), 'tmp' => self::seal(json_encode([Auth::id(), $s, time() + 900]), 'begin')];
    }
    static function enable(array $d): array {
        [$uid, $s, $till] = json_decode((string)self::open((string)($d['tmp'] ?? ''), 'begin'), true) ?: [0, '', 0];
        if ($uid !== Auth::id() || $till < time()) throw new UserError('Час вийшов. Почніть увімкнення спочатку.');
        if (!$st = self::match($s, (string)($d['code'] ?? ''))) throw new UserError('Код не підходить. Перевірте, чи на телефоні правильний час, і введіть новий код.');
        Db::update('users', $uid, ['totp' => self::seal($s, 'totp'), 'totp_at' => $st]); $c = self::codes($uid); self::log('2fa', 'Увімкнено код із телефона');
        return ['codes' => $c];
    }
    static function disable(array $d): array {
        Auth::confirm((string)($d['pass'] ?? ''), (string)($d['code'] ?? ''));
        Db::update('users', (int)Auth::id(), ['totp' => '', 'recovery' => null]); self::log('2fa', 'Вимкнено код із телефона'); return ['ok' => true];
    }
    static function others(): array {
        self::keep((int)Auth::id()); $n = (int)Auth::$u['sess'] + 1; Db::update('users', (int)Auth::id(), ['sess' => $n]);
        session_start(); $_SESSION['sn'] = $n; session_write_close(); self::log('login', 'Закрито входи на інших пристроях'); return ['ok' => true];
    }

    /* Знайомий пристрій: після вдалого входу браузер отримує підписану позначку. Вона не замінює пароль, лише відрізняє свого від чужого. */
    private static function dev(array $u): string { return hash('sha256', (string)($_COOKIE["vmcrm_dev{$u['id']}"] ?? '')); }
    static function known(?array $u): bool {
        if (!$u) return false; $p = explode('.', (string)($_COOKIE["vmcrm_dev{$u['id']}"] ?? ''), 2);
        return count($p) === 2 && hash_equals(self::mac("dev|{$u['id']}|{$p[0]}"), $p[1]);
    }
    static function remember(array $u): void {
        $r = bin2hex(random_bytes(12));
        setcookie("vmcrm_dev{$u['id']}", $r . '.' . self::mac("dev|{$u['id']}|$r"), ['expires' => time() + 31536000, 'path' => '/', 'secure' => self::https(), 'httponly' => true, 'samesite' => 'Lax']);
    }
    /** Зі знайомого пристрою спроби рахуються окремо, тож чужий перебір не закриє вхід власнику. */
    static function guard(string $login, ?array $u): string {
        Db::run('DELETE FROM login_fails WHERE at<?', [date('Y-m-d H:i:s', time() - 900)]);
        $k = self::known($u) ? 'd:' . substr(self::dev($u), 0, 40) : self::ip();
        $n = (int)Db::val('SELECT COUNT(*) FROM login_fails WHERE ip=?', [$k]);
        if ($k[0] !== 'd') $n = max($n, (int)Db::val("SELECT COUNT(*) FROM login_fails WHERE login=? AND ip NOT LIKE 'd:%'", [$login]) - 5);
        if ($n >= 10) throw new UserError('Забагато спроб. Спробуйте за 15 хвилин.');
        return $k;
    }
    static function fail(string $k, string $login): void { Db::insert('login_fails', ['ip' => $k, 'login' => s($login, 80), 'at' => now()]); }

    /* Входи: кожен відкритий вхід має рядок у таблиці logins, тож його видно й можна закрити окремо. */
    static function opened(int $uid): void {
        $t = bin2hex(random_bytes(16)); $_SESSION['sid'] = $t;
        Db::insert('logins', ['user_id' => $uid, 'h' => hash('sha256', $t), 'ip' => self::ip(), 'ua' => self::ua(), 'created_at' => now(), 'seen_at' => now()]);
    }
    private static function sid(): string { return hash('sha256', (string)($_SESSION['sid'] ?? '')); }
    static function alive(array $u): bool {
        if (empty($_SESSION['sid'])) { if (session_status() === PHP_SESSION_ACTIVE) self::opened((int)$u['id']); return true; } // вхід, відкритий до оновлення
        $r = Db::one('SELECT id,seen_at FROM logins WHERE h=? AND user_id=?', [self::sid(), $u['id']]); if (!$r) return false;
        $idle = time() - strtotime($r['seen_at']); $max = (int)Set::get('idle_h', 0) * 3600;
        if ($max > 0 && $idle > $max) { Db::run('DELETE FROM logins WHERE id=?', [$r['id']]); return false; }
        if ($idle > 120) Db::update('logins', (int)$r['id'], ['seen_at' => now(), 'ip' => self::ip(), 'ua' => self::ua()]);
        return true;
    }
    static function closed(): void { Db::run('DELETE FROM logins WHERE h=?', [self::sid()]); }
    static function keep(int $uid): void { Db::run('DELETE FROM logins WHERE user_id=? AND h<>?', [$uid, self::sid()]); }
    static function drop(int $id): array { Db::run('DELETE FROM logins WHERE id=?' . (Auth::$u['role'] === 'owner' ? '' : ' AND user_id=' . (int)Auth::id()), [$id]); self::log('login', 'Закрито вхід на іншому пристрої'); return ['ok' => true]; }

    /* Журнал */
    static function log(string $act, string $text, ?int $uid = null): void {
        try { Db::insert('sec_log', ['user_id' => $uid ?? Auth::id(), 'ip' => self::ip(), 'ua' => self::ua(), 'act' => $act, 'text' => s($text), 'at' => now()]); } catch (Throwable $e) { logErr('sec_log ' . $e->getMessage()); }
    }
    static function ua(): string {
        $u = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        $b = preg_match('~Edg/~', $u) ? 'Edge' : (preg_match('~OPR/~', $u) ? 'Opera' : (preg_match('~Firefox/~', $u) ? 'Firefox' : (preg_match('~Chrome/~', $u) ? 'Chrome' : (preg_match('~Safari/~', $u) ? 'Safari' : ''))));
        $o = preg_match('~Android~', $u) ? 'Android' : (preg_match('~iPhone|iPad~', $u) ? 'iPhone' : (preg_match('~Windows~', $u) ? 'Windows' : (preg_match('~Mac OS~', $u) ? 'Mac' : (preg_match('~Linux~', $u) ? 'Linux' : ''))));
        return trim("$b, $o", ', ');
    }
    const ACT = ['users.save' => 'Змінено працівника', 'settings.save' => 'Змінено налаштування', 'accounts.save' => 'Змінено касу', 'statuses.save' => 'Змінено статус', 'backup.make' => 'Створено копію бази', 'backup.get' => 'Завантажено копію бази', 'backup.send' => 'Копію бази надіслано в Telegram', 'export' => 'Вивантажено таблицю', 'update.apply' => 'Оновлено CRM', 'update.back' => 'Повернуто попередню версію',
        'orders.delete' => 'Видалено замовлення', 'contacts.delete' => 'Видалено контакт', 'receipts.delete' => 'Видалено прихід', 'money.delete' => 'Видалено операцію', 'orders.unpay' => 'Видалено оплату', 'money.edit' => 'Змінено операцію', 'leads.delete' => 'Видалено звернення', 'files.delete' => 'Видалено файл', 'orders.bulk' => 'Масова зміна статусів', 'recon.save' => 'Виправлено борг', 'counts.close' => 'Завершено переоблік',
        'products.writeoff' => 'Списано товар', 'products.save' => 'Змінено товар', 'receipts.return' => 'Повернення постачальнику за приходом', 'receipts.edit' => 'Змінено прихід', 'orders.return' => 'Повернення від клієнта', 'cars.delete' => 'Видалено авто клієнта', 'tasks.delete' => 'Видалено справу',
        'payroll.pay' => 'Виплачено зарплату', 'payroll.rate' => 'Змінено ставку', 'me.pass' => 'Змінено свій пароль', 'ro.start' => 'Запущено перенесення', 'ro.apply' => 'Застосовано перенесені дані', 'ro.run' => 'Перенесено файл', 'import.run' => 'Завантажено таблицю', 'prom.merge' => 'Прибрано повтори Prom', 'np.cancel' => 'Видалено ТТН', 'pay.refund' => 'Повернуто онлайн-оплату', 'fiscal.back' => 'Чек повернення', 'prices.save' => 'Завантажено прайс', 'prices.drop' => 'Прибрано прайс', 'fiscal.drop' => 'Прибрано невдалий чек', 'fiscal.close' => 'Закрито зміну Checkbox', 'np.registry' => 'Створено реєстр Нової Пошти'];
    /** Опис робиться до виконання: після видалення назву вже не дізнатись. */
    static function about(string $a, array $d, int $id): string {
        if (!isset(self::ACT[$a])) return '';
        if ($a === 'products.save') { // у журнал іде лише те, що впливає на гроші
            if (!$id || !($p = Db::one('SELECT name,qty,price FROM products WHERE id=?', [$id]))) return '';
            $c = []; foreach (['qty_new' => ['qty', 'залишок'], 'price' => ['price', 'ціна']] as $k => [$f, $t]) if (isset($d[$k]) && $d[$k] !== '' && n($d[$k]) != $p[$f]) $c[] = "$t " . (float)$p[$f] . ' → ' . n($d[$k]);
            return $c ? self::ACT[$a] . ': ' . mb_substr($p['name'], 0, 120) . ', ' . implode(', ', $c) : '';
        }
        $x = match ($a) {
            'products.writeoff' => n($d['qty'] ?? 0) . ' шт, ' . Db::val('SELECT name FROM products WHERE id=?', [$id]), 'receipts.return', 'receipts.edit' => '№' . Db::val('SELECT num FROM receipts WHERE id=?', [$id]),
            'orders.return' => '№' . Db::val('SELECT num FROM orders WHERE id=?', [$id]) . (n($d['refund'] ?? 0) > 0 ? ', повернуто ' . money(n($d['refund'])) : ''), 'cars.delete' => Db::val('SELECT car FROM contact_cars WHERE id=?', [$id]), 'tasks.delete' => Db::val('SELECT text FROM tasks WHERE id=?', [$id]),
            'orders.delete', 'np.cancel' => '№' . Db::val('SELECT num FROM orders WHERE id=?', [$id]),
            'contacts.delete' => Db::val('SELECT name FROM contacts WHERE id=?', [$id]), 'receipts.delete' => '№' . Db::val('SELECT num FROM receipts WHERE id=?', [$id]),
            'money.delete', 'orders.unpay', 'money.edit' => ($m = Db::one('SELECT amount,category,created_at FROM money WHERE id=?', [$id])) ? money($m['amount']) . ', ' . $m['category'] . ', від ' . date('d.m.Y', strtotime($m['created_at'])) . ($a === 'money.edit' && ($t = s($d['created_at'] ?? '')) !== '' && $t !== substr($m['created_at'], 0, 10) ? ' → ' . $t : '') : '',
            'files.delete' => Db::val('SELECT name FROM files WHERE id=?', [$id]), 'leads.delete' => Db::val('SELECT name FROM leads WHERE id=?', [$id]),
            'users.save' => ($d['name'] ?? '') . (($d['pass'] ?? '') !== '' ? ', новий пароль' : '') . (!empty($d['totp_off']) ? ', вимкнено код із телефона' : ''), 'accounts.save', 'statuses.save' => $d['name'] ?? '',
            'settings.save' => implode(', ', array_unique(array_map(fn($k) => ['np' => 'Нова Пошта', 'tg' => 'Telegram', 'prom' => 'Prom', 'gh' => 'джерело оновлень', 'nv' => 'онлайн-оплата', 'cb' => 'фіскальні чеки', 'bk' => 'копії в Telegram', 'lock' => 'закритий період', 'idle' => 'автоматичний вихід', 'msgs' => 'шаблони повідомлень', 'markup' => 'націнка'][explode('_', $k)[0]] ?? 'магазин', array_filter(array_map('strval', array_keys($d)), fn($k) => $k !== '' && $k[0] !== '_')))), 'export' => ['orders' => 'замовлення', 'products' => 'товари', 'contacts' => 'клієнти', 'money' => 'гроші', 'receipts' => 'приходи'][$d['kind'] ?? ''] ?? '',
            'orders.bulk' => !empty($d['all']) ? 'усі за фільтром' : count((array)($d['ids'] ?? [])) . ' шт', 'backup.get' => $d['name'] ?? '', 'payroll.pay' => money(n($d['amount'] ?? 0)), default => '' };
        return self::ACT[$a] . (is_scalar($x) && (string)$x !== '' ? ": $x" : '');
    }
    const KINDS = ['in' => "l.act IN('login','fail','new','logout','totp') OR l.act LIKE 'sec.%' OR l.act='me.pass'", 'del' => "l.act LIKE '%.delete' OR l.act IN('orders.unpay','np.cancel','prices.drop','fiscal.drop')", 'money' => "l.act LIKE 'money.%' OR l.act LIKE 'payroll.%' OR l.act LIKE 'pay.%' OR l.act LIKE 'fiscal.%' OR l.act IN('orders.unpay','recon.save','orders.return')", 'stock' => "l.act LIKE 'products.%' OR l.act LIKE 'receipts.%' OR l.act LIKE 'counts.%' OR l.act='orders.return'", 'set' => "l.act LIKE '%.save' AND l.act NOT IN('products.save','recon.save') OR l.act LIKE 'update.%' OR l.act LIKE 'backup.%' OR l.act='export'"];
    /** Журнал сторінками по 50: власник бачить усіх, працівник лише себе. */
    static function journal(array $f): array {
        $w = ['1=1']; $p = []; $own = Auth::$u['role'] === 'owner'; $u = $own ? (int)($f['user'] ?? 0) : (int)Auth::id(); if ($u) { $w[] = 'l.user_id=?'; $p[] = $u; }
        if (isset(self::KINDS[$k = (string)($f['kind'] ?? '')])) $w[] = '(' . self::KINDS[$k] . ')';
        if (($q = s($f['q'] ?? '', 80)) !== '') { $w[] = '(l.text LIKE ? OR l.ip LIKE ?)'; array_push($p, like($q), like($q)); }
        if ($b = (int)($f['before'] ?? 0)) { $w[] = 'l.id<?'; $p[] = $b; }
        $r = Db::all('SELECT l.id,l.at,l.act,l.text,l.ip,l.ua,u.name user FROM sec_log l LEFT JOIN users u ON u.id=l.user_id WHERE ' . implode(' AND ', $w) . ' ORDER BY l.id DESC LIMIT 51', $p);
        return ['rows' => array_slice($r, 0, 50), 'more' => count($r) > 50];
    }
    static function page(): array {
        $u = Auth::$u; $own = $u['role'] === 'owner'; $o = ['totp' => $u['totp'] !== '', 'codes' => count(json_decode((string)$u['recovery'], true) ?: []), 'owner' => $own];
        $o['log'] = self::journal([]); if ($own) $o['staff'] = Db::all('SELECT id,name FROM users ORDER BY active DESC,name');
        $o['logins'] = Db::all('SELECT l.id,l.ip,l.ua,l.seen_at,l.created_at,u.name user,l.h=? me FROM logins l JOIN users u ON u.id=l.user_id WHERE l.seen_at>?' . ($own ? '' : ' AND l.user_id=' . (int)$u['id']) . ' ORDER BY l.seen_at DESC LIMIT 40', [self::sid(), date('Y-m-d H:i:s', time() - 30 * 86400)]);
        if (!$own) return $o;
        $o['idle'] = (int)Set::get('idle_h', 0); $o['lock'] = (string)Set::get('lock_date', '');
        $root = (string)realpath(dirname(__DIR__)); $data = (string)realpath(dataDir()); $b = Backup::list(); $no2 = Db::col("SELECT name FROM users WHERE active=1 AND totp='' AND (role='owner' OR perms LIKE '%settings%' OR perms LIKE '%money%')");
        $C = fn(string $t, bool $ok, string $h) => ['t' => $t, 'ok' => $ok, 'h' => $ok ? '' : $h];
        $o['checks'] = [
            $C('Вхід із кодом із телефона', !$no2, 'Ще не ввімкнули: ' . implode(', ', $no2)), $C('З’єднання захищене (https)', self::https(), 'Увімкніть SSL і перенаправлення на https у панелі хостингу.'),
            $C('Дані лежать поза папкою сайту', $data !== '' && !str_starts_with("$data/", "$root/"), 'Папка storage лежить у сайті. Її закриває .htaccess, але надійніше винести вище public_html.'),
            $C('Файл установлення видалено', !is_file("$root/install.php"), 'Видаліть install.php з папки сайту.'), $C('Ключі Нової Пошти, Prom і Telegram зашифровані', !Set::bare(), 'Зашифруються під час наступного запуску автоматичних завдань.'),
            $C('Свіжа резервна копія', $b && strtotime($b[0]['at']) > time() - 2 * 86400, 'Останній копії понад дві доби. Перевірте автоматичні завдання.'), $C('Копія бази є поза хостингом', strtotime((string)Set::get('bk_at', '')) > time() - 3 * 86400, 'Усі копії лежать на тому самому сервері. Увімкніть надсилання в Telegram: Налаштування → Копії та cron.'), $C('PHP отримує оновлення безпеки', PHP_VERSION_ID >= 80300, 'Зараз ' . PHP_VERSION . '. Перемкніть сайт на PHP 8.3 або новіший.')];
        $o['fails'] = (int)Db::val("SELECT COUNT(*) FROM sec_log WHERE act='fail' AND at>?", [date('Y-m-d H:i:s', time() - 7 * 86400)]);
        return $o;
    }
}
