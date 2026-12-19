<?php
// Контакти, товари, склад, закупка, приходи.
final class Contacts {
    static function brief(int $id): ?array {
        $c = Db::one('SELECT id,name,phone,phone2,email,city,address,car,note,flag,discount FROM contacts WHERE id=?', [$id]);
        if (!$c) return null;
        $r = Db::one("SELECT COUNT(*) n, COALESCE(SUM(s.stage='done'),0) done, COALESCE(SUM(s.stage='cancel' OR s.code='returning'),0) refused, COALESCE(SUM(IF(s.stage='done',o.total,0)),0) total FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=?", [$id]);
        return $c + ['orders' => (int)$r['n'], 'done' => (int)$r['done'], 'refused' => (int)$r['refused'], 'spent' => (float)$r['total']];
    }
    static function fromOrder(array $c, array $o): int {
        $ph = phoneN($c['phone'] ?? '');
        $id = idOrNull($c['id'] ?? 0);
        if (!$id && strlen($ph) >= 10) $id = idOrNull(Db::val('SELECT id FROM contacts WHERE phone_n=? ORDER BY is_client DESC, id LIMIT 1', [$ph]));
        if ($id && strlen($ph) >= 10 && ($old = Db::one('SELECT name,phone_n FROM contacts WHERE id=?', [$id])) && $old['phone_n'] !== '' && $old['phone_n'] !== $ph) { // у вікні замовлення вписали іншу людину: стару картку не чіпаємо
            $x = idOrNull(Db::val('SELECT id FROM contacts WHERE phone_n=? AND id<>? ORDER BY is_client DESC, id LIMIT 1', [$ph, $id]));
            if ($x) $id = $x; elseif (s($c['name'] ?? '') !== '' && mb_strtolower(s($c['name'], 190)) !== mb_strtolower($old['name'])) $id = null;
        }
        $r = ['name' => s($c['name'] ?? '', 190) ?: phoneF($c['phone'] ?? ''), 'phone' => phoneF($c['phone'] ?? ''), 'phone_n' => $ph, 'is_client' => 1];
        if (!empty($o['car'])) $r['car'] = s($o['car'], 190);
        if (!empty($o['ship_city'])) { $r['city'] = s($o['ship_city'], 120); $r['address'] = s($o['ship_wh'] ?? ''); }
        if ($id && Db::val('SELECT 1 FROM contacts WHERE id=?', [$id])) { if (s($c['name'] ?? '') === '') unset($r['name']); if ($ph === '') unset($r['phone'], $r['phone_n']); Db::update('contacts', $id, $r); return $id; }
        return Db::insert('contacts', $r + ['source' => s($o['source'] ?? '', 40), 'created_at' => now()]);
    }
    static function suggest(array $d): array {
        $q = s($d['q'] ?? '', 80);
        if (mb_strlen($q) < 2) return [];
        $w = !empty($d['supplier']) ? 'is_supplier=1' : 'is_client=1';
        $dg = ltrim(preg_replace('/\D/', '', $q), '0');
        $p = [like($q)]; $x = 'name LIKE ?';
        if (strlen($dg) >= 3) { $x .= ' OR phone_n LIKE ?'; $p[] = like($dg); }
        return Db::all("SELECT id,name,phone,city,address,car,flag,discount,(SELECT COUNT(*) FROM orders o WHERE o.client_id=contacts.id) orders,
            (SELECT o.ship_city_ref FROM orders o WHERE o.client_id=contacts.id ORDER BY o.id DESC LIMIT 1) ship_city_ref,(SELECT o.ship_wh_ref FROM orders o WHERE o.client_id=contacts.id ORDER BY o.id DESC LIMIT 1) ship_wh_ref
            FROM contacts WHERE $w AND ($x) ORDER BY id DESC LIMIT 8", $p);
    }
    static function list(array $f): array {
        $sup = !empty($f['supplier']);
        $w = [$sup ? 'c.is_supplier=1' : 'c.is_client=1']; $p = [];
        if ($q = s($f['q'] ?? '', 80)) {
            $x = 'c.name LIKE ? OR c.city LIKE ? OR c.car LIKE ? OR EXISTS(SELECT 1 FROM contact_cars k WHERE k.contact_id=c.id AND (k.car LIKE ? OR k.vin LIKE ? OR k.plate LIKE ?))'; $p = array_fill(0, 6, like($q));
            $dg = ltrim(preg_replace('/\D/', '', $q), '0');
            if (strlen($dg) >= 3) { $x .= ' OR c.phone_n LIKE ?'; $p[] = like($dg); }
            $w[] = "($x)";
        }
        inF($f, 'source', "IF(c.source='','-',c.source)", $w, $p); rangeF($f, 'created', 'c.created_at', $w, $p);
        inF($f, 'flag', 'c.flag', $w, $p);
        if ($v = s($f['city'] ?? '', 60)) { $w[] = 'c.city LIKE ?'; $p[] = like($v); }
        if (!$sup) {
            rangeF($f, 'orders', '(SELECT COUNT(*) FROM orders o WHERE o.client_id=c.id)', $w, $p);
            rangeF($f, 'sum', "COALESCE((SELECT SUM(o.total) FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=c.id AND s.stage='done'),0)", $w, $p);
            if (!empty($f['debt'])) $w[] = "EXISTS(SELECT 1 FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=c.id AND s.stage IN('ship','done') AND o.total>o.paid)";
            if (!empty($f['refused'])) $w[] = "EXISTS(SELECT 1 FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=c.id AND s.stage='cancel')";
        }
        $w = implode(' AND ', $w);
        $per = !empty($f['all']) ? 100000 : 50; $off = (max(1, (int)($f['page'] ?? 1)) - 1) * $per;
        // борг клієнта: забрав і не оплатив; «в дорозі»: оплата при отриманні; борг постачальнику: початковий борг, приходи мінус наші оплати
        $O = fn(string $e, string $w) => "COALESCE((SELECT SUM($e) FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=c.id AND $w),0)";
        $debt = $sup ? "(COALESCE(c.debt0,0)+COALESCE((SELECT SUM(r.total) FROM receipts r WHERE r.supplier_id=c.id AND r.legacy=0),0)+COALESCE((SELECT SUM(m.amount) FROM money m WHERE m.contact_id=c.id AND m.kind='supplier' AND m.ext IS NULL),0))"
            : $O('GREATEST(o.total-o.paid,0)', "s.stage IN('ship','done') AND COALESCE(s.code,'') NOT IN('sent','arrived','returning')");
        $road = $O('GREATEST(o.total-o.paid,0)', "s.code IN('sent','arrived')"); $adv = $O("IF(s.stage='cancel',o.paid,GREATEST(o.paid-o.total,0))", "o.paid>0");
        $sel = $sup
            ? "COALESCE((SELECT SUM(r.total) FROM receipts r WHERE r.supplier_id=c.id),0) total, (SELECT COUNT(*) FROM receipts r WHERE r.supplier_id=c.id) orders, $debt debt"
            : "COALESCE((SELECT SUM(o.total) FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=c.id AND s.stage='done'),0) total, (SELECT COUNT(*) FROM orders o WHERE o.client_id=c.id) orders, $debt debt, $road road, $adv adv";
        if (!$sup || Auth::can('profit')) match ($f['bal'] ?? '') { 'we' => $w .= $sup ? " AND $debt>0.009" : " AND $adv>0.009", 'they' => $w .= $sup ? " AND $debt<-0.009" : " AND $debt>0.009", 'road' => $w .= $sup ? '' : " AND $road>0.009", 'zero' => $w .= $sup ? " AND ABS($debt)<=0.009" : '', 'none' => $w .= $sup ? ' AND c.debt0 IS NULL' : '', default => null };
        $sort = ['name' => 'c.name', 'orders' => 'orders', 'total' => 'total', 'debt' => 'debt', 'road' => 'road'][$f['sort'] ?? ''] ?? 'c.id'; if ($sup && !Auth::can('profit') && in_array($sort, ['debt', 'total'], true)) $sort = 'c.id';
        $dir = ($f['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
        $rows = Db::all("SELECT c.*, $sel FROM contacts c WHERE $w ORDER BY $sort $dir, c.id DESC LIMIT $per OFFSET $off", $p);
        if ($sup && !Auth::can('profit')) foreach ($rows as &$r) unset($r['total'], $r['debt']);
        $s = ['n' => (int)Db::val("SELECT COUNT(*) FROM contacts c WHERE $w", $p)];
        if ($sup && Auth::can('profit')) $s += Db::one("SELECT COALESCE(SUM(GREATEST(debt,0)),0) plus, COALESCE(SUM(GREATEST(-debt,0)),0) minus FROM (SELECT $debt debt FROM contacts c WHERE $w) t", $p);
        elseif (!$sup && Auth::can('money')) $s += Db::one("SELECT COALESCE(SUM(debt),0) debt, COALESCE(SUM(road),0) road, COALESCE(SUM(adv),0) adv FROM (SELECT $debt debt,$road road,$adv adv FROM contacts c WHERE $w) t", $p);
        return ['rows' => $rows, 'sum' => $s, 'per' => $per];
    }
    static function get(int $id): array {
        $c = Db::one('SELECT * FROM contacts WHERE id=?', [$id]) ?? throw new UserError('Контакт не знайдено');
        $c['history'] = Db::all('SELECT ' . Orders::CARD . Orders::FROM . 'WHERE o.client_id=? ORDER BY o.num DESC LIMIT 100', [$id]);
        if (!Auth::can('profit')) foreach ($c['history'] as &$h) unset($h['profit']);
        $c['active'] = Db::all("SELECT o.id,o.num FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=? AND o.legacy=0 AND s.stage IN('new','work') ORDER BY o.num DESC", [$id]);
        $c['needs'] = Db::all("SELECT i.id,i.product_id,i.name,i.sku,i.qty,i.cost,i.supplier_id,o.num FROM order_items i JOIN orders o ON o.id=i.order_id JOIN statuses s ON s.id=o.status_id WHERE o.client_id=? AND o.legacy=0 AND s.stage IN('new','work') AND i.buy IN('need','ordered') ORDER BY o.num DESC,i.sort", [$id]);
        if (!Auth::can('profit')) foreach ($c['needs'] as &$x) unset($x['cost']);
        if (!Auth::can('profit')) unset($c['debt0'], $c['balance0']);
        $c += More::contact($c);
        $c['receipts'] = $c['is_supplier'] && Auth::can('stock') ? Db::all('SELECT id,num,invoice,total,created_at FROM receipts WHERE supplier_id=? ORDER BY id DESC LIMIT 100', [$id]) : [];
        return $c;
    }
    static function save(array $d): array {
        $r = [];
        foreach (['name' => 190, 'phone2' => 40, 'email' => 120, 'city' => 120, 'address' => 255, 'car' => 190, 'source' => 40, 'person' => 190] as $k => $l) if (array_key_exists($k, $d)) $r[$k] = s($d[$k], $l);
        if (array_key_exists('note', $d)) $r['note'] = s($d['note'], 5000);
        if (array_key_exists('phone', $d)) $r += ['phone' => phoneF($d['phone']), 'phone_n' => phoneN($d['phone'])];
        if (array_key_exists('flag', $d)) $r['flag'] = in_array($d['flag'], ['vip', 'risk'], true) ? $d['flag'] : '';
        if (array_key_exists('debt0', $d) && Auth::can('profit')) $r['debt0'] = $d['debt0'] === null || s($d['debt0']) === '' ? null : n($d['debt0']);
        if (array_key_exists('discount', $d)) $r['discount'] = min(99, max(0, n($d['discount'])));
        foreach (['is_client', 'is_supplier'] as $k) if (array_key_exists($k, $d)) $r[$k] = $d[$k] ? 1 : 0;
        if (($r['name'] ?? 'x') === '') throw new UserError('Вкажіть ім’я або назву компанії');
        $id = idOrNull($d['id'] ?? 0);
        if (($r['phone_n'] ?? '') !== '' && ($x = Db::one('SELECT id,name FROM contacts WHERE phone_n=? AND id<>? LIMIT 1', [$r['phone_n'], $id ?? 0]))) throw new UserError("Цей телефон уже має «{$x['name']}»");
        if ($id) Db::update('contacts', $id, $r); else $id = Db::insert('contacts', $r + ['created_at' => now()]);
        return ['id' => $id, 'name' => $r['name'] ?? ''];
    }
    /** Що варто знати до створення замовлення: чи немає вже відкритого й чи забирає клієнт посилки. */
    static function before(array $d): array {
        $ph = phoneN((string)($d['phone'] ?? '')); $id = idOrNull($d['id'] ?? 0) ?: (strlen($ph) === 12 ? (int)Db::val('SELECT id FROM contacts WHERE phone_n=? ORDER BY is_client DESC,id LIMIT 1', [$ph]) : 0); if (!$id) return ['open' => [], 'done' => 0, 'refused' => 0];
        $s = Db::one("SELECT COALESCE(SUM(s.stage='done'),0) done,COALESCE(SUM(s.stage='cancel' OR s.code='returning'),0) refused FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=?", [$id]);
        return ['open' => Db::all("SELECT o.id,o.num,o.status_id,o.total,o.created_at FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=? AND s.stage IN('new','work') AND NOT (" . Orders::OLD . ') ORDER BY o.id DESC LIMIT 5', [$id]), 'done' => (int)$s['done'], 'refused' => (int)$s['refused']];
    }
    static function delete(int $id): array {
        Auth::need('delete');
        if (Db::val('SELECT 1 FROM orders WHERE client_id=? LIMIT 1', [$id]) || Db::val('SELECT 1 FROM receipts WHERE supplier_id=? LIMIT 1', [$id]) || Db::val('SELECT 1 FROM money WHERE contact_id=? LIMIT 1', [$id])) throw new UserError('Є замовлення, приходи або оплати цього контакту, тому видалити його не можна');
        foreach (['contact_cars', 'contact_notes'] as $t) Db::run("DELETE FROM $t WHERE contact_id=?", [$id]);
        Db::run('UPDATE tasks SET contact_id=NULL WHERE contact_id=?', [$id]);
        Db::run('DELETE FROM contacts WHERE id=?', [$id]);
        return ['ok' => true];
    }
}

final class Products {
    const RES = "COALESCE((SELECT SUM(i.qty) FROM order_items i JOIN orders o ON o.id=i.order_id JOIN statuses s ON s.id=o.status_id WHERE i.product_id=p.id AND i.buy IN('stock','got') AND o.legacy=0 AND s.stock_out=0 AND s.stage<>'cancel'),0)";
    static function free(int $pid, int $exceptOrder = 0): float {
        $q = (float)Db::val('SELECT qty FROM products WHERE id=?', [$pid]);
        return $q - (float)Db::val("SELECT COALESCE(SUM(i.qty),0) FROM order_items i JOIN orders o ON o.id=i.order_id JOIN statuses s ON s.id=o.status_id WHERE i.product_id=? AND i.order_id<>? AND i.buy IN('stock','got') AND o.legacy=0 AND s.stock_out=0 AND s.stage<>'cancel'", [$pid, $exceptOrder]);
    }
    static function ensure(string $sku, string $name, float $price = 0, float $cost = 0, ?int $sup = null): int {
        $n = skuN($sku);
        $id = $n !== '' ? Db::val('SELECT id FROM products WHERE sku_n=? ORDER BY active DESC,id LIMIT 1', [$n]) : Db::val("SELECT id FROM products WHERE sku_n='' AND name=? LIMIT 1", [$name]);
        return $id ? (int)$id : Db::insert('products', ['sku' => $sku, 'sku_n' => $n, 'name' => $name, 'price' => $price, 'cost' => $cost, 'supplier_id' => $sup, 'created_at' => now()]);
    }
    static function move(int $pid, float $qty, string $kind, array $x = []): void {
        Db::insert('stock_moves', ['product_id' => $pid, 'qty' => $qty, 'kind' => $kind, 'cost' => $x['cost'] ?? 0, 'order_id' => $x['order_id'] ?? null, 'receipt_id' => $x['receipt_id'] ?? null, 'note' => s($x['note'] ?? ''), 'user_id' => Auth::id(), 'created_at' => now()]);
        Db::run('UPDATE products SET qty=qty+? WHERE id=?', [$qty, $pid]);
    }
    private static function q(string $q, array &$p): string {
        $w = [];
        foreach (array_slice(preg_split('/\s+/u', $q), 0, 6) as $t) {
            $k = skuN($t);
            $w[] = '(p.name LIKE ? OR p.code LIKE ? OR p.brand LIKE ?' . ($k !== '' ? ' OR p.sku_n LIKE ?' : '') . ' OR p.barcode=?)';
            array_push($p, like($t), like($t), like($t)); if ($k !== '') $p[] = like($k); $p[] = $t;
        }
        $k = skuN($q); $x = '(' . implode(' AND ', $w) . ')';
        if (strlen($k) > 2) { $x = "($x OR p.sku_n LIKE ?)"; $p[] = like($k); }
        if (preg_match('/^29(\d{8})$/', trim($q), $m)) { $x = "($x OR p.id=?)"; $p[] = (int)$m[1]; } // код з нашої етикетки
        return $x;
    }
    private static function hide(array $r): array { if (!Auth::can('profit')) unset($r['cost']); return $r; }
    static function suggest(array $d): array {
        $q = s($d['q'] ?? '', 80);
        if (mb_strlen($q) < 2) return [];
        $p = []; $w = self::q($q, $p);
        $r = array_map([self::class, 'hide'], Db::all('SELECT p.id,p.sku,p.name,p.brand,p.price,p.cost,p.qty,p.place,p.supplier_id,' . self::RES . " reserved FROM products p WHERE p.active=1 AND $w ORDER BY p.sku_n=? DESC, p.qty>0 DESC, p.id DESC LIMIT 12", [...$p, skuN($q)]));
        return empty($d['px']) ? $r : array_merge($r, Prices::extra($q, $r));
    }
    static function list(array $f): array {
        $w = [!empty($f['archive']) ? 'p.active=0' : 'p.active=1']; $p = [];
        if ($q = s($f['q'] ?? '', 80)) $w[] = self::q($q, $p);
        inF($f, 'category', 'p.category', $w, $p); inF($f, 'supplier', 'p.supplier_id', $w, $p); inF($f, 'brand', 'p.brand', $w, $p); rangeF($f, 'price', 'p.price', $w, $p);
        match ($f['show'] ?? '') { 'in' => $w[] = 'p.qty>0', 'out' => $w[] = 'p.qty<=0', 'low' => $w[] = 'p.min_qty>0 AND p.qty<p.min_qty', 'minus' => $w[] = 'p.qty<0', default => null };
        $w = implode(' AND ', $w);
        $per = !empty($f['all']) ? 200000 : 50; $off = (max(1, (int)($f['page'] ?? 1)) - 1) * $per;
        $sort = ['name' => 'p.name', 'sku' => 'p.sku', 'qty' => 'p.qty', 'price' => 'p.price', 'cost' => 'p.cost'][$f['sort'] ?? ''] ?? 'p.qty>0 DESC, p.id'; if ($sort === 'p.cost' && !Auth::can('profit')) $sort = 'p.qty>0 DESC, p.id';
        $dir = ($f['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
        $sum = Db::one("SELECT COUNT(*) n, COALESCE(SUM(GREATEST(p.qty,0)),0) qty, COALESCE(SUM(GREATEST(p.qty,0)*p.cost),0) cost, COALESCE(SUM(GREATEST(p.qty,0)*p.price),0) total FROM products p WHERE $w", $p);
        if (!Auth::can('profit')) unset($sum['cost']);
        return ['rows' => array_map([self::class, 'hide'], Db::all('SELECT p.*,' . self::RES . " reserved, s.name supplier FROM products p LEFT JOIN contacts s ON s.id=p.supplier_id WHERE $w ORDER BY $sort $dir LIMIT $per OFFSET $off", $p)), 'sum' => $sum, 'per' => $per,
            'categories' => Db::col("SELECT DISTINCT category FROM products WHERE category<>'' AND active=1 ORDER BY category"), 'brands' => Db::col("SELECT DISTINCT brand FROM products WHERE brand<>'' AND active=1 ORDER BY brand")];
    }
    static function get(int $id): array {
        $r = Db::one('SELECT p.*,' . self::RES . ' reserved, s.name supplier FROM products p LEFT JOIN contacts s ON s.id=p.supplier_id WHERE p.id=?', [$id]) ?? throw new UserError('Товар не знайдено');
        $r['moves'] = Db::all('SELECT m.*, u.name user, o.num order_num, r.num receipt_num FROM stock_moves m LEFT JOIN users u ON u.id=m.user_id LEFT JOIN orders o ON o.id=m.order_id LEFT JOIN receipts r ON r.id=m.receipt_id WHERE m.product_id=? ORDER BY m.id DESC LIMIT 100', [$id]);
        if (!Auth::can('profit')) foreach ($r['moves'] as &$m) unset($m['cost']);
        return self::hide($r);
    }
    static function save(array $d): array {
        $r = [];
        foreach (['name' => 255, 'sku' => 80, 'code' => 80, 'brand' => 80, 'category' => 120, 'barcode' => 60, 'place' => 60] as $k => $l) if (array_key_exists($k, $d)) $r[$k] = s($d[$k], $l);
        if (array_key_exists('note', $d)) $r['note'] = s($d['note'], 5000);
        foreach (['price', 'price2', 'min_qty'] as $k) if (array_key_exists($k, $d)) $r[$k] = max(0, n($d[$k]));
        if (array_key_exists('cost', $d) && Auth::can('profit')) $r['cost'] = max(0, n($d['cost']));
        if (array_key_exists('supplier_id', $d)) $r['supplier_id'] = idOrNull($d['supplier_id']);
        if (array_key_exists('active', $d)) $r['active'] = $d['active'] ? 1 : 0;
        if (($r['name'] ?? 'x') === '') throw new UserError('Вкажіть назву товару');
        $id = idOrNull($d['id'] ?? 0);
        if (isset($r['sku'])) {
            $r['sku_n'] = skuN($r['sku']);
            if ($r['sku_n'] !== '' && ($x = Db::one('SELECT id,name FROM products WHERE sku_n=? AND id<>? AND active=1 LIMIT 1', [$r['sku_n'], $id ?? 0]))) throw new UserError("Такий артикул уже має «{$x['name']}»");
        }
        return Db::tx(function () use ($d, $r, $id) {
            if ($id) Db::update('products', $id, $r); else $id = Db::insert('products', $r + ['created_at' => now()]);
            if (isset($d['qty_new']) && $d['qty_new'] !== '') {
                Auth::need('stock');
                $diff = round(n($d['qty_new']) - (float)Db::val('SELECT qty FROM products WHERE id=? FOR UPDATE', [$id]), 2);
                if ($diff != 0) self::move($id, $diff, 'fix', ['note' => s($d['qty_note'] ?? '') ?: 'Коригування залишку', 'cost' => (float)Db::val('SELECT cost FROM products WHERE id=?', [$id])]);
            }
            return ['id' => $id];
        });
    }
}

final class Purchase {
    /** Клієнту вже поїхало, а приходу немає: склад іде в мінус, борг постачальнику не записано. */
    const LATE = "o.legacy=0 AND s.stage IN('ship','done') AND i.qty>i.ret";
    static function late(): int { return (int)Db::val("SELECT COUNT(*) FROM order_items i JOIN orders o ON o.id=i.order_id JOIN statuses s ON s.id=o.status_id WHERE i.buy IN('need','ordered') AND " . self::LATE); }
    /** Що треба замовити та що їде, згруповано за постачальником. */
    static function needs(): array {
        $r = Db::all("SELECT i.id,i.order_id,i.product_id,i.sku,i.name,IF(s.stage IN('ship','done'),i.qty-i.ret,i.qty) qty,i.price,i.cost,IF(s.stage IN('ship','done'),'late',i.buy) buy,i.supplier_id,c.name supplier,c.phone supplier_phone,o.num,o.created_at,k.name client FROM order_items i JOIN orders o ON o.id=i.order_id JOIN statuses s ON s.id=o.status_id LEFT JOIN contacts c ON c.id=i.supplier_id LEFT JOIN contacts k ON k.id=o.client_id WHERE i.buy IN('need','ordered') AND (s.stage='work' OR " . self::LATE . ") ORDER BY c.name IS NULL DESC, c.name, i.id");
        if (!Auth::can('profit')) foreach ($r as &$x) unset($x['cost']);
        $low = Db::all('SELECT p.id,p.sku,p.name,p.qty,p.min_qty,c.name supplier FROM products p LEFT JOIN contacts c ON c.id=p.supplier_id WHERE p.active=1 AND p.min_qty>0 AND p.qty<p.min_qty ORDER BY p.name LIMIT 200');
        return ['items' => $r, 'low' => $low];
    }
    static function mark(array $d): array {
        $ids = array_map('intval', (array)($d['ids'] ?? []));
        if (!$ids) throw new UserError('Нічого не вибрано');
        Db::tx(function () use ($d, $ids) {
            $set = in_array($d['buy'] ?? '', ['need', 'ordered', 'stock'], true) ? $d['buy'] : null;
            $sup = idOrNull($d['supplier_id'] ?? 0);
            foreach (Db::all("SELECT * FROM order_items WHERE buy<>'got' AND id IN(" . Db::in($ids) . ') ORDER BY id FOR UPDATE', $ids) as $i) {
                $u = []; if ($set) $u['buy'] = $set; if ($sup) $u['supplier_id'] = $sup;
                Db::update('order_items', $i['id'], $u);
                if ($set === 'ordered' && $i['buy'] !== 'ordered') Orders::log((int)$i['order_id'], 'Замовлено в постачальника: ' . $i['name']);
                Orders::reroute((int)$i['order_id']);
            }
        });
        return ['ok' => true];
    }
    /** Прихід: поповнює склад, оновлює закупівельну ціну, рухає замовлення далі. */
    static function receive(array $d): array {
        Auth::need('stock');
        $lines = array_values(array_filter((array)($d['lines'] ?? []), fn($l) => n($l['qty'] ?? 0) > 0 && (s($l['name'] ?? '') !== '' || !empty($l['product_id']))));
        if (!$lines) throw new UserError('Додайте товари до приходу');
        $dt = day($d['date'] ?? ''); if ($dt !== '') Money::open($dt);
        return Db::tx(function () use ($d, $lines, $dt) {
            $sup = idOrNull($d['supplier_id'] ?? 0);
            if (!$sup && s($d['supplier_name'] ?? '') !== '') $sup = Contacts::save(['name' => $d['supplier_name'], 'is_supplier' => 1, 'is_client' => 0])['id'];
            Db::lockNum();
            $rid = Db::insert('receipts', ['num' => (int)Db::val('SELECT COALESCE(MAX(num),0)+1 FROM receipts'), 'supplier_id' => $sup, 'invoice' => s($d['invoice'] ?? '', 60), 'note' => s($d['note'] ?? ''), 'user_id' => Auth::id(), 'created_at' => $dt !== '' && $dt < date('Y-m-d') ? "$dt 12:00:00" : now()]);
            $num = (int)Db::val('SELECT num FROM receipts WHERE id=?', [$rid]);
            $total = 0; $orders = [];
            foreach ($lines as $l) {
                $qty = n($l['qty']);
                $it = !empty($l['item_id']) ? Db::one('SELECT * FROM order_items WHERE id=? FOR UPDATE', [(int)$l['item_id']]) : null;
                if ($it && $it['buy'] === 'got') throw new UserError('Уже прийнято раніше: ' . $it['name']);
                $price = array_key_exists('price', $l) ? max(0, n($l['price'])) : (float)($it['cost'] ?? 0);
                $pid = idOrNull($l['product_id'] ?? 0) ?: ($it['product_id'] ?? null) ?: Products::ensure(s($l['sku'] ?? '', 80), s($l['name']), n($l['sale'] ?? 0), $price, $sup);
                $p = Db::one('SELECT name,sku,price,qty,cost FROM products WHERE id=? FOR UPDATE', [$pid]) ?? throw new UserError('Товар не знайдено');
                if (!$it && ($oid = idOrNull($l['to_order'] ?? 0))) { // докупили для клієнта: товар одразу стає позицією замовлення
                    $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$oid]) ?? throw new UserError('Замовлення не знайдено');
                    if ($o['legacy'] || !in_array(Orders::statuses()[$o['status_id']]['stage'], ['new', 'work'], true)) throw new UserError("У замовлення №{$o['num']} товар уже не додати, воно відправлене або закрите");
                    $sale = ($l['sale'] ?? '') !== '' ? max(0, n($l['sale'])) : (float)$p['price']; if ($sale <= 0) throw new UserError('Вкажіть ціну продажу: ' . $p['name']);
                    $iid = Db::insert('order_items', ['order_id' => $oid, 'product_id' => $pid, 'sku' => $p['sku'], 'name' => $p['name'], 'qty' => $qty, 'price' => $sale, 'cost' => $price > 0 ? $price : $p['cost'], 'supplier_id' => $sup, 'buy' => 'ordered', 'sort' => 1 + (int)Db::val('SELECT MAX(sort) FROM order_items WHERE order_id=?', [$oid])]);
                    Db::run('UPDATE orders SET ver=ver+1,updated_at=? WHERE id=?', [now(), $oid]);
                    Orders::log($oid, 'Додано товар: ' . $p['name']);
                    $it = Db::one('SELECT * FROM order_items WHERE id=?', [$iid]);
                }
                $was = max(0, $p['qty']);
                if ($price > 0) Db::update('products', (int)$pid, ['cost' => round(($was * $p['cost'] + $qty * $price) / ($was + $qty), 2)] + ($sup ? ['supplier_id' => $sup] : []));
                if (!$it && empty($l['to_order']) && ($sp = n($l['sale'] ?? 0)) > 0 && $sp != $p['price']) Db::update('products', (int)$pid, ['price' => $sp]); // нова роздрібна
                Db::insert('receipt_items', ['receipt_id' => $rid, 'product_id' => $pid, 'order_item_id' => $it['id'] ?? null, 'qty' => $qty, 'price' => $price]);
                Products::move((int)$pid, $qty, 'receipt', ['receipt_id' => $rid, 'cost' => $price, 'note' => "Прихід №$num"]);
                $total += $qty * $price;
                if ($it) {
                    if ($qty + 0.001 < $it['qty'] - $it['ret'] && Products::free((int)$pid, (int)$it['order_id']) + 0.001 < $it['qty'] - $it['ret']) throw new UserError("Для замовлення потрібно {$it['qty']} шт: {$it['name']}. Якщо прийшла частина, спершу розділіть позицію в замовленні.");
                    Db::update('order_items', $it['id'], ['buy' => 'got'] + ($price > 0 ? ['cost' => $price] : []) + ($sup ? ['supplier_id' => $sup] : []));
                    Orders::log((int)$it['order_id'], "Прийшов товар: {$it['name']} (прихід №$num)");
                    $orders[$it['order_id']] = 1;
                }
            }
            Db::update('receipts', $rid, ['total' => round($total, 2)]);
            foreach (array_keys($orders) as $o) { Orders::recalc($o); Orders::reroute($o, true, !empty($d['hold'])); }
            if (n($d['paid'] ?? 0) > 0) Money::add(['account_id' => $d['account_id'] ?? 0, 'amount' => -n($d['paid']), 'kind' => 'supplier', 'category' => 'Оплата постачальнику', 'contact_id' => $sup, 'receipt_id' => $rid, 'note' => "Прихід №$num"]);
            return ['id' => $rid, 'num' => $num];
        });
    }
    static function list(array $f): array {
        $w = ['1=1']; $p = [];
        if ($q = s($f['q'] ?? '', 80)) { $w[] = '(c.name LIKE ? OR r.invoice LIKE ? OR r.num=? OR EXISTS(SELECT 1 FROM receipt_items i JOIN products x ON x.id=i.product_id WHERE i.receipt_id=r.id AND (x.name LIKE ? OR x.sku_n LIKE ?)))'; array_push($p, like($q), like($q), (int)$q, like($q), like(skuN($q) ?: '~')); }
        rangeF(['a_from' => $f['from'] ?? '', 'a_to' => $f['to'] ?? ''], 'a', 'r.created_at', $w, $p); inF($f, 'supplier', 'r.supplier_id', $w, $p); inF($f, 'user', 'r.user_id', $w, $p);
        $pd = '-COALESCE((SELECT SUM(m.amount) FROM money m WHERE m.receipt_id=r.id),0)';
        match ($f['paid'] ?? '') { 'yes' => $w[] = "r.legacy=0 AND $pd>=r.total", 'no' => $w[] = "r.legacy=0 AND $pd<r.total", default => null };
        $w = implode(' AND ', $w);
        $per = !empty($f['all']) ? 100000 : 50; $off = (max(1, (int)($f['page'] ?? 1)) - 1) * $per;
        $from = 'FROM receipts r LEFT JOIN contacts c ON c.id=r.supplier_id LEFT JOIN users u ON u.id=r.user_id';
        return ['rows' => Db::all("SELECT r.*,c.name supplier,u.name user,(SELECT COUNT(*) FROM receipt_items i WHERE i.receipt_id=r.id) items_n,-COALESCE((SELECT SUM(m.amount) FROM money m WHERE m.receipt_id=r.id),0) paid $from WHERE $w ORDER BY r.id DESC LIMIT $per OFFSET $off", $p), 'sum' => Db::one("SELECT COUNT(*) n, COALESCE(SUM(r.total),0) total $from WHERE $w", $p), 'per' => $per];
    }
    static function get(int $id): array {
        $r = Db::one('SELECT r.*,c.name supplier,u.name user,-COALESCE((SELECT SUM(m.amount) FROM money m WHERE m.receipt_id=r.id),0) paid FROM receipts r LEFT JOIN contacts c ON c.id=r.supplier_id LEFT JOIN users u ON u.id=r.user_id WHERE r.id=?', [$id]) ?? throw new UserError('Прихід не знайдено');
        $r['items'] = Db::all('SELECT i.*,p.name,p.sku,o.num order_num,o.id order_id FROM receipt_items i JOIN products p ON p.id=i.product_id LEFT JOIN order_items oi ON oi.id=i.order_item_id LEFT JOIN orders o ON o.id=oi.order_id WHERE i.receipt_id=? ORDER BY i.id', [$id]);
        $r['pays'] = Auth::can('money') ? Db::all('SELECT m.id,m.amount,m.created_at,m.note,a.name account FROM money m JOIN accounts a ON a.id=m.account_id WHERE m.receipt_id=? ORDER BY m.id', [$id]) : [];
        $r['backs'] = Db::all('SELECT id,num,total,created_at FROM receipts WHERE parent_id=? ORDER BY id', [$id]);
        return $r;
    }
    static function delete(int $id): array {
        Auth::need('delete');
        Db::tx(function () use ($id) {
            Db::val('SELECT id FROM receipts WHERE id=? FOR UPDATE', [$id]); $r = self::get($id); Money::open($r['created_at']);
            if (Db::val('SELECT 1 FROM receipts WHERE parent_id=? LIMIT 1', [$id])) throw new UserError('За цим приходом є повернення постачальнику. Спершу скасуйте його.');
            if (Db::val('SELECT 1 FROM money WHERE receipt_id=? LIMIT 1', [$id])) throw new UserError('За цей прихід є оплата. Спершу видаліть її в розділі «Гроші».');
            foreach ($r['items'] as $i) {
                if (!$r['legacy']) Products::move((int)$i['product_id'], -$i['qty'], 'fix', ['note' => ($r['parent_id'] ? 'Скасовано повернення' : 'Скасовано прихід') . " №{$r['num']}"]);
                if ($i['order_item_id']) { Db::run("UPDATE order_items SET buy='ordered' WHERE id=? AND buy='got'", [$i['order_item_id']]); if ($i['order_id']) { $o = Orders::row((int)$i['order_id']); if (Orders::statuses()[$o['status_id']]['code'] === 'pack') Orders::setStatus((int)$o['id'], (int)Orders::byCode('wait')['id'], 'прихід скасовано'); } }
            }
            Db::run('UPDATE stock_moves SET receipt_id=NULL WHERE receipt_id=?', [$id]);
            Db::run('DELETE FROM receipt_items WHERE receipt_id=?', [$id]);
            Db::run('DELETE FROM receipts WHERE id=?', [$id]);
        });
        return ['ok' => true];
    }
}
