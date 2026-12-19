<?php
// Читання .xlsx / .csv та перенесення даних з RO App або будь-якої таблиці.
final class Sheet {
    static function read(string $f, string $name, int $max = 0): array {
        $sig = (string)file_get_contents($f, false, null, 0, 4);
        if (str_starts_with($sig, "PK")) return self::xlsx($f, $max);
        if (str_starts_with($sig, "\xD0\xCF\x11\xE0")) try { return Xls::read($f, $max); } catch (ValueError | TypeError $e) { throw new UserError('Файл пошкоджено. Відкрийте його в Excel і збережіть як .xlsx.'); }
        return self::csv($f, $max);
    }
    private static function csv(string $f, int $max): array {
        $t = file_get_contents($f);
        if (str_starts_with($t, "\xFF\xFE")) $t = mb_convert_encoding(substr($t, 2), 'UTF-8', 'UTF-16LE');
        elseif (!mb_check_encoding($t, 'UTF-8')) $t = mb_convert_encoding($t, 'UTF-8', 'Windows-1251');
        $t = preg_replace('/^\x{FEFF}/u', '', $t);
        $l = strtok($t, "\n"); $del = ';'; $best = -1;
        foreach ([';', ',', "\t"] as $c) if (substr_count((string)$l, $c) > $best) { $best = substr_count((string)$l, $c); $del = $c; }
        $h = fopen('php://temp', 'r+'); fwrite($h, $t); rewind($h);
        $o = [];
        while (($r = fgetcsv($h, 0, $del, '"', '')) !== false) { if ($r === [null] || implode('', $r) === '') continue; $o[] = array_map(fn($v) => trim((string)$v), $r); if ($max && count($o) >= $max) break; }
        return $o;
    }
    private static function xlsx(string $f, int $max): array {
        $z = new ZipArchive();
        if ($z->open($f) !== true) throw new UserError('Не вдалося відкрити файл');
        $size = 0; for ($i = 0; $i < $z->numFiles; $i++) $size += $z->statIndex($i)['size'];
        if ($size > 400 * 1048576) throw new UserError('Файл завеликий');
        $sh = [];
        if (($x = $z->getFromName('xl/sharedStrings.xml')) !== false) {
            $r = new XMLReader(); $r->XML($x, null, LIBXML_NONET | LIBXML_PARSEHUGE); $cur = null;
            while ($r->read()) {
                if ($r->localName === 'si' && $r->nodeType === XMLReader::ELEMENT) { $cur = ''; if ($r->isEmptyElement) { $sh[] = ''; $cur = null; } }
                elseif ($r->localName === 'si' && $r->nodeType === XMLReader::END_ELEMENT) { $sh[] = $cur; $cur = null; }
                elseif ($r->localName === 'rPh' && $r->nodeType === XMLReader::ELEMENT) $r->next();
                elseif ($cur !== null && $r->localName === 't' && $r->nodeType === XMLReader::ELEMENT) $cur .= $r->readString();
            }
        }
        $path = 'xl/worksheets/sheet1.xml';
        if ($z->locateName($path) === false) for ($i = 0; $i < $z->numFiles; $i++) if (preg_match('~^xl/worksheets/[^/]+\.xml$~', $z->getNameIndex($i))) { $path = $z->getNameIndex($i); break; }
        $x = $z->getFromName($path);
        if ($x === false) throw new UserError('У файлі немає аркуша з даними');
        $r = new XMLReader(); $r->XML($x, null, LIBXML_NONET | LIBXML_PARSEHUGE);
        $o = []; $row = []; $col = 0; $t = ''; $auto = 0;
        while ($r->read()) {
            if ($r->nodeType === XMLReader::ELEMENT) {
                if ($r->localName === 'row') { $row = []; $auto = 0; }
                elseif ($r->localName === 'c') { $ref = $r->getAttribute('r'); $col = $ref ? self::idx($ref) : $auto; $auto = $col + 1; $t = $r->getAttribute('t') ?? ''; }
                elseif ($r->localName === 'v') { $v = $r->readString(); $row[$col] = $t === 's' ? ($sh[(int)$v] ?? '') : $v; }
                elseif ($r->localName === 't' && $t === 'inlineStr') $row[$col] = ($row[$col] ?? '') . $r->readString();
            } elseif ($r->nodeType === XMLReader::END_ELEMENT && $r->localName === 'row' && trim(implode('', $row)) !== '') {
                $line = []; for ($i = 0, $m = max(array_keys($row)); $i <= min($m, 200); $i++) $line[] = trim((string)($row[$i] ?? ''));
                $o[] = $line;
                if ($max && count($o) >= $max) break;
            }
        }
        $z->close();
        return $o;
    }
    private static function idx(string $ref): int { $n = 0; foreach (str_split(preg_replace('/\d+/', '', $ref)) as $c) $n = $n * 26 + ord($c) - 64; return $n - 1; }
    static function date(string $v): ?string {
        $v = trim($v);
        if ($v === '') return null;
        if (preg_match('/^\d{5}(\.\d+)?$/', $v)) return gmdate('Y-m-d H:i:s', (int)round(((float)$v - 25569) * 86400));
        $mon = ['січ' => 'Jan', 'лют' => 'Feb', 'бер' => 'Mar', 'кві' => 'Apr', 'тра' => 'May', 'чер' => 'Jun', 'лип' => 'Jul', 'сер' => 'Aug', 'вер' => 'Sep', 'жов' => 'Oct', 'лис' => 'Nov', 'гру' => 'Dec'];
        $v = preg_replace_callback('/\p{Cyrillic}+\.?/u', fn($m) => $mon[mb_strtolower(mb_substr($m[0], 0, 3))] ?? '', $v);
        $v = preg_replace('~^(\d{1,2})[./](\d{1,2})[./](\d{4})~', '$3-$2-$1', $v);
        $t = strtotime(str_replace(',', ' ', $v));
        return $t ? date('Y-m-d H:i:s', $t) : null;
    }
}

final class Import {
    const F = [
        'contacts' => ['name' => ['Ім’я / назва', 'name|ім|назва|клієнт|имя|client'], 'phone' => ['Телефон', 'phone|тел'], 'email' => ['Email', 'mail|пошта'], 'city' => ['Місто', 'city|місто|город'], 'address' => ['Адреса', 'address|адрес'], 'car' => ['Авто', 'car|авто|asset'], 'source' => ['Джерело', 'utm|source|джерел|источник'], 'type' => ['Тип (постачальник)', 'supplier|постач|^type|^тип'], 'note' => ['Примітка', 'note|примітк|comment|комент']],
        'products' => ['name' => ['Назва', '^name|назва|наимен|product'], 'sku' => ['Артикул', 'sku|артик|код|code'], 'qty' => ['Залишок', 'qty|кільк|залиш|stock|колич|к-сть|остат'], 'cost' => ['Закупка, ₴', 'cost|закуп|собів|purchase|purch|вхід'], 'price' => ['Продаж, ₴', 'роздр|retail|price|ціна|цена|продаж'], 'category' => ['Категорія', 'categ|катег'], 'brand' => ['Бренд', 'brand|бренд|вироб'], 'barcode' => ['Штрихкод', 'barcode|штрих'], 'place' => ['Місце на складі', 'bin|місце|комірк|полиц']],
        'orders' => ['num' => ['Номер', '^order|номер|^№|замовл|number|^id'], 'date' => ['Дата створення', 'created|створ|дата|date'], 'status' => ['Статус', 'status|статус'], 'client' => ['Клієнт', 'client|клієнт|клиент|customer'], 'phone' => ['Телефон', 'phone|тел'], 'item' => ['Товар', 'product|товар|послуг|item|service'], 'sku' => ['Артикул', 'sku|артик'], 'qty' => ['Кількість', 'qty|кільк|quantity'], 'price' => ['Ціна за шт, ₴', '^price|ціна'], 'total' => ['Сума замовлення, ₴', 'total|сума|всього|разом|amount'], 'paid' => ['Оплачено, ₴', 'paid|оплач|сплач'], 'cost' => ['Собівартість, ₴', 'cost|собів|закуп'], 'profit' => ['Прибуток, ₴', 'profit|прибут'], 'source' => ['Джерело', 'utm|source|джерел'], 'manager' => ['Менеджер', 'manager|менедж'], 'ttn' => ['ТТН', 'ттн|ttn|track'], 'address' => ['Адреса доставки', 'address|адрес'], 'note' => ['Примітка', 'note|примітк|comment|комент']]];
    private static function path(string $id): string { if (!preg_match('/^[a-f0-9]{24}$/', $id)) throw new UserError('Завантажте файл ще раз'); $p = dataDir('tmp') . "/$id"; if (!is_file($p)) throw new UserError('Завантажте файл ще раз'); return $p; }
    static function upload(array $file, string $kind): array {
        Auth::need('settings');
        if (!isset(self::F[$kind])) throw new UserError('Невідомий тип даних');
        if (($file['error'] ?? 1) !== 0) throw new UserError('Файл не завантажився. Можливо, він більший за дозволений хостингом розмір (' . ini_get('upload_max_filesize') . ').');
        foreach (glob(dataDir('tmp') . '/*') ?: [] as $x) if (filemtime($x) < time() - 86400) @unlink($x);
        $id = bin2hex(random_bytes(12)); $p = dataDir('tmp') . "/$id";
        if (!move_uploaded_file($file['tmp_name'], $p)) throw new UserError('Не вдалося зберегти файл');
        $rows = Sheet::read($p, $file['name'], 30);
        if (count($rows) < 2) throw new UserError('У файлі немає рядків з даними');
        // заголовок — перший рядок, де заповнено найбільше клітинок
        $h = 0; $best = 0; foreach (array_slice($rows, 0, 10) as $i => $r) { $c = count(array_filter($r, fn($v) => $v !== '' && !is_numeric($v))); if ($c > $best) { $best = $c; $h = $i; } }
        $head = $rows[$h]; $map = []; $used = [];
        foreach (self::F[$kind] as $k => [, $re]) foreach (explode('|', $re) as $part) { foreach ($head as $i => $v) if (!isset($used[$i]) && $v !== '' && preg_match("~$part~iu", $v)) { $map[$k] = $i; $used[$i] = 1; break 2; } }
        return ['id' => $id, 'head' => $head, 'skip' => $h + 1, 'sample' => array_slice($rows, $h + 1, 5), 'map' => (object)$map, 'fields' => array_map(fn($x) => $x[0], self::F[$kind])];
    }
    static function run(array $d): array {
        Auth::need('settings'); @set_time_limit(600);
        $kind = $d['kind'] ?? ''; $p = self::path((string)($d['id'] ?? ''));
        $map = array_filter(array_map(fn($v) => $v === '' || $v === null ? null : (int)$v, (array)($d['map'] ?? [])), fn($v) => $v !== null);
        $need = ['contacts' => 'name', 'products' => 'name', 'orders' => 'num'][$kind] ?? throw new UserError('Невідомий тип даних');
        if (!isset($map[$need])) throw new UserError('Вкажіть колонку «' . self::F[$kind][$need][0] . '»');
        $rows = array_slice(Sheet::read($p, ''), (int)($d['skip'] ?? 1));
        $g = fn(array $r, string $k) => isset($map[$k]) ? trim($r[$map[$k]] ?? '') : '';
        $res = Db::tx(fn() => self::$kind($rows, $g, $map, $d));
        @unlink($p);
        return $res;
    }
    private static function contacts(array $rows, callable $g, array $map, array $d): array {
        $a = $u = $s = 0; $all = !empty($d['supplier']);
        foreach ($rows as $r) {
            $name = s($g($r, 'name'), 190); $ph = phoneN(explode(',', $g($r, 'phone'))[0]);
            if ($name === '' && $ph === '') { $s++; continue; }
            $sup = $all || preg_match('/supplier|постач|поставщ/iu', $g($r, 'type'));
            $x = $ph !== '' ? Db::one('SELECT * FROM contacts WHERE phone_n=? LIMIT 1', [$ph]) : Db::one("SELECT * FROM contacts WHERE phone_n='' AND name=? LIMIT 1", [$name]);
            $v = ['city' => s($g($r, 'city'), 120), 'address' => s($g($r, 'address')), 'email' => s($g($r, 'email'), 120), 'car' => s($g($r, 'car'), 190), 'source' => s($g($r, 'source'), 40), 'note' => s($g($r, 'note'), 5000)];
            if ($x) { $v = array_filter($v, fn($q, $k) => $q !== '' && (string)$x[$k] === '', ARRAY_FILTER_USE_BOTH); if ($sup && !$x['is_supplier']) $v['is_supplier'] = 1; Db::update('contacts', $x['id'], $v); $u++; }
            else { Db::insert('contacts', $v + ['name' => $name ?: phoneF($ph), 'phone' => $ph ? phoneF($ph) : '', 'phone_n' => $ph, 'is_client' => $sup ? 0 : 1, 'is_supplier' => $sup ? 1 : 0, 'created_at' => now()]); $a++; }
        }
        return ['added' => $a, 'updated' => $u, 'skipped' => $s];
    }
    private static function products(array $rows, callable $g, array $map, array $d): array {
        $a = $u = $s = 0;
        foreach ($rows as $r) {
            $name = s($g($r, 'name')); $sku = s($g($r, 'sku'), 80);
            if ($name === '' && $sku === '') { $s++; continue; }
            $k = skuN($sku);
            $x = $k !== '' ? Db::one('SELECT * FROM products WHERE sku_n=? LIMIT 1', [$k]) : Db::one("SELECT * FROM products WHERE sku_n='' AND name=? LIMIT 1", [$name]);
            $v = [];
            foreach (['category' => 120, 'brand' => 80, 'barcode' => 60, 'place' => 60] as $f => $l) if (($q = s($g($r, $f), $l)) !== '') $v[$f] = $q;
            foreach (['cost', 'price'] as $f) if (isset($map[$f]) && ($q = Prom::sum($g($r, $f))) > 0) $v[$f] = $q;
            if ($x) { Db::update('products', $x['id'], $v); $id = $x['id']; $u++; }
            else { $id = Db::insert('products', $v + ['name' => $name ?: $sku, 'sku' => $sku, 'sku_n' => $k, 'created_at' => now()]); $a++; }
            if (isset($map['qty']) && $g($r, 'qty') !== '') { $diff = round(Prom::sum($g($r, 'qty')) - (float)($x['qty'] ?? 0), 2); if ($diff != 0) Products::move((int)$id, $diff, 'fix', ['note' => 'Перенесення залишку', 'cost' => $v['cost'] ?? $x['cost'] ?? 0]); }
        }
        return ['added' => $a, 'updated' => $u, 'skipped' => $s];
    }
    static function statusCode(string $v): string {
        $v = mb_strtolower($v);
        foreach (['повер' => 'returning', 'return' => 'returning', 'одержувач відмов' => 'returning', 'відмов' => 'refused', 'відхил' => 'refused', 'скасов' => 'refused', 'отказ' => 'refused', 'cancel' => 'refused', 'declin' => 'refused', 'отриман' => 'taken', 'доставлено' => 'arrived', 'дороз' => 'sent', 'доставк' => 'sent', 'deliver' => 'sent', 'ттн' => 'pack', 'зібран' => 'pack', 'готов' => 'pack', 'прийнят' => 'pack', 'підтвердж' => 'pack', 'робот' => 'pack', 'progress' => 'pack', 'погодж' => 'new', 'нов' => 'new', 'new' => 'new'] as $k => $c) if (str_contains($v, $k)) return $c;
        return 'done';
    }
    static function orders(array $rows, callable $g, array $map, array $d): array {
        $a = $s = 0; $by = []; $last = '';
        foreach ($rows as $r) {
            $num = preg_replace('/\D/', '', $g($r, 'num'));
            if ($num === '') { if ($last !== '' && $g($r, 'item') !== '' && $g($r, 'client') === '') $by[$last][] = $r; else $s++; continue; } // рядки товарів під замовленням
            $by[$num][] = $r; $last = $num;
        }
        ksort($by, SORT_NUMERIC);
        $users = array_column(Db::all('SELECT id,name FROM users'), 'id', 'name'); $st = [];
        foreach ($by as $num => $rs) {
            $num = (int)$num; $r = $rs[0];
            if (!$num || $num > 4000000000 || Db::val('SELECT 1 FROM orders WHERE num=?', [$num])) { $s++; continue; }
            $code = self::statusCode($g($r, 'status')); $sid = (int)Orders::byCode($code)['id']; $st[$code] = ($st[$code] ?? 0) + 1;
            $at = Sheet::date($g($r, 'date')) ?? now();
            $items = [];
            foreach ($rs as $i) if ($g($i, 'item') !== '') { $q = Prom::sum($g($i, 'qty')) ?: 1; $items[] = ['name' => s($g($i, 'item')), 'sku' => s($g($i, 'sku'), 80), 'qty' => $q, 'price' => Prom::sum($g($i, 'price'))]; }
            $total = isset($map['total']) ? Prom::sum($g($r, 'total')) : array_sum(array_map(fn($i) => $i['qty'] * $i['price'], $items));
            if (!$items) $items = [['name' => 'Товари замовлення №' . $num . ' (перенесено)', 'sku' => '', 'qty' => 1, 'price' => $total]];
            elseif (!array_sum(array_column($items, 'price'))) $items[0]['price'] = round($total / $items[0]['qty'], 2);
            $cl = preg_split('/(?=\+?38\s*\(?0|\+38)/u', $g($r, 'client'), 2); // «Ім’я +380…» в одній клітинці
            $cost = Prom::sum($g($r, 'cost')); $profit = isset($map['profit']) ? Prom::sum($g($r, 'profit')) : ($cost > 0 ? $total - $cost : 0);
            $ph = $g($r, 'phone') ?: ($cl[1] ?? '');
            $cid = trim($cl[0]) !== '' || $ph !== '' ? Contacts::fromOrder(['name' => trim($cl[0]), 'phone' => $ph], ['source' => $g($r, 'source')]) : null;
            $closed = in_array($code, ['done', 'refused'], true);
            $id = Db::insert('orders', ['num' => $num, 'status_id' => $sid, 'status_at' => $at, 'client_id' => $cid, 'manager_id' => $users[$g($r, 'manager')] ?? null, 'source' => s($g($r, 'source'), 40), 'note' => s($g($r, 'note'), 5000), 'ship_wh' => s($g($r, 'address')), 'ttn' => s(preg_replace('/\s/', '', $g($r, 'ttn')), 40),
                'total' => $total, 'cost' => $cost, 'profit' => $code === 'refused' ? 0 : $profit, 'paid' => $pd = $code === 'done' ? $total : Prom::sum($g($r, 'paid')), 'paid0' => $pd, 'legacy' => 1, 'created_at' => $at, 'updated_at' => $at, 'closed_at' => $closed ? $at : null]);
            foreach ($items as $k => $i) Db::insert('order_items', $i + ['order_id' => $id, 'buy' => 'stock', 'sort' => $k, 'cost' => $k === 0 && $cost > 0 ? round($cost / $i['qty'], 2) : 0]);
            Db::insert('events', ['order_id' => $id, 'kind' => 'log', 'text' => 'Перенесено: ' . ($g($r, 'status') ?: 'без статусу'), 'created_at' => $at]);
            $a++;
        }
        $names = []; foreach ($st as $c => $n) $names[Orders::byCode($c)['name']] = $n;
        return ['added' => $a, 'updated' => 0, 'skipped' => $s, 'statuses' => $names];
    }
}
