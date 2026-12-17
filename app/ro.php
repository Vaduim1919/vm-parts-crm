<?php
// Перенесення з RO App: файли експорту та пряме завантаження через API.
// Перенесене позначено legacy / ext і не впливає на склад, борги й нові розрахунки.
final class RoMap {
    private static array $u = [];
    /** Працівник RO App → користувач CRM. Незнайомих додає вимкненими, щоб історія мала автора. */
    static function user(string $name): ?int {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        if ($name === '') return null;
        if (isset(self::$u[$name])) return self::$u[$name];
        $all = Db::all('SELECT id,name FROM users ORDER BY active DESC,id');
        foreach ($all as $x) if (mb_strtolower($x['name']) === mb_strtolower($name)) return self::$u[$name] = (int)$x['id'];
        $t = fn($s) => array_filter(explode(' ', mb_strtolower($s)), fn($w) => mb_strlen($w) > 3); $c = fn($s) => mb_convert_encoding($s, 'Windows-1251', 'UTF-8');
        foreach ($all as $x) foreach ($t($x['name']) as $a) foreach ($t($name) as $b) if (levenshtein($c($a), $c($b)) <= 1) return self::$u[$name] = (int)$x['id'];
        return self::$u[$name] = Db::insert('users', ['name' => s($name, 120), 'login' => 'ro-' . bin2hex(random_bytes(4)), 'pass' => password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT), 'role' => 'manager', 'perms' => '["stock"]', 'active' => 0]);
    }
    static function supplier(string $name, string $phone = ''): ?int {
        $name = s($name, 190); if ($name === '') return null;
        $x = Db::one('SELECT id,is_supplier,phone_n FROM contacts WHERE name=? ORDER BY is_supplier DESC,id LIMIT 1', [$name]);
        $ph = phoneN($phone);
        if ($x) { Db::update('contacts', $x['id'], ['is_supplier' => 1] + ($ph && !$x['phone_n'] ? ['phone' => phoneF($ph), 'phone_n' => $ph] : [])); return (int)$x['id']; }
        return Db::insert('contacts', ['name' => $name, 'is_client' => 0, 'is_supplier' => 1, 'phone' => $ph ? phoneF($ph) : '', 'phone_n' => $ph, 'created_at' => now()]);
    }
}

final class RoFiles {
    const ORDER = ['contacts', 'stock', 'receipts', 'supreturns', 'orders', 'money'];
    const NAME = ['contacts' => 'Контакти', 'stock' => 'Товари й залишки', 'receipts' => 'Приходи товару', 'supreturns' => 'Повернення постачальникам', 'orders' => 'Замовлення', 'money' => 'Платежі'];
    private static function path(string $id): string { if (!preg_match('/^[a-f0-9]{24}$/', $id) || !is_file($p = dataDir('tmp') . "/$id")) throw new UserError('Завантажте файл ще раз'); return $p; }
    private static function kind(array $h): ?string {
        $t = mb_strtolower(implode('|', $h)); $has = fn(string $re) => (bool)preg_match("~$re~u", $t);
        return match (true) { $has('повернення[^|]*№|№[^|]*повернення|supplier return|return №') && $has('постачальник|supplier') => 'supreturns', $has('оприбуткування №|receipt №|posting') => 'receipts', $has('касир|cashier') && $has('сума|amount') => 'money', $has('повне ім.я|full name|компанія|баланс') && $has('телефон|phone') => 'contacts', $has('залишок|in stock|qty') && $has('артикул|sku') && $has('найменування|name') => 'stock', $has('статус|status') && $has('клієнт|client') => 'orders', default => null };
    }
    static function upload(array $f): array {
        Auth::need('settings');
        if (($f['error'] ?? 1) !== 0) throw new UserError('Файл не завантажився. Можливо, він більший за дозволений хостингом розмір (' . ini_get('upload_max_filesize') . ').');
        foreach (glob(dataDir('tmp') . '/*') ?: [] as $x) if (filemtime($x) < time() - 86400) @unlink($x);
        $id = bin2hex(random_bytes(12));
        if (!move_uploaded_file($f['tmp_name'], dataDir('tmp') . "/$id")) throw new UserError('Не вдалося зберегти файл');
        $r = Sheet::read(dataDir('tmp') . "/$id", $f['name']); $k = $r ? self::kind($r[0]) : null; $n = max(0, count($r) - 1);
        $out = ['id' => $id, 'file' => s($f['name']), 'kind' => $k, 'title' => self::NAME[$k ?? ''] ?? '', 'rows' => $n, 'note' => ''];
        if (!$k) $out['note'] = 'Не впізнаю цей файл. Перенесіть його через «Інша таблиця» нижче.';
        elseif (!$n) $out['note'] = $k === 'money' ? 'Файл порожній. У RO App перед експортом виберіть потрібну касу (Готівкова, Безготівкова) і період за весь час.' : 'У файлі немає рядків.';
        elseif ($k === 'supreturns') $out['note'] = count(array_unique(array_column($r, 0))) - 1 . ' повернень';
        elseif ($k === 'receipts') $out['note'] = count(array_unique(array_column($r, 0))) - 1 . ' приходів';
        elseif ($k === 'money') $out['account'] = true;
        return $out;
    }
    static function run(array $d): array {
        Auth::need('settings'); @set_time_limit(600); @ini_set('memory_limit', '512M');
        $k = $d['kind'] ?? ''; if (!isset(self::NAME[$k])) throw new UserError('Невідомий файл');
        $p = self::path((string)($d['id'] ?? '')); $r = Sheet::read($p, ''); $h = array_map(fn($x) => mb_strtolower($x), array_shift($r));
        $c = function (string ...$names) use ($h) { foreach ($names as $n) foreach ($h as $i => $x) if (preg_match("~$n~u", $x)) return $i; return -1; };
        $res = Db::tx(fn() => self::$k($r, $c, $d)); @unlink($p);
        return $res + ['kind' => $k, 'title' => self::NAME[$k]];
    }
    private static function contacts(array $rows, callable $c): array {
        $I = ['name' => $c('повне ім.я', 'full name'), 'org' => $c('^компанія', '^назва', 'company', '^організація'), 'phone' => $c('^телефон', 'phone'), 'adr' => $c('^адрес', 'address'), 'mail' => $c('email'), 'sup' => $c('постачальник', 'supplier'), 'note' => $c('примітк', 'note'), 'src' => $c('utm source'), 'bal' => $c('^баланс', 'balance'), 'at' => $c('дата створення', 'created'), 'city' => $c('^місто'), 'np' => $c('номер нп')];
        $a = $u = $s = 0;
        foreach ($rows as $r) {
            $g = fn(string $k) => $I[$k] >= 0 ? trim($r[$I[$k]] ?? '') : ''; $name = s(preg_replace('/\s+/u', ' ', $g('name')), 190); $org = s(preg_replace('/\s+/u', ' ', $g('org')), 190); if ($name === '') $name = $org;
            $phs = array_values(array_filter(array_map('trim', preg_split('/[,;]/', $g('phone'))))); $ph = phoneN($phs[0] ?? '');
            if ($name === '' && $ph === '') { $s++; continue; }
            $adr = $g('adr'); $city = $g('city') ?: (preg_match('/^(?:Нова Пошта\s+)?([^,\d]{2,40}),/u', $adr, $m) ? trim($m[1]) : '');
            $v = ['address' => s($adr ?: ($g('np') !== '' ? 'Нова Пошта №' . $g('np') : '')), 'city' => s($city, 120), 'email' => s($g('mail'), 120), 'note' => s($g('note'), 5000), 'source' => s($g('src'), 40), 'phone2' => s(isset($phs[1]) ? phoneF($phs[1]) : '', 40)];
            $bal = Prom::sum($g('bal')); $at = Sheet::date($g('at')) ?? now(); $sup = preg_match('/^(так|yes|1)$/iu', $g('sup'));
            $by = $org !== '' ? Db::one('SELECT * FROM contacts WHERE is_supplier=1 AND name IN(?,?) LIMIT 1', [$org, $name]) : Db::one('SELECT * FROM contacts WHERE is_supplier=1 AND is_client=0 AND name=? LIMIT 1', [$name]);
            $x = $by ?? ($ph !== '' ? Db::one('SELECT * FROM contacts WHERE phone_n=? LIMIT 1', [$ph]) : Db::one('SELECT * FROM contacts WHERE name=? LIMIT 1', [$name]));
            if ($x && ($x['is_supplier'] || $sup) && $I['bal'] >= 0 && $g('bal') !== '' && $x['debt0'] === null) Db::update('contacts', (int)$x['id'], ['debt0' => -$bal]); // мінус у RO App: винні ми
            if ($x) { $v = array_filter($v, fn($q, $k) => $q !== '' && (string)$x[$k] === '', ARRAY_FILTER_USE_BOTH) + ['balance0' => $bal, 'created_at' => min($at, $x['created_at'])]; if ($sup) $v['is_supplier'] = 1; Db::update('contacts', $x['id'], $v); $u++; }
            else { Db::insert('contacts', $v + ['name' => $name ?: phoneF($ph), 'phone' => $ph ? phoneF($ph) : '', 'phone_n' => $ph, 'is_client' => 1, 'is_supplier' => $sup ? 1 : 0, 'balance0' => $bal, 'debt0' => $sup && $g('bal') !== '' ? -$bal : null, 'created_at' => $at]); $a++; }
        }
        return ['added' => $a, 'updated' => $u, 'skipped' => $s];
    }
    private static function stock(array $rows, callable $c): array {
        $I = ['sku' => $c('^артикул', '^sku'), 'code' => $c('внутрішній код', '^code'), 'mcode' => $c('код виробника'), 'bar' => $c('штрихкод', 'barcode'), 'name' => $c('найменування', '^name'), 'cat' => $c('категорія', 'category'), 'descr' => $c('^опис', 'description'), 'qty' => $c('^залишок', 'in stock', 'qty'), 'p2' => $c('оптова', 'wholesale'), 'p' => $c('роздрібна', 'retail')];
        $G = []; $s = 0; $dup = 0;
        foreach ($rows as $r) {
            $g = fn(string $k) => $I[$k] >= 0 ? trim($r[$I[$k]] ?? '') : ''; $sku = $g('sku'); $name = preg_replace('/\s+/u', ' ', $g('name'));
            if ($sku === '' && $name === '') { $s++; continue; }
            $key = skuN($sku) ?: "n:$name"; $q = Prom::sum($g('qty'));
            if (!isset($G[$key])) { $G[$key] = ['sku' => $sku, 'name' => $name, 'code' => $g('code') ?: $g('mcode'), 'barcode' => $g('bar'), 'category' => $g('cat'), 'note' => $g('descr'), 'qty' => $q, 'price' => Prom::sum($g('p')), 'price2' => Prom::sum($g('p2'))]; continue; }
            $x = &$G[$key]; $dup++; $x['qty'] += $q; // той самий артикул заведено двічі: залишки складаємо, лишаємо змістовнішу назву
            if (mb_strlen($name) > mb_strlen($x['name']) && skuN($name) !== $key || skuN($x['name']) === $key) $x['name'] = $name;
            foreach (['price', 'price2'] as $k) $x[$k] = max($x[$k], Prom::sum($g($k === 'price' ? 'p' : 'p2'))); unset($x);
        }
        $a = $u = 0; $sum = 0;
        foreach ($G as $key => $x) {
            $n = str_starts_with((string)$key, 'n:') ? '' : (string)$key; if (trim($x['note']) === trim($x['name'])) $x['note'] = '';
            $v = ['sku' => s($x['sku'], 80), 'sku_n' => $n, 'name' => s($x['name'] ?: $x['sku']), 'code' => s($x['code'], 80), 'barcode' => s($x['barcode'], 60), 'category' => s($x['category'], 120), 'note' => s($x['note'], 5000)];
            $o = $n !== '' ? Db::one('SELECT id,qty,cost FROM products WHERE sku_n=? ORDER BY active DESC,id LIMIT 1', [$n]) : Db::one("SELECT id,qty,cost FROM products WHERE sku_n='' AND name=? LIMIT 1", [$v['name']]);
            foreach (['price', 'price2'] as $k) if ($x[$k] > 0) $v[$k] = $x[$k];
            if ($o) { Db::update('products', $o['id'], array_filter($v, fn($q) => $q !== '')); $id = (int)$o['id']; $u++; } else { $id = Db::insert('products', $v + ['created_at' => now()]); $a++; }
            $diff = round($x['qty'] - (float)($o['qty'] ?? 0), 2); $sum += $x['qty'];
            if ($diff != 0) Products::move($id, $diff, 'fix', ['note' => 'Перенесення залишку з RO App', 'cost' => $o['cost'] ?? 0]);
        }
        return ['added' => $a, 'updated' => $u, 'skipped' => $s, 'info' => "на складі " . rtrim(rtrim(number_format($sum, 2, ',', ' '), '0'), ',') . " шт" . ($dup ? ", об’єднано повторів артикула: $dup" : '')];
    }
    private static function receipts(array $rows, callable $c): array {
        $I = ['num' => $c('оприбуткування №', 'receipt'), 'at' => $c('дата створення', 'created'), 'by' => $c('^створив', 'created by'), 'sup' => $c('^постачальник$', '^supplier'), 'inv' => $c('накладна', 'invoice'), 'cat' => $c('категорія', 'category'), 'code' => $c('внутрішній код'), 'sku' => $c('^артикул', '^sku'), 'name' => $c('найменування', '^name'), 'qty' => $c('^кількість', 'qty|quantity'), 'price' => $c('^ціна', 'price'), 'sum' => $c('^[cс]ума', 'amount|total')];
        $by = []; foreach ($rows as $r) if (($n = (int)preg_replace('/\D/', '', $r[$I['num']] ?? '')) > 0) $by[$n][] = $r;
        ksort($by); $a = $s = 0; $total = 0; $cost = [];
        foreach ($by as $num => $rs) {
            $g = fn(array $r, string $k) => $I[$k] >= 0 ? trim($r[$I[$k]] ?? '') : ''; $r = $rs[0];
            if ($x = Db::one('SELECT id,legacy FROM receipts WHERE num=?', [$num])) { if ($x['legacy']) { $s++; continue; } Db::update('receipts', $x['id'], ['num' => max(array_key_last($by), (int)Db::val('SELECT MAX(num) FROM receipts')) + 1]); }
            $at = Sheet::date($g($r, 'at')) ?? now(); $sup = RoMap::supplier($g($r, 'sup')); $sum = 0;
            $id = Db::insert('receipts', ['num' => $num, 'supplier_id' => $sup, 'invoice' => s($g($r, 'inv'), 60), 'user_id' => RoMap::user($g($r, 'by')), 'legacy' => 1, 'created_at' => $at]);
            foreach ($rs as $l) {
                $sku = s($g($l, 'sku'), 80); $q = Prom::sum($g($l, 'qty')) ?: 1; $p = Prom::sum($g($l, 'price')); $pid = Products::ensure($sku, s($g($l, 'name')) ?: $sku, 0, $p, $sup);
                Db::insert('receipt_items', ['receipt_id' => $id, 'product_id' => $pid, 'qty' => $q, 'price' => $p]); $sum += $q * $p;
                if ($p > 0) $cost[$pid] = [$p, $sup, $g($l, 'cat')];
            }
            Db::update('receipts', $id, ['total' => round($sum, 2)]); $total += $sum; $a++;
        }
        foreach ($cost as $pid => [$p, $sup, $cat]) Db::run("UPDATE products SET cost=IF(cost=0,?,cost), supplier_id=COALESCE(supplier_id,?), category=IF(category='',?,category) WHERE id=?", [$p, $sup, s($cat, 120), $pid]);
        self::fixPays();
        return ['added' => $a, 'updated' => 0, 'skipped' => $s, 'info' => 'на суму ' . money(round($total, 2))];
    }
    /** Повернення постачальникам: ті самі приходи, але з мінусом; номер від'ємний, щоб не збігся з приходом. Залишки не змінює, бо вони перенесені вже після повернень. */
    private static function supreturns(array $rows, callable $c): array {
        $I = ['num' => $c('повернення[^|]*№|№[^|]*повернення|^№', 'return'), 'at' => $c('дата створення|^створено|^дата', 'created|date'), 'by' => $c('^створив|працівник', 'created by'), 'sup' => $c('^постачальник', '^supplier'), 'inv' => $c('накладна', 'invoice'), 'sku' => $c('^артикул', '^sku'), 'name' => $c('найменування|^назва|^товар', '^name|product'), 'qty' => $c('^кількість|^к-сть', 'qty|quantity'), 'price' => $c('^ціна|собіварт', 'price|cost'), 'sum' => $c('^[cс]ума', 'amount|total'), 'com' => $c('комент|причин|примітк', 'comment|reason')];
        if ($I['num'] < 0 || $I['sup'] < 0) throw new UserError('У файлі повернень не знайдено номер або постачальника');
        $by = []; foreach ($rows as $r) if (($n = (int)preg_replace('/\D/', '', $r[$I['num']] ?? '')) > 0) $by[$n][] = $r;
        ksort($by); $a = $s = 0; $total = 0;
        foreach ($by as $num => $rs) {
            $g = fn(array $r, string $k) => $I[$k] >= 0 ? trim($r[$I[$k]] ?? '') : ''; $r = $rs[0];
            if (Db::val('SELECT 1 FROM receipts WHERE num=?', [-$num])) { $s++; continue; }
            $id = Db::insert('receipts', ['num' => -$num, 'supplier_id' => RoMap::supplier($g($r, 'sup')), 'invoice' => s($g($r, 'inv'), 60), 'note' => s($g($r, 'com')) ?: 'Повернення постачальнику', 'user_id' => RoMap::user($g($r, 'by')), 'legacy' => 1, 'created_at' => Sheet::date($g($r, 'at')) ?? now()]); $sum = 0;
            foreach ($rs as $l) {
                $q = abs(Prom::sum($g($l, 'qty'))) ?: 1; $p = abs(Prom::sum($g($l, 'price'))); $x = abs(Prom::sum($g($l, 'sum'))); if (!$p && $x) $p = round($x / $q, 2); $sum += $x ?: $q * $p; $sku = s($g($l, 'sku'), 80); $nm = s($g($l, 'name')) ?: $sku;
                if ($nm !== '') Db::insert('receipt_items', ['receipt_id' => $id, 'product_id' => Products::ensure($sku, $nm, 0, $p), 'qty' => -$q, 'price' => $p]);
            }
            Db::update('receipts', $id, ['total' => -round($sum, 2)]); $total += $sum; $a++;
        }
        self::fixPays();
        return ['added' => $a, 'updated' => 0, 'skipped' => $s, 'info' => 'на суму ' . money(round($total, 2))];
    }
    /** Виплати RO App тим, хто виявився постачальником, це оплата товару, а не витрата. */
    static function fixPays(): void { Db::run("UPDATE money m JOIN contacts c ON c.id=m.contact_id AND c.is_supplier=1 AND c.is_client=0 SET m.kind='supplier' WHERE m.ext IS NOT NULL AND m.order_id IS NULL AND m.kind IN('expense','income')"); }
    static function have(): array {
        $v = fn(string $q) => (int)Db::val($q);
        return ['contacts' => $v('SELECT COUNT(*) FROM contacts WHERE is_client=1'), 'suppliers' => $v('SELECT COUNT(*) FROM contacts WHERE is_supplier=1'), 'products' => $v('SELECT COUNT(*) FROM products'), 'receipts' => $v('SELECT COUNT(*) FROM receipts WHERE legacy=1 AND num>0'), 'returns' => $v('SELECT COUNT(*) FROM receipts WHERE legacy=1 AND num<0'), 'orders' => $v('SELECT COUNT(*) FROM orders WHERE legacy=1'), 'ttn' => $v("SELECT COUNT(*) FROM orders WHERE legacy=1 AND ttn<>''"), 'raw' => $v("SELECT COUNT(*) FROM ro_raw WHERE kind='orders'"), 'money' => $v('SELECT COUNT(*) FROM money WHERE ext IS NOT NULL'), 'suppays' => $v("SELECT COUNT(*) FROM money WHERE ext IS NOT NULL AND kind='supplier'")];
    }
    private static function orders(array $rows, callable $c): array {
        $map = []; foreach (['num' => ['№ замовлення|^замовлення$|номер', '^order'], 'date' => ['створено|дата створення|^дата', 'created'], 'status' => ['^статус', 'status'], 'client' => ['^клієнт', '^client'], 'phone' => ['телефон', 'phone'], 'item' => ['товар|послуг|найменув', 'product'], 'sku' => ['артикул', 'sku'], 'qty' => ['кільк', 'qty'], 'price' => ['^ціна', '^price'], 'total' => ['сума|всього|вартість|разом', 'total|amount'], 'paid' => ['оплачено|сплачено', 'paid'], 'cost' => ['собіварт|витрат', 'cost'], 'profit' => ['прибут', 'profit'], 'source' => ['utm source|джерело', 'utm source'], 'manager' => ['менеджер|^створив', 'manager'], 'address' => ['адрес', 'address'], 'note' => ['примітк|нотат|коментар', 'note']] as $k => $re) if (($i = $c(...$re)) >= 0) $map[$k] = $i;
        if (!isset($map['num'])) throw new UserError('У файлі замовлень не знайдено колонку з номером');
        $g = fn(array $r, string $k) => isset($map[$k]) ? trim($r[$map[$k]] ?? '') : '';
        return Import::orders($rows, $g, $map, []);
    }
    private static function money(array $rows, callable $c, array $d): array {
        $acc = Money::account((int)($d['account_id'] ?? 0)); $I = ['at' => $c('дата', 'date'), 'cl' => $c('клієнт', 'client'), 'pos' => $c('позиція', 'item'), 'com' => $c('комент', 'comment'), 'tag' => $c('^тег', '^tag'), 'sum' => $c('^сума', 'amount')];
        $a = $s = 0; $seen = [];
        foreach ($rows as $r) {
            $g = fn(string $k) => $I[$k] >= 0 ? trim($r[$I[$k]] ?? '') : ''; $v = Prom::sum($g('sum')); $at = Sheet::date($g('at'));
            if ($v == 0 || !$at) { $s++; continue; }
            $h = substr(sha1($acc['id'] . '|' . implode('|', $r)), 0, 30); $k = $seen[$h] = ($seen[$h] ?? 0) + 1; $ext = "f:$h:$k";
            if (Db::val('SELECT 1 FROM money WHERE ext=?', [$ext])) { $s++; continue; }
            $o = preg_match('/(?:замовлення|order)\D{0,4}[A-ZА-Я]{0,3}(\d+)/iu', $g('pos') . ' ' . $g('com'), $m) ? Db::one('SELECT id,client_id FROM orders WHERE num=?', [(int)$m[1]]) : null;
            $cid = $o['client_id'] ?? (($n = s($g('cl'), 190)) !== '' ? Db::val('SELECT id FROM contacts WHERE name=? LIMIT 1', [$n]) : null);
            Db::insert('money', ['account_id' => $acc['id'], 'amount' => $v, 'kind' => $o ? 'order' : (preg_match('/переміщ|переказ між|transfer/iu', $g('pos')) ? 'transfer' : ($v > 0 ? 'income' : 'expense')), 'category' => s($g('tag') ?: ($g('pos') ?: 'RO App'), 80), 'order_id' => $o['id'] ?? null, 'contact_id' => $cid, 'note' => s(trim($g('pos') . ' ' . $g('com'))), 'created_at' => $at, 'ext' => $ext]); $a++;
            if ($o) RoApi::settle((int)$o['id']);
        }
        return ['added' => $a, 'updated' => 0, 'skipped' => $s];
    }
}

final class RoApi {
    const PLAN = [['employees', '/company/employees', 'Працівники'], ['ostatus', '/orders/statuses', 'Статуси'], ['cats', '/finance/cashflow-categories', 'Статті витрат'], ['accounts', '/finance/accounts', 'Каси'], ['orgs', '/contacts/organizations', 'Організації'], ['people', '/contacts/people', 'Контакти'], ['orders', '/orders', 'Замовлення'], ['sales', '/sales', 'Продажі'], ['leads', '/inquiries', 'Звернення'], ['tx', '', 'Рух грошей'], ['items', '', 'Товари замовлень']];
    private static float $last = 0;
    private static function get(string $path, array $q = []): array {
        for ($i = 0; $i < 6; $i++) {
            $w = 0.36 - (microtime(true) - self::$last); if ($w > 0) usleep((int)($w * 1e6)); self::$last = microtime(true); // не більше 3 запитів за секунду
            $r = httpJson((cfg('ro_url') ?: 'https://api.roapp.io/v2') . $path . ($q ? '?' . http_build_query($q) : ''), null, ['Authorization: Bearer ' . Set::get('ro_key', '')], 40);
            if ($r['code'] === 429 || $r['code'] >= 500) { sleep(min(8, $i + 1)); continue; }
            if ($r['code'] === 401 || ($r['code'] === 403 && stripos($r['raw'], 'token') !== false)) throw new UserError('RO App не прийняв ключ. Скопіюйте його ще раз: Налаштування → API.');
            if ($r['code'] === 402) throw new UserError('RO App закрив доступ: підписка не оплачена.');
            return $r;
        }
        throw new UserError('RO App перевантажений, продовжу пізніше');
    }
    static function rows(array $j): array { $d = array_key_exists('data', $j) ? $j['data'] : $j; return is_array($d) && array_is_list($d) ? array_values(array_filter($d, 'is_array')) : []; }
    private static function put(string $k, int $id, array $row, int $parent = 0): void {
        $j = json_encode($row, JSON_UNESCAPED_UNICODE);
        $old = Db::one('SELECT id,json FROM ro_raw WHERE kind=? AND ext_id=? AND parent=?', [$k, $id, $parent]);
        if (!$old) Db::insert('ro_raw', ['kind' => $k, 'ext_id' => $id, 'parent' => $parent, 'json' => $j]);
        elseif ($old['json'] !== $j) { Db::update('ro_raw', $old['id'], ['json' => $j]); if ($k === 'orders') Db::run("DELETE FROM ro_raw WHERE kind='items' AND ext_id=?", [$id]); }
    }
    static function state(): array {
        $s = Set::get('ro_state') ?: ['on' => false, 'i' => 0, 'page' => 1, 'sub' => 0, 'err' => [], 'fin' => ''];
        $n = []; foreach (Db::all('SELECT kind,COUNT(*) n FROM ro_raw GROUP BY kind') as $r) $n[$r['kind']] = (int)$r['n'];
        $k = Set::get('ro_key', '');
        return $s + ['counts' => $n, 'names' => array_column(self::PLAN, 2, 0), 'phase' => self::PLAN[$s['i']][0] ?? '', 'key' => $k ? '••••' . substr($k, -4) : '', 'applied' => Set::get('ro_applied')];
    }
    static function start(array $d): array {
        Auth::need('settings');
        if (($k = s($d['key'] ?? '', 300)) !== '' && !str_starts_with($k, '••••')) Set::put('ro_key', $k);
        if (!Set::get('ro_key')) throw new UserError('Вставте ключ API з RO App');
        if (self::get('/company')['code'] >= 400) throw new UserError('RO App не відповів на запит. Перевірте ключ.');
        $s = Set::get('ro_state');
        if (empty($s) || !empty($s['fin']) || !empty($d['again'])) $s = ['i' => 0, 'page' => 1, 'sub' => 0, 'err' => [], 'fin' => ''];
        Set::put('ro_state', ['on' => true] + $s);
        return self::state();
    }
    static function stop(): array { Auth::need('settings'); Set::put('ro_state', ['on' => false] + (Set::get('ro_state') ?: [])); return self::state(); }
    static function forget(): array { Auth::need('settings'); Set::put('ro_key', ''); self::stop(); return self::state(); }
    /** Працює до $sec секунд і запам'ятовує, де зупинився: можна закрити сторінку, далі продовжить cron. */
    static function step(int $sec = 18): array {
        $s = Set::get('ro_state');
        if (empty($s['on'])) return self::state();
        if (!Db::val("SELECT GET_LOCK('vmcrm_ro',0)")) return self::state();
        $end = microtime(true) + $sec;
        try {
            while (microtime(true) < $end && isset(self::PLAN[$s['i']])) {
                [$k, $path] = self::PLAN[$s['i']]; $next = false;
                if ($k === 'items') {
                    $id = (int)Db::val("SELECT o.ext_id FROM ro_raw o LEFT JOIN ro_raw i ON i.kind='items' AND i.ext_id=o.ext_id WHERE o.kind='orders' AND i.id IS NULL ORDER BY o.ext_id DESC LIMIT 1");
                    if (!$id) $next = true;
                    else { $r = self::get("/orders/$id/items"); self::put('items', $id, $r['code'] < 400 ? self::rows($r['json']) : []); }
                } else {
                    $parent = 0; $q = ['page' => $s['page']];
                    if ($k === 'tx') { $parent = (int)Db::val("SELECT ext_id FROM ro_raw WHERE kind='accounts' AND ext_id>? ORDER BY ext_id LIMIT 1", [$s['sub']]); $path = "/finance/accounts/$parent/transactions"; }
                    if ($k === 'tx' && !$parent) $next = true;
                    else {
                        $r = self::get($path, $q);
                        if ($r['code'] >= 400) { $s['err'][] = "$k: {$r['code']} " . s($r['raw'], 160); $rows = []; $cnt = 0; } else { $rows = self::rows($r['json']); $cnt = (int)($r['json']['count'] ?? 0); }
                        $new = 0;
                        foreach ($rows as $n => $x) { $id = (int)($x['id'] ?? 0) ?: (int)sprintf('%u', crc32(json_encode($x))); if (!Db::val('SELECT 1 FROM ro_raw WHERE kind=? AND ext_id=? AND parent=?', [$k, $id, $parent])) $new++; self::put($k, $id, $x, $parent); }
                        $paged = !in_array($k, ['employees', 'ostatus', 'cats', 'accounts'], true);
                        if ($paged && count($rows) && ($cnt ? $s['page'] * 50 < $cnt : count($rows) >= 50) && $s['page'] < 5000) $s['page']++;
                        elseif ($k === 'tx') { $s['sub'] = $parent; $s['page'] = 1; } else $next = true;
                    }
                }
                if ($next) { $s['i']++; $s['page'] = 1; $s['sub'] = 0; }
                $cur = json_decode((string)Db::val("SELECT v FROM settings WHERE k='ro_state'"), true); $s['on'] = !empty($cur['on']); Set::put('ro_state', $s); if (!$s['on']) break;
            }
            if (!empty($s['on']) && !isset(self::PLAN[$s['i']])) { $s['on'] = false; $s['fin'] = now(); Set::put('ro_state', $s); }
        } finally { Db::val("SELECT RELEASE_LOCK('vmcrm_ro')"); }
        return self::state();
    }

    // ——— розбір завантаженого
    static function pick(array $a, string ...$paths) {
        foreach ($paths as $p) { $v = $a; foreach (explode('.', $p) as $k) { if (!is_array($v) || !array_key_exists($k, $v)) { $v = null; break; } $v = $v[$k]; } if ($v !== null && $v !== '' && $v !== []) return $v; }
        return null;
    }
    static function at($v): ?string {
        if ($v === null || $v === '') return null;
        if (is_numeric($v)) return date('Y-m-d H:i:s', (int)($v > 1e11 ? $v / 1000 : $v));
        $t = strtotime((string)$v); return $t ? date('Y-m-d H:i:s', $t) : null;
    }
    private static function txt($v): string { return is_array($v) ? (string)(self::pick($v, 'name', 'title', 'full_name', 'value') ?? trim(($v['first_name'] ?? '') . ' ' . ($v['last_name'] ?? ''))) : trim((string)$v); }
    private static function all(string $k): iterable {
        $last = 0;
        do { $r = Db::all('SELECT id,ext_id,parent,json FROM ro_raw WHERE kind=? AND id>? ORDER BY id LIMIT 500', [$k, $last]); foreach ($r as $x) { $last = $x['id']; yield $x['ext_id'] => [json_decode($x['json'], true) ?: [], (int)$x['parent']]; } } while (count($r) === 500);
    }
    private static function order(array $o): array {
        $m = self::pick($o, 'manager', 'manager_id');
        return ['num' => (int)preg_replace('/\D/', '', self::txt(self::pick($o, 'number', 'id_label', 'document_number', 'doc_number', 'name', 'label') ?? '')), 'status' => self::pick($o, 'status.name', 'status_name', 'status.title', 'status.id', 'status_id', 'status'), 'at' => self::at(self::pick($o, 'created_at', 'created')), 'closed' => self::at(self::pick($o, 'closed_at', 'done_at', 'modified_at')),
            'client_id' => (int)(is_array($c = self::pick($o, 'client', 'client_id')) ? ($c['id'] ?? 0) : $c), 'client' => is_array($o['client'] ?? null) ? $o['client'] : [], 'manager' => is_array($m) ? self::txt($m) : (int)$m, 'total' => self::pick($o, 'total', 'total_amount', 'price', 'amount', 'sum', 'total_price'), 'paid' => self::pick($o, 'paid', 'payed', 'paid_amount', 'amount_paid'),
            'source' => self::txt(self::pick($o, 'ad_campaign', 'utm_source', 'marketing_source', 'ad_campaign_name') ?? ''), 'note' => self::txt(self::pick($o, 'manager_notes', 'notes') ?? ''), 'client_note' => self::txt(self::pick($o, 'malfunction') ?? ''), 'resume' => self::txt(self::pick($o, 'resume', 'engineer_notes') ?? ''), 'car' => self::txt(self::pick($o, 'asset') ?? '')];
    }
    /** Чи зрозуміли ми відповідь RO App. Якщо ні, показуємо лише назви полів, без даних клієнтів. */
    static function check(): array {
        Auth::need('settings'); $bad = []; $n = 0; $shape = [];
        $sh = function ($v) use (&$sh) { if (!is_array($v)) return gettype($v); if (array_is_list($v)) return $v ? [$sh($v[0])] : []; return array_map($sh, $v); };
        foreach (['orders', 'items', 'tx', 'accounts', 'people', 'orgs', 'employees', 'leads'] as $k) if ($j = Db::val("SELECT json FROM ro_raw WHERE kind=? AND json NOT IN('[]','{}') ORDER BY id DESC LIMIT 1", [$k])) $shape[$k] = $sh(json_decode($j, true));
        foreach (Db::all("SELECT json FROM ro_raw WHERE kind='orders' ORDER BY id DESC LIMIT 60") as $r) { $o = self::order(json_decode($r['json'], true) ?: []); $n++; foreach (['num' => 'номер', 'status' => 'статус', 'at' => 'дата', 'client_id' => 'клієнт'] as $k => $t) if (!$o[$k]) $bad[$t] = ($bad[$t] ?? 0) + 1; }
        $bad = array_filter($bad, fn($x) => $x > $n / 2);
        foreach (Db::all("SELECT json FROM ro_raw WHERE kind='tx' ORDER BY id DESC LIMIT 30") as $r) if (!self::tx(json_decode($r['json'], true) ?: [])['amount']) { $bad['сума оплати'] = 1; break; }
        return ['ok' => $n > 0 && !$bad, 'bad' => array_keys($bad), 'shape' => json_encode($shape, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)];
    }
    private static function tx(array $t): array {
        $a = Prom::sum(self::pick($t, 'amount', 'value', 'sum', 'direct_amount') ?? 0); $dir = mb_strtolower(self::txt(self::pick($t, 'direction', 'type', 'category.direction', 'cashflow_item.type', 'cashflow_category.direction') ?? ''));
        if ($a > 0 && preg_match('/expens|outcome|outgo|витрат|^out/', $dir)) $a = -$a;
        $doc = self::pick($t, 'related_document', 'document', 'rel_obj', 'object') ?? []; $type = mb_strtolower(self::txt(is_array($doc) ? ($doc['type'] ?? '') : ''));
        return ['amount' => $a, 'at' => self::at(self::pick($t, 'created_at', 'custom_created_at', 'created')), 'cat' => self::txt(self::pick($t, 'category', 'cashflow_category', 'cashflow_item', 'category_id') ?? ''), 'note' => self::txt(self::pick($t, 'description', 'comment') ?? ''), 'client' => (int)(is_array($c = self::pick($t, 'client', 'counterparty', 'supplier', 'contact', 'organization', 'company', 'person', 'contractor', 'payer', 'recipient', 'client_id', 'supplier_id', 'contact_id', 'organization_id', 'person_id', 'counterparty_id')) ? ($c['id'] ?? 0) : $c), 'order' => (int)(self::pick($t, 'order_id', 'order.id') ?? (is_array($doc) && ($type === '' || str_contains($type, 'order')) ? ($doc['id'] ?? 0) : 0)), 'by' => self::txt(self::pick($t, 'created_by', 'employee', 'cashier') ?? ''), 'transfer' => (bool)preg_match('/transfer|переміщ|переказ/iu', $dir . ' ' . self::txt(self::pick($t, 'category', 'cashflow_item') ?? ''))];
    }
    /** Закрите перенесене замовлення вважаємо оплаченим, навіть якщо оплату в RO App не прив'язали. */
    static function settle(int $id): void {
        $o = Db::one('SELECT o.total,o.paid0,o.legacy,s.code FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.id=?', [$id]); if (!$o || !$o['legacy']) return;
        $m = (float)Db::val("SELECT COALESCE(SUM(amount),0) FROM money WHERE order_id=? AND kind='order'", [$id]);
        $p0 = $o['code'] === 'done' ? round($o['total'] - $m, 2) : 0; Db::update('orders', $id, ['paid0' => $p0, 'paid' => round($p0 + $m, 2)]);
    }
    static function apply(): array {
        Auth::need('settings'); @set_time_limit(900); @ini_set('memory_limit', '512M');
        $c = self::check(); if (!$c['ok']) throw new UserError('Не всі дані RO App зрозумілі: ' . implode(', ', $c['bad']) . '. Скопіюйте «Структуру» і надішліть розробнику.');
        $r = Db::tx(function () {
            $n = ['contacts' => 0, 'orders' => 0, 'updated' => 0, 'kept' => 0, 'money' => 0, 'leads' => 0]; $emp = $cid = $stn = $cat = []; $lost = 0;
            foreach (self::all('employees') as $id => [$e]) $emp[$id] = self::txt($e);
            foreach (self::all('ostatus') as $id => [$e]) $stn[$id] = self::txt($e);
            foreach (self::all('cats') as $id => [$e]) $cat[$id] = self::txt($e);
            foreach (['orgs', 'people'] as $k) foreach (self::all($k) as $id => [$p]) { $cid[$id] = self::contact((int)$id, $p, $k === 'orgs'); $n['contacts']++; }
            $items = []; $oid = [];
            foreach (self::all('orders') as $rid => [$raw]) {
                $o = self::order($raw); if (!$o['num']) { $lost++; continue; }
                $ex = Db::one("SELECT id,ver,legacy FROM orders WHERE ext_cab='ro' AND ext_id=?", [(string)$rid]);
                if ($ex && $ex['ver'] > 1) { $oid[$rid] = (int)$ex['id']; $n['kept']++; continue; } // уже працюють у CRM: не затираємо
                $stName = is_numeric($o['status']) ? ($stn[(int)$o['status']] ?? '') : self::txt($o['status']); $code = Import::statusCode($stName); $closed = in_array($code, ['done', 'refused'], true);
                $cl = $cid[$o['client_id']] ?? ($o['client'] ? ($cid[$o['client_id']] = self::contact($o['client_id'], $o['client'], false)) : null);
                $its = []; foreach (json_decode((string)Db::val("SELECT json FROM ro_raw WHERE kind='items' AND ext_id=?", [$rid]), true) ?: [] as $k => $i) {
                    $q = Prom::sum(self::pick($i, 'quantity', 'amount') ?? 1) ?: 1; $pr = Prom::sum($i['price'] ?? 0); $ds = Prom::sum(self::pick($i, 'discount.amount', 'discount_value') ?? 0); if (!$ds && ($pc = (float)(self::pick($i, 'discount.percentage') ?? 0))) $ds = $pr * $q * $pc / 100;
                    $sku = s(self::pick($i, 'entity.sku', 'entity.code', 'sku', 'article', 'code') ?? '', 80); $nm = s(self::pick($i, 'entity.title', 'entity.name', 'title', 'name') ?? '') ?: 'Товар';
                    $its[] = ['name' => $nm, 'sku' => $sku, 'qty' => $q, 'price' => round($pr - $ds / $q, 2), 'cost' => Prom::sum($i['cost'] ?? 0), 'ret' => !empty($i['is_refunded']) ? $q : 0, 'sort' => $k, 'buy' => 'stock', 'product_id' => $sku !== '' ? Db::val('SELECT id FROM products WHERE sku_n=? ORDER BY active DESC,id LIMIT 1', [skuN($sku)]) : null];
                }
                $sum = round(array_sum(array_map(fn($i) => ($i['qty'] - $i['ret']) * $i['price'], $its)), 2); $cost = round(array_sum(array_map(fn($i) => ($i['qty'] - $i['ret']) * $i['cost'], $its)), 2); $disc = 0;
                if ($its && $o['total'] !== null && ($tt = Prom::sum($o['total'])) > 0 && $sum - $tt > 0.009) { $disc = round($sum - $tt, 2); $sum = $tt; } // знижка на все замовлення
                if (!$its) { $sum = Prom::sum($o['total'] ?? 0); $its = [['name' => 'Товари не вказано в RO App', 'sku' => '', 'qty' => 1, 'price' => $sum, 'cost' => 0, 'sort' => 0, 'buy' => 'stock', 'product_id' => null]]; }
                $adr = $cl ? Db::one('SELECT city,address FROM contacts WHERE id=?', [$cl]) : null; if (($da = self::txt(self::pick($raw, 'delivery_address.address', 'delivery_address') ?? '')) !== '') $adr = ['city' => $adr['city'] ?? '', 'address' => s($da)]; $mg = is_int($o['manager']) ? ($emp[$o['manager']] ?? '') : $o['manager'];
                $v = ['status_id' => (int)Orders::byCode($code)['id'], 'status_at' => $o['closed'] ?? $o['at'] ?? now(), 'client_id' => $cl, 'manager_id' => RoMap::user($mg), 'source' => s($o['source'], 40), 'car' => s($o['car'], 190), 'note' => s(trim($o['note'] . ($o['resume'] ? "\n" . $o['resume'] : '')), 5000), 'client_note' => s($o['client_note'], 5000), 'ship_city' => $adr['city'] ?? '', 'ship_wh' => $adr['address'] ?? '', 'total' => $sum, 'discount' => $disc, 'cost' => $cost, 'profit' => $code === 'refused' ? 0 : round($sum - $cost, 2), 'legacy' => 1, 'created_at' => $o['at'] ?? now(), 'updated_at' => now(), 'closed_at' => $closed ? ($o['closed'] ?? $o['at'] ?? now()) : null];
                if ($ex) { $id = (int)$ex['id']; Db::update('orders', $id, $v); Db::run('DELETE FROM order_items WHERE order_id=?', [$id]); $n['updated']++; }
                else {
                    $same = Db::one('SELECT id,legacy,ver FROM orders WHERE num=?', [$o['num']]);
                    if ($same && $same['legacy']) { $id = (int)$same['id']; Db::update('orders', $id, $v + ['ext_cab' => 'ro', 'ext_id' => (string)$rid]); Db::run('DELETE FROM order_items WHERE order_id=?', [$id]); $n['updated']++; }
                    else { if ($same) Db::update('orders', $same['id'], ['num' => max(Orders::nextNum(), 100000)]); $id = Db::insert('orders', $v + ['num' => $o['num'], 'ext_cab' => 'ro', 'ext_id' => (string)$rid]); Db::insert('events', ['order_id' => $id, 'kind' => 'log', 'text' => "Перенесено з RO App, статус «{$stName}»", 'created_at' => $v['created_at']]); $n['orders']++; }
                }
                foreach ($its as $i) Db::insert('order_items', $i + ['order_id' => $id]);
                $oid[$rid] = $id;
            }
            // замовлення, створені в CRM до перенесення, отримують номери після останнього
            foreach (Db::col('SELECT id FROM orders WHERE num>=100000 AND legacy=0 ORDER BY num') as $x) Db::update('orders', (int)$x, ['num' => (int)Db::val('SELECT MAX(num) FROM orders WHERE num<100000') + 1]);
            $acc = [];
            foreach (self::all('accounts') as $id => [$a]) { $nm = s(self::txt($a), 80) ?: "Каса $id"; $x = Db::val('SELECT id FROM accounts WHERE name=? LIMIT 1', [$nm]); $pm = (string)self::pick($a, 'payment_method', 'type'); $acc[$id] = $x ? (int)$x : Db::insert('accounts', ['name' => $nm, 'kind' => str_contains($pm, 'cashless') || str_contains($pm, 'virtual') ? 'bank' : (str_contains($pm, 'card') ? 'card' : 'cash'), 'sort' => 10]); }
            foreach (self::all('tx') as $tid => [$raw, $pa]) {
                if (!empty($raw['deleted_at'])) { Db::run('DELETE FROM money WHERE ext=?', ["ro:$pa:$tid"]); continue; } // видалені в RO App операції не рахуємо
                $t = self::tx($raw); if (!$t['amount'] || !isset($acc[$pa])) continue;
                $o = $oid[$t['order']] ?? null; $cl = $cid[$t['client']] ?? null; $cn = is_numeric($t['cat']) ? ($cat[(int)$t['cat']] ?? '') : $t['cat'];
                $kind = $o ? 'order' : ($t['transfer'] ? 'transfer' : ($t['amount'] < 0 ? ($cl && Db::val('SELECT is_supplier FROM contacts WHERE id=?', [$cl]) ? 'supplier' : 'expense') : 'income'));
                $v = ['account_id' => $acc[$pa], 'amount' => $t['amount'], 'kind' => $kind, 'category' => self::cat($cn, $t['amount']), 'order_id' => $o, 'contact_id' => $cl, 'note' => s($t['note']), 'user_id' => RoMap::user($t['by']), 'created_at' => $t['at'] ?? now()]; $ext = "ro:$pa:$tid";
                if ($x = Db::val('SELECT id FROM money WHERE ext=?', [$ext])) Db::update('money', (int)$x, $v); else { Db::insert('money', $v + ['ext' => $ext]); $n['money']++; }
            }
            RoFiles::fixPays();
            foreach (self::all('orders') as $rid => [$raw]) if (isset($oid[$rid]) && Db::val('SELECT ver FROM orders WHERE id=?', [$oid[$rid]]) == 1) self::settle($oid[$rid]);
            foreach (self::all('leads') as $lid => [$l]) {
                $tag = "ro:$lid"; if (Db::val('SELECT 1 FROM leads WHERE ext=?', [$tag])) continue;
                $sn = mb_strtolower(self::txt(self::pick($l, 'status') ?? '')); $st = preg_match('/успіш|success/u', $sn) ? 'done' : (preg_match('/дорог|передум|помил|немає|цікав|lost|drop/u', $sn) ? 'lost' : (preg_match('/робот|недозв|вайбер/u', $sn) ? 'work' : (preg_match('/подум|чекає/u', $sn) ? 'think' : 'new')));
                $x = self::pick($l, 'client') ?? []; $ph = self::pick($l, 'client_phone', 'phone') ?? (is_array($x) ? self::phone($x) : '');
                Db::insert('leads', ['name' => s(self::txt(self::pick($l, 'client_name', 'client', 'name') ?? ''), 190), 'phone' => phoneF(is_array($ph) ? '' : $ph), 'text' => s(self::txt(self::pick($l, 'comment', 'description', 'notes') ?? ''), 5000), 'source' => s(self::txt(self::pick($l, 'ad_campaign', 'utm_source') ?? ''), 40), 'status' => $st, 'reason' => $st === 'lost' ? s(self::txt(self::pick($l, 'status') ?? ''), 80) : '', 'reminded' => 1, 'ext' => $tag, 'created_at' => self::at(self::pick($l, 'created_at')) ?? now()]); $n['leads']++;
            }
            return $n + ['lost' => $lost];
        });
        $r['ttn'] = self::ttns();
        if (!Set::get('ro_applied')) Set::put('ro_applied', now());
        return $r + self::verify();
    }
    /** Англійські назви статей RO App українською. */
    const CAT = ["Client's payment for service, goods" => 'Оплата від клієнта', 'Payout' => 'Виплата', 'Prepayment' => 'Передоплата', 'Payments to suppliers of goods and spare parts' => 'Оплата постачальнику', 'Clients refund' => 'Повернення клієнту', 'Refunds from the supplier' => 'Повернення від постачальника', 'RO App' => 'Без статті'];
    static function cat(string $c, float $a = 0): string { return s(self::CAT[$c] ?? ($c ?: 'Без статті'), 80); }
    private static function phone(array $p): string { $x = self::pick($p, 'phones', 'phone', 'phone_numbers'); if (is_array($x)) { $x = $x[0] ?? reset($x); if (is_array($x)) $x = self::pick($x, 'phone', 'number', 'value'); } return (string)($x ?? ''); }
    private static function contact(int $rid, array $p, bool $org): int {
        $name = s(trim(preg_replace('/\s+/u', ' ', (string)(self::pick($p, 'name', 'full_name') ?? trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''))))), 190); $raw = self::phone($p); $ph = phoneN($raw); $sup = !empty($p['supplier']) || !empty($p['is_supplier']);
        $x = Db::one('SELECT * FROM contacts WHERE ext=?', ["ro:$rid"]) ?? ($ph !== '' ? Db::one('SELECT * FROM contacts WHERE phone_n=? LIMIT 1', [$ph]) : null) ?? ($org || $ph === '' ? Db::one('SELECT * FROM contacts WHERE name=? ORDER BY is_supplier DESC LIMIT 1', [$name]) : null);
        $v = ['address' => s(self::txt(self::pick($p, 'address') ?? '')), 'email' => s(self::txt(self::pick($p, 'email') ?? ''), 120), 'note' => s(self::txt(self::pick($p, 'notes') ?? ''), 5000), 'source' => s(self::txt(self::pick($p, 'ad_campaign', 'marketing_source') ?? ''), 40), 'phone' => $ph ? phoneF($raw) : '', 'phone_n' => $ph, 'person' => $org ? s(self::txt(self::pick($p, 'contact_person', 'contact_name', 'main_contact', 'person', 'contacts.0') ?? ''), 190) : ''];
        $bal = self::pick($p, 'balance', 'current_balance', 'account_balance'); if (is_numeric($bal)) { if ($x && $x['balance0'] === null) $v['balance0'] = (float)$bal; elseif (!$x) $v['balance0'] = (float)$bal; if ($sup && (!$x || $x['debt0'] === null)) $v['debt0'] = -(float)$bal; }
        if ($x) { $u = array_filter($v, fn($q, $k) => $q !== '' && (string)$x[$k] === '', ARRAY_FILTER_USE_BOTH) + ['ext' => "ro:$rid"]; if ($sup) $u['is_supplier'] = 1; Db::update('contacts', $x['id'], $u); return (int)$x['id']; }
        return Db::insert('contacts', $v + ['name' => $name ?: (phoneF($ph) ?: 'Без імені'), 'is_client' => $sup && $org ? 0 : 1, 'is_supplier' => $sup ? 1 : 0, 'ext' => "ro:$rid", 'created_at' => self::at(self::pick($p, 'created_at')) ?? now()]);
    }
    /** ТТН у RO App пишуть куди завгодно: у відправлення, коментар, окреме поле. Шукаємо сам номер у всіх даних замовлення. */
    static function ttns(): int {
        $n = 0;
        foreach (Db::all("SELECT o.id,o.ext_id FROM orders o WHERE o.ext_cab='ro' AND o.ttn=''") as $o) {
            $j = implode(' ', Db::col("SELECT json FROM ro_raw WHERE ext_id=? AND kind IN('orders','items')", [$o['ext_id']])); $j = preg_replace('/(?<!\d)((?:20[4-9]\d|59\d\d))[ \x{a0}](\d{4})[ \x{a0}](\d{4})[ \x{a0}](\d{2})(?!\d)/u', '$1$2$3$4', $j) ?? $j;
            if (!preg_match_all(NP::TTN, $j, $m)) continue;
            $t = end($m[0]); if (Db::val('SELECT 1 FROM orders WHERE ttn=? LIMIT 1', [$t])) continue;
            Db::update('orders', (int)$o['id'], ['ttn' => $t, 'ship' => 'np']); $n++;
        }
        return $n;
    }
    /** Звірка: скільки було в RO App і скільки стало в CRM. */
    static function verify(): array {
        $raw = fn(string $k) => (int)Db::val('SELECT COUNT(*) FROM ro_raw WHERE kind=?', [$k]); $a = [];
        foreach (self::all('accounts') as $id => [$x]) { $nm = s(self::txt($x), 80); $b = self::pick($x, 'balance', 'total', 'amount'); $a[] = ['name' => $nm, 'ro' => $b === null || is_array($b) ? null : Prom::sum($b), 'crm' => (float)Db::val('SELECT COALESCE(SUM(m.amount),0) FROM money m JOIN accounts c ON c.id=m.account_id WHERE c.name=? AND m.ext LIKE ?', [$nm, 'ro:%'])]; }
        return ['verify' => ['orders' => [$raw('orders'), (int)Db::val("SELECT COUNT(*) FROM orders WHERE ext_cab='ro'")], 'items' => [$raw('orders'), $raw('items')], 'tx' => [(function () { $n = 0; foreach (self::all('tx') as [$x]) if (empty($x['deleted_at'])) $n++; return $n; })(), (int)Db::val("SELECT COUNT(*) FROM money WHERE ext LIKE 'ro:%'")], 'accounts' => $a, 'statuses' => Db::all("SELECT s.name,COUNT(*) n,SUM(o.total) total FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.ext_cab='ro' GROUP BY s.id,s.name,s.sort ORDER BY s.sort")]];
    }
}
