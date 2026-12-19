<?php
// Замовлення: збереження, рух по статусах, списання складу, оплати.
final class Orders {
    const SHIP = ['np' => 'Нова Пошта', 'ukr' => 'Укрпошта', 'pickup' => 'Самовивіз', 'other' => 'Інше'];
    const PAY = ['cod' => 'Накладений платіж', 'fop' => 'На рахунок ФОП', 'prom' => 'Пром-оплата', 'cash' => 'Готівка', 'card' => 'На картку'];
    private static array $st = [];
    /** Незакриті замовлення з RO App, старші за місяць: їх видно окремо, щоб не ховали сьогоднішню роботу. */
    const OLD = "o.legacy=1 AND o.created_at<NOW()-INTERVAL 30 DAY AND s.stage IN('new','work','ship')";

    static function statuses(): array {
        if (!self::$st) foreach (Db::all('SELECT * FROM statuses ORDER BY sort,id') as $r) self::$st[$r['id']] = $r;
        return self::$st;
    }
    static function flush(): void { self::$st = []; }
    static function byCode(string $c): array { foreach (self::statuses() as $s) if ($s['code'] === $c) return $s; throw new UserError("Немає статусу $c"); }
    static function log(int $id, string $text, string $kind = 'log'): void {
        Db::insert('events', ['order_id' => $id, 'user_id' => Auth::id(), 'kind' => $kind, 'text' => $text, 'created_at' => now()]);
    }
    static function row(int $id): array {
        return Db::one('SELECT * FROM orders WHERE id=?', [$id]) ?? throw new UserError('Замовлення не знайдено');
    }
    private static function hide(array $o): array {
        if (!Auth::can('profit')) {
            unset($o['cost'], $o['profit'], $o['fee']);
            if (isset($o['items'])) foreach ($o['items'] as &$i) unset($i['cost']);
        }
        return $o;
    }

    private static function where(array $f): array {
        $w = ['1=1']; $p = [];
        if ($q = s($f['q'] ?? '', 80)) {
            $c = ['c.name LIKE ?', 'o.ttn LIKE ?', 'o.note LIKE ?', 'o.car LIKE ?', 'o.ext_id=?', 'EXISTS(SELECT 1 FROM order_items x WHERE x.order_id=o.id AND (x.name LIKE ? OR x.sku LIKE ?))'];
            array_push($p, like($q), like($q), like($q), like($q), $q, like($q), like($q));
            $d = preg_replace('/\D/', '', $q);
            if ($d !== '') { $c[] = 'o.num=?'; $p[] = strlen($d) < 10 ? (int)$d : 0; }
            if (strlen($d) >= 4) { $c[] = 'c.phone_n LIKE ?'; $p[] = like(ltrim($d, '0')); }
            $w[] = '(' . implode(' OR ', $c) . ')';
        }
        inF($f, 'manager', 'COALESCE(o.manager_id,0)', $w, $p); inF($f, 'source', "IF(o.source='','-',o.source)", $w, $p); inF($f, 'status', 'o.status_id', $w, $p); inF($f, 'ship', 'o.ship', $w, $p); inF($f, 'pay', 'o.pay', $w, $p);
        if ($v = $f['supplier'] ?? []) { $q = []; $x = []; inF(['s' => $v], 's', 'x.supplier_id', $q, $x); if ($q) { $w[] = 'EXISTS(SELECT 1 FROM order_items x WHERE x.order_id=o.id AND ' . $q[0] . ')'; array_push($p, ...$x); } }
        match ($f['paid'] ?? '') { 'yes' => $w[] = 'o.paid>=o.total AND o.total>0', 'no' => $w[] = 'o.paid<=0 AND o.total>0', 'part' => $w[] = 'o.paid>0 AND o.paid<o.total', default => null };
        if (!empty($f['returned'])) $w[] = 'EXISTS(SELECT 1 FROM order_items x WHERE x.order_id=o.id AND x.ret>0)';
        rangeF($f, 'sum', 'o.total', $w, $p); rangeF($f, 'closed', 'o.closed_at', $w, $p);
        if ($v = idOrNull($f['client'] ?? 0)) { $w[] = 'o.client_id=?'; $p[] = $v; }
        if ($v = s($f['from'] ?? '')) { $w[] = 'o.created_at>=?'; $p[] = "$v 00:00:00"; }
        if ($v = s($f['to'] ?? '')) { $w[] = 'o.created_at<=?'; $p[] = "$v 23:59:59"; }
        $days = (int)Set::get('stuck_days', 3);
        switch ($f['focus'] ?? '') {
            case 'stuck': $w[] = "s.code='arrived' AND COALESCE(o.arrived_at,o.status_at)<?"; $p[] = date('Y-m-d H:i:s', time() - $days * 86400); break;
            case 'debt': $w[] = "s.stage IN('ship','done') AND o.total>o.paid"; break;
            case 'alert': $w[] = "o.alert<>''"; break;
            case 'old': $w[] = self::OLD; break;
            case 'nottn': $w[] = "s.code='sent' AND o.ship IN('np','ukr') AND o.ttn=''"; break;
        }
        return [implode(' AND ', $w), $p];
    }
    const CARD = "o.id,o.num,o.status_id,o.status_at,o.total,o.paid,o.source,o.ship,o.ship_city,o.ttn,o.track_text,o.track_code,o.arrived_at,o.pay,o.note,o.alert,o.car,o.created_at,o.profit,o.manager_id,o.legacy,(SELECT COUNT(*) FROM order_items z WHERE z.order_id=o.id AND z.buy='need') need_n,c.name client,c.phone,
        (SELECT x.name FROM order_items x WHERE x.order_id=o.id ORDER BY x.sort,x.id LIMIT 1) item,(SELECT COUNT(*) FROM order_items x WHERE x.order_id=o.id) items_n,(SELECT COUNT(*) FROM events e WHERE e.order_id=o.id AND e.kind='comment') comments,(SELECT MIN(t.due_at) FROM tasks t WHERE t.order_id=o.id AND t.done_at IS NULL) task_at,EXISTS(SELECT 1 FROM order_items x WHERE x.order_id=o.id AND x.ret>0) returned";
    const FROM = ' FROM orders o JOIN statuses s ON s.id=o.status_id LEFT JOIN contacts c ON c.id=o.client_id ';

    static function board(array $f): array {
        [$w, $p] = self::where($f); if (($f['focus'] ?? '') !== 'old' && s($f['q'] ?? '') === '') $w .= ' AND NOT (' . self::OLD . ')';
        $out = [];
        $sum = [];
        foreach (Db::all('SELECT o.status_id, COUNT(*) n, SUM(o.total) total' . self::FROM . "WHERE $w AND s.on_board=1 GROUP BY o.status_id", $p) as $r) $sum[$r['status_id']] = $r;
        $lim = min(400, max(40, (int)($f['limit'] ?? 40)));
        foreach (self::statuses() as $s) {
            if (!$s['on_board']) continue;
            $x = $sum[$s['id']] ?? null;
            // «На відділенні» — найдовше лежачі зверху, решта — найновіші
            $ord = $s['code'] === 'arrived' ? 'COALESCE(o.arrived_at,o.status_at)' : 'o.num DESC';
            $out[] = ['id' => $s['id'], 'n' => (int)($x['n'] ?? 0), 'total' => $x['total'] ?? 0,
                'cards' => $x ? array_map([self::class, 'hide'], Db::all('SELECT ' . self::CARD . self::FROM . "WHERE $w AND o.status_id=? ORDER BY $ord LIMIT $lim", [...$p, $s['id']])) : []];
        }
        return ['cols' => $out, 'focus' => self::focus()];
    }
    static function focus(): array {
        $r = [];
        foreach (['stuck', 'nottn', 'alert', 'debt', 'old'] as $k) {
            [$w, $p] = self::where(['focus' => $k]); if ($k !== 'old') $w .= ' AND NOT (' . self::OLD . ')';
            $r[$k] = Db::one('SELECT COUNT(*) n, COALESCE(SUM(o.total-o.paid),0) sum' . self::FROM . "WHERE $w", $p);
        }
        return $r;
    }
    static function list(array $f): array {
        [$w, $p] = self::where($f);
        $sorts = ['num' => 'o.num', 'total' => 'o.total', 'client' => 'c.name', 'status' => 's.sort', 'created_at' => 'o.created_at', 'profit' => 'o.profit'];
        $s = $sorts[$f['sort'] ?? 'num'] ?? 'o.num';
        if ($s === 'o.profit' && !Auth::can('profit')) $s = 'o.num'; // порядок теж видає приховане
        $d = ($f['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
        $per = !empty($f['all']) ? 100000 : 50;
        $off = (max(1, (int)($f['page'] ?? 1)) - 1) * $per;
        return ['rows' => array_map([self::class, 'hide'], Db::all('SELECT ' . self::CARD . self::FROM . "WHERE $w ORDER BY $s $d, o.id DESC LIMIT $per OFFSET $off", $p)),
            'sum' => Db::one('SELECT COUNT(*) n, COALESCE(SUM(o.total),0) total, COALESCE(SUM(o.total-o.paid),0) debt' . self::FROM . "WHERE $w", $p), 'per' => $per];
    }

    static function get(int $id): array {
        $o = self::row($id);
        $o['client'] = $o['client_id'] ? Contacts::brief((int)$o['client_id']) : null;
        $o['items'] = Db::all('SELECT i.*, p.qty stock, p.place, s.name supplier FROM order_items i LEFT JOIN products p ON p.id=i.product_id LEFT JOIN contacts s ON s.id=i.supplier_id WHERE i.order_id=? ORDER BY i.sort,i.id', [$id]);
        $o['events'] = Db::all('SELECT e.*, u.name user FROM events e LEFT JOIN users u ON u.id=e.user_id WHERE e.order_id=? ORDER BY e.id DESC', [$id]);
        $o['files'] = Db::all('SELECT id,name,mime,size,created_at FROM files WHERE order_id=? ORDER BY id', [$id]);
        $o['pays'] = Db::all('SELECT m.id,m.amount,m.kind,m.category,m.note,m.created_at,a.name account FROM money m JOIN accounts a ON a.id=m.account_id WHERE m.order_id=? ORDER BY m.id', [$id]);
        $o['nv'] = Db::all("SELECT id,amount,status,created_at,paid_at FROM nvpay WHERE order_id=? AND status<>'expired' ORDER BY id DESC LIMIT 5", [$id]);
        $o['fis'] = Db::all('SELECT id,kind,amount,ret,how,status,err,fcode,rel,created_at,done_at FROM fiscal WHERE order_id=? ORDER BY id', [$id]); $o['fis_left'] = max(0, round($o['total'] - Fisc::issued($id), 2));
        $o['tasks'] = Tasks::forOrder($id);
        return self::hide($o);
    }

    static function save(array $d): array {
        $push = false; $r = Db::tx(function () use ($d, &$push) {
            $push = false;
            $id = idOrNull($d['id'] ?? 0);
            $old = $id ? Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$id]) : null;
            if ($id && !$old) throw new UserError('Замовлення не знайдено');
            if ($old && isset($d['ver']) && (int)$d['ver'] !== (int)$old['ver']) throw new UserError('Це замовлення щойно змінив хтось інший. Відкрийте його ще раз, щоб не затерти чужі зміни.');
            $items = array_values(array_filter((array)($d['items'] ?? []), fn($i) => s($i['name'] ?? '') !== ''));
            if (!$items) throw new UserError('Додайте хоча б один товар');
            $cl = (array)($d['client'] ?? []);
            if (s($cl['name'] ?? '') === '' && phoneN($cl['phone'] ?? '') === '') throw new UserError('Вкажіть телефон або ім’я клієнта');
            $cid = Contacts::fromOrder($cl, $d);
            $row = ['client_id' => $cid];
            foreach (['source' => 40, 'car' => 190, 'ship_city' => 190, 'ship_city_ref' => 40, 'ship_wh' => 255, 'ship_wh_ref' => 40, 'ttn' => 40] as $k => $len) if (array_key_exists($k, $d)) $row[$k] = s($d[$k], $len);
            if (isset($row['ttn'])) $row['ttn'] = preg_replace('/\s+/', '', $row['ttn']);
            foreach (['note', 'client_note'] as $k) if (array_key_exists($k, $d)) $row[$k] = s($d[$k], 5000);
            if (isset(self::SHIP[$d['ship'] ?? ''])) $row['ship'] = $d['ship'];
            if (isset(self::PAY[$d['pay'] ?? ''])) $row['pay'] = $d['pay'];
            if (array_key_exists('discount', $d)) $row['discount'] = max(0, n($d['discount']));
            if (array_key_exists('fee', $d) && Auth::can('profit')) $row['fee'] = max(0, n($d['fee']));
            if (array_key_exists('manager_id', $d)) $row['manager_id'] = idOrNull($d['manager_id']);
            $row['updated_at'] = now();
            if (!$old) {
                $row += ['manager_id' => Auth::id(), 'num' => self::nextNum(), 'status_id' => self::byCode('new')['id'], 'status_at' => now(), 'created_at' => ($at = strtotime(s($d['created_at'] ?? ''))) ? date('Y-m-d H:i:s', $at) : now()];
                foreach (['ext_cab', 'ext_id'] as $k) if (!empty($d[$k])) $row[$k] = s($d[$k], 40);
                $id = Db::insert('orders', $row);
                self::log($id, 'Створено замовлення');
            } else {
                if (isset($row['ttn']) && $row['ttn'] !== $old['ttn']) { $row += ['ttn_ref' => '', 'track_code' => null, 'track_text' => '', 'track_at' => null]; $push = $row['ttn'] !== ''; }
                Db::update('orders', $id, $row + ['ver' => $old['ver'] + 1]);
                $ch = [];
                foreach (['ship_city' => 'місто', 'ship_wh' => 'відділення', 'ttn' => 'ТТН', 'discount' => 'знижка', 'ship' => 'доставка', 'pay' => 'оплата', 'note' => 'примітка'] as $k => $nm)
                    if (isset($row[$k]) && (string)$row[$k] !== (string)$old[$k] && !(is_numeric($old[$k]) && (float)$old[$k] == (float)$row[$k])) $ch[] = $nm;
                if ($ch) self::log($id, 'Змінено: ' . implode(', ', $ch));
            }
            self::saveItems($id, $items);
            self::recalc($id);
            if (!$old && ($pre = n($d['prepay'] ?? 0)) > 0) { // передоплата записується разом із новим замовленням
                if ($pre > (float)self::row($id)['total'] + 0.01) throw new UserError('Передоплата більша за суму замовлення');
                self::pay(['id' => $id, 'amount' => $pre, 'account_id' => $d['prepay_acc'] ?? 0, 'note' => 'Передоплата']);
            }
            self::syncStock($id);
            return ['id' => $id];
        });
        if ($push) self::ttnOut($r['id']);
        return $r;
    }
    /** ТТН, вписана вручну, йде на Prom так само, як створена в CRM. Збій Prom збереженню не заважає. */
    private static function ttnOut(int $id): void { try { Prom::sendTtn($id); } catch (Throwable $e) { logErr('ttn→prom ' . $e->getMessage()); } }
    /** Змінити статус одразу багатьом. Старі замовлення з RO App закриваються без руху кас. */
    static function bulk(array $d): array {
        $ids = !empty($d['all']) ? array_column(self::list(['all' => 1] + (array)($d['f'] ?? []))['rows'], 'id') : array_map('intval', (array)($d['ids'] ?? []));
        $sid = (int)($d['status_id'] ?? 0); if (!$ids) throw new UserError('Нічого не вибрано'); @set_time_limit(300);
        $code = (self::statuses()[$sid] ?? throw new UserError('Немає такого статусу'))['code']; $n = 0; $skip = 0;
        foreach (array_chunk($ids, 100) as $part) Db::tx(function () use ($part, $sid, $code, &$n, &$skip) {
            foreach ($part as $id) {
                $o = self::row((int)$id);
                if ($code === 'done' && !$o['legacy'] && $o['total'] > $o['paid'] + 0.01) { $skip++; continue; } // нові закриваються лише з оплатою
                self::setStatus((int)$id, $sid); if ($o['legacy']) RoApi::settle((int)$id); $n++;
            }
        });
        return ['n' => $n, 'skip' => $skip];
    }
    /** Посилання для клієнта: створюється за потреби; вимкнене більше не відкривається, нове буде іншим. */
    static function link(int $id, bool $off): array {
        $o = self::row($id);
        if ($off) { Db::update('orders', $id, ['pub' => null]); self::log($id, 'Публічне посилання вимкнено'); return ['k' => '']; }
        if (!$o['pub']) { Db::run('UPDATE orders SET pub=? WHERE id=? AND pub IS NULL', [bin2hex(random_bytes(16)), $id]); self::log($id, 'Створено публічне посилання'); }
        return ['k' => (string)Db::val('SELECT pub FROM orders WHERE id=?', [$id])];
    }
    static function nextNum(): int {
        Db::lockNum();
        return max((int)Db::val('SELECT MAX(num) FROM orders') + 1, (int)Set::get('order_start', 1));
    }
    private static function saveItems(int $id, array $items): void {
        $was = [];
        foreach (Db::all('SELECT * FROM order_items WHERE order_id=?', [$id]) as $r) $was[$r['id']] = $r;
        $first = !$was;
        $head = self::row($id); $legacy = (bool)$head['legacy']; $out = (bool)self::statuses()[$head['status_id']]['stock_out'];
        $seen = [];
        foreach ($items as $k => $i) {
            $pid = idOrNull($i['product_id'] ?? 0);
            $o = $was[(int)($i['id'] ?? 0)] ?? null;
            $qty = n($i['qty'] ?? 1);
            if ($qty <= 0) throw new UserError('Кількість має бути більшою за нуль: ' . s($i['name']));
            if ($o && $qty < $o['ret']) throw new UserError('Повернуто більше, ніж лишається в замовленні: ' . s($i['name']));
            $r = ['name' => s($i['name']), 'sku' => s($i['sku'] ?? '', 80), 'qty' => $qty, 'price' => n($i['price'] ?? 0), 'supplier_id' => idOrNull($i['supplier_id'] ?? 0), 'sort' => $k];
            // товар завжди є в довіднику, щоб закупка і склад бачили його
            $r['product_id'] = $pid ?: Products::ensure($r['sku'], $r['name'], $r['price'], array_key_exists('cost', $i) ? n($i['cost']) : 0, $r['supplier_id']);
            if (array_key_exists('cost', $i) && Auth::can('profit')) $r['cost'] = n($i['cost']);
            elseif (!$o) $r['cost'] = (float)Db::val('SELECT cost FROM products WHERE id=?', [$r['product_id']]);
            if (!$o || (int)$o['product_id'] !== (int)$r['product_id'] || (float)$o['qty'] < $qty && in_array($o['buy'], ['stock', 'got'], true)) {
                $free = Products::free($r['product_id'], $id) + ($o && $out && (int)$o['product_id'] === (int)$r['product_id'] ? $o['qty'] - $o['ret'] : 0);
                foreach ($items as $kk => $ii) if ($kk < $k && idOrNull($ii['product_id'] ?? 0) === $r['product_id']) $free -= n($ii['qty'] ?? 1);
                $r['buy'] = $free >= $qty ? (($o['buy'] ?? '') === 'got' && (int)$o['product_id'] === (int)$r['product_id'] ? 'got' : 'stock') : 'need';
            }
            if ($legacy) $r['buy'] = 'stock'; // перенесені замовлення склад не чіпають
            elseif (in_array($i['buy'] ?? '', ['stock', 'need', 'ordered'], true) && ($r['buy'] ?? $o['buy'] ?? '') !== 'got' && !empty($i['buy_set'])) $r['buy'] = $i['buy'];
            if ($o) { Db::update('order_items', $o['id'], $r); $seen[$o['id']] = 1; }
            else { Db::insert('order_items', $r + ['order_id' => $id]); if (!$first) self::log($id, 'Додано товар: ' . $r['name']); }
        }
        foreach (array_diff_key($was, $seen) as $x) { Db::run('DELETE FROM order_items WHERE id=?', [$x['id']]); self::log($id, 'Прибрано товар: ' . $x['name']); }
    }
    static function recalc(int $id): void {
        $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$id]) ?? throw new UserError('Замовлення не знайдено'); // одночасні оплати рахуються по черзі
        $t = Db::one('SELECT COALESCE(SUM((qty-ret)*price),0) total, COALESCE(SUM((qty-ret)*cost),0) cost FROM order_items WHERE order_id=?', [$id]);
        $total = max(0, round($t['total'] - $o['discount'], 2));
        $u = ['total' => $total, 'cost' => $t['cost']];
        $u['paid'] = $o['paid0'] + (float)Db::val("SELECT COALESCE(SUM(amount),0) FROM money WHERE order_id=? AND kind='order'", [$id]);
        if (!$o['legacy']) $u['profit'] = self::statuses()[$o['status_id']]['stage'] === 'cancel' ? 0 : round($total - $t['cost'] - $o['fee'], 2);
        Db::update('orders', $id, $u);
    }
    /** Склад приводиться до того, що має бути за статусом: скільки б разів не викликати, результат той самий. */
    static function syncStock(int $id): void {
        $o = self::row($id);
        if ($o['legacy']) return;
        $want = [];
        if (self::statuses()[$o['status_id']]['stock_out'])
            foreach (Db::all('SELECT product_id, SUM(qty-ret) qty, MAX(cost) cost FROM order_items WHERE order_id=? AND product_id IS NOT NULL GROUP BY product_id', [$id]) as $r) $want[$r['product_id']] = $r;
        $have = [];
        foreach (Db::all("SELECT product_id, SUM(qty) qty FROM stock_moves WHERE order_id=? AND kind='order' GROUP BY product_id", [$id]) as $r) $have[$r['product_id']] = -$r['qty'];
        foreach (array_keys($want + $have) as $pid) {
            $diff = round(($want[$pid]['qty'] ?? 0) - ($have[$pid] ?? 0), 2);
            if ($diff != 0) Products::move((int)$pid, -$diff, 'order', ['order_id' => $id, 'cost' => $want[$pid]['cost'] ?? 0, 'note' => $diff > 0 ? "Замовлення №{$o['num']}" : "Повернення із замовлення №{$o['num']}"]);
        }
    }

    static function setStatus(int $id, int $sid, string $why = ''): void {
        Db::tx(function () use ($id, $sid, $why) {
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$id]) ?? throw new UserError('Замовлення не знайдено');
            $new = self::statuses()[$sid] ?? throw new UserError('Немає такого статусу');
            if ((int)$o['status_id'] === $sid) return;
            $u = ['status_id' => $sid, 'status_at' => now(), 'updated_at' => now(), 'ver' => $o['ver'] + 1,
                'closed_at' => in_array($new['stage'], ['done', 'cancel'], true) ? now() : null];
            if ($new['code'] === 'arrived' && !$o['arrived_at']) $u['arrived_at'] = now();
            if (in_array($new['stage'], ['done', 'cancel'], true)) $u['alert'] = '';
            Db::update('orders', $id, $u);
            self::log($id, self::statuses()[$o['status_id']]['name'] . ' → ' . $new['name'] . ($why ? " ($why)" : ''), 'status');
            self::recalc($id);
            self::syncStock($id);
        });
    }
    /** Куди замовлення має піти далі, зважаючи на товари. */
    static function route(int $id): string {
        $b = Db::col('SELECT DISTINCT buy FROM order_items WHERE order_id=?', [$id]);
        return in_array('need', $b, true) ? 'buy' : (in_array('ordered', $b, true) ? 'wait' : 'pack');
    }
    /** $got: товар щойно прийнято, тож нове замовлення вже в роботі й рухається далі саме. $hold: прихід записали наперед, товар ще їде. */
    static function reroute(int $id, bool $got = false, bool $hold = false): void {
        $o = self::row($id);
        if ($hold) { if (self::statuses()[$o['status_id']]['code'] === 'new') self::setStatus($id, (int)self::byCode('buy')['id']); return; }
        if (in_array(self::statuses()[$o['status_id']]['code'], $got ? ['new', 'buy', 'wait'] : ['buy', 'wait'], true)) self::setStatus($id, (int)self::byCode(self::route($id))['id']);
    }
    /** Одна кнопка «наступний крок». */
    static function next(array $d): array {
        $id = (int)($d['id'] ?? 0); $push = false;
        $res = Db::tx(function () use ($d, $id, &$push) {
            $push = false; $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$id]) ?? throw new UserError('Замовлення не знайдено');
            $go = fn(string $c, string $w = '') => self::setStatus($id, (int)self::byCode($c)['id'], $w);
            $code = self::statuses()[$o['status_id']]['code'];
            if (isset($d['from']) && $d['from'] !== $code) throw new UserError('Статус уже змінився. Оновіть сторінку.');
            switch ($code) {
                case 'new': $go(self::route($id)); break;
                case 'buy':
                    Db::run("UPDATE order_items SET buy='ordered' WHERE order_id=? AND buy='need'", [$id]);
                    $go(self::route($id)); break;
                case 'wait': throw new UserError('Прийміть товар на склад');
                case 'pack':
                    if ($t = preg_replace('/\s+/', '', s($d['ttn'] ?? '', 40))) { if ($t !== $o['ttn']) { Db::update('orders', $id, ['ttn' => $t, 'ttn_ref' => '', 'track_code' => null, 'track_text' => '']); self::log($id, "ТТН $t"); $push = true; } }
                    if ($o['ship'] === 'pickup') self::finish($id, $d); else $go('sent');
                    break;
                case 'sent': $go('arrived'); break;
                case 'arrived': self::finish($id, $d); break;
                case 'taken': self::finish($id, $d); break;
                case 'returning': $go('refused', 'посилка повернулась на склад'); break;
                default: throw new UserError('Для цього статусу немає наступного кроку');
            }
            return ['id' => $id];
        });
        if ($push) self::ttnOut($id);
        return $res;
    }
    /** Копійки, яких ніхто не доплатить (накладений платіж буває лише в гривнях), стають знижкою, щоб замовлення закрилося. */
    static function even(int $id): void {
        $o = self::row($id); $x = round($o['total'] - $o['paid'], 2);
        if ($o['legacy'] || $x <= 0 || $x >= 1 || $o['paid'] <= 0 || Db::val("SELECT 1 FROM fiscal WHERE order_id=? AND status<>'ERROR' LIMIT 1", [$id])) return;
        Db::update('orders', $id, ['discount' => round($o['discount'] + $x, 2)]); self::log($id, 'Округлення ' . money($x)); self::recalc($id);
    }
    private static function finish(int $id, array $d): void {
        if (n($d['amount'] ?? 0) > 0) { self::pay(['id' => $id, 'amount' => $d['amount'], 'account_id' => $d['account_id'] ?? 0]); self::even($id); }
        $o = self::row($id);
        self::setStatus($id, (int)self::byCode($o['paid'] + 0.01 >= $o['total'] ? 'done' : 'taken')['id']);
    }
    static function pay(array $d): array {
        $id = (int)$d['id'];
        $o = self::row($id);
        $a = n($d['amount'] ?? 0);
        if ($a == 0) throw new UserError('Вкажіть суму');
        Db::tx(function () use ($d, $id, $o, $a) {
            if ($a < 0 && -$a > (float)Db::val('SELECT paid FROM orders WHERE id=? FOR UPDATE', [$id]) + 0.01) throw new UserError('Клієнт заплатив менше, ніж ви повертаєте');
            $acc = Money::account((int)($d['account_id'] ?? 0));
            Db::insert('money', ['account_id' => $acc['id'], 'amount' => $a, 'kind' => 'order', 'category' => $a > 0 ? 'Оплата замовлення' : 'Повернення клієнту', 'order_id' => $id, 'contact_id' => $o['client_id'], 'note' => s($d['note'] ?? ''), 'user_id' => Auth::id(), 'created_at' => now()]);
            self::log($id, ($a > 0 ? 'Оплата ' : 'Повернення коштів ') . money(abs($a)) . ' — ' . $acc['name'], 'pay');
            self::recalc($id); if ($a > 0 && self::statuses()[$o['status_id']]['code'] === 'taken') self::even($id); $o = self::row($id);
            if ($a > 0 && !$o['legacy'] && self::statuses()[$o['status_id']]['code'] === 'taken' && $o['paid'] + 0.01 >= $o['total']) self::setStatus($id, (int)self::byCode('done')['id'], 'оплачено повністю'); // чекали лише на гроші
        });
        return ['id' => $id];
    }
    static function unpay(array $d): array {
        $m = Db::one("SELECT * FROM money WHERE id=? AND kind='order'", [(int)$d['id']]) ?? throw new UserError('Оплату не знайдено');
        Auth::need('delete'); Money::open($m['created_at']);
        Db::tx(function () use ($m) {
            $paid = (float)Db::val('SELECT paid FROM orders WHERE id=? FOR UPDATE', [$m['order_id']]);
            Db::val('SELECT id FROM money WHERE id=? FOR UPDATE', [$m['id']]) ?? throw new UserError('Цю оплату вже видалено');
            if ($m['amount'] > 0 && $paid - $m['amount'] < -0.01 && $paid >= 0) throw new UserError('З цієї оплати клієнту вже повернули гроші. Спершу видаліть повернення.');
            Db::run('DELETE FROM money WHERE id=?', [$m['id']]);
            self::log((int)$m['order_id'], 'Видалено оплату ' . money($m['amount']), 'pay');
            self::recalc((int)$m['order_id']);
        });
        return ['id' => (int)$m['order_id']];
    }
    static function delete(int $id): array {
        Auth::need('delete');
        Db::tx(function () use ($id) {
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$id]) ?? throw new UserError('Замовлення не знайдено'); // хтось міг саме зараз змінювати статус
            if (Db::val('SELECT 1 FROM money WHERE order_id=? LIMIT 1', [$id])) throw new UserError('У замовленні є оплати. Спершу видаліть їх або переведіть замовлення у «Відмова».');
            if (Db::val('SELECT 1 FROM fiscal WHERE order_id=? LIMIT 1', [$id]) || Db::val("SELECT 1 FROM nvpay WHERE order_id=? AND status<>'expired' LIMIT 1", [$id])) throw new UserError('За замовленням є чек або онлайн-оплата. Переведіть його у «Відмова».');
            foreach (Db::all("SELECT product_id, SUM(qty) qty FROM stock_moves WHERE order_id=? AND kind='order' GROUP BY product_id", [$id]) as $r) if ($r['qty'] != 0) Products::move((int)$r['product_id'], -$r['qty'], 'fix', ['note' => "Видалено замовлення №{$o['num']}"]);
            Db::run('UPDATE stock_moves SET order_id=NULL WHERE order_id=?', [$id]);
            foreach (Db::all('SELECT path FROM files WHERE order_id=?', [$id]) as $f) @unlink(dataDir('files') . '/' . $f['path']);
            foreach (['files', 'events', 'order_items', 'tasks', 'returns'] as $t) Db::run("DELETE FROM $t WHERE order_id=?", [$id]);
            Db::run('UPDATE leads SET order_id=NULL WHERE order_id=?', [$id]);
            Db::run('DELETE FROM orders WHERE id=?', [$id]);
        });
        return ['ok' => true];
    }
}
