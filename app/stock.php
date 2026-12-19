<?php
// Повернення, списання, переоблік, зарплата.
final class Returns {
    /** Повернення від клієнта: rets = [id позиції => скільки всього повернуто]; товар іде на склад або одразу списується як брак. */
    static function client(array $d): array {
        $id = (int)($d['id'] ?? 0);
        return Db::tx(function () use ($d, $id) {
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$id]) ?? throw new UserError('Замовлення не знайдено');
            $s = Orders::statuses()[$o['status_id']];
            if (!in_array($s['stage'], ['ship', 'done'], true)) throw new UserError('Повернення робиться для відправлених замовлень. Тут просто змініть товари або скасуйте замовлення.');
            $any = false;
            foreach ((array)($d['rets'] ?? []) as $iid => $v) {
                $i = Db::one('SELECT * FROM order_items WHERE id=? AND order_id=? FOR UPDATE', [(int)$iid, $id]) ?? throw new UserError('Товар не знайдено в замовленні');
                $r = n($v); if ($r < 0 || $r > $i['qty']) throw new UserError("Можна повернути від 0 до {$i['qty']} шт: {$i['name']}");
                $diff = round($r - $i['ret'], 2); if ($diff == 0) continue; $any = true;
                Db::update('order_items', (int)$i['id'], ['ret' => $r]);
                // Скасовують повернення: спершу те, що списали як брак, інакше товар зникне зі складу двічі.
                $badN = $diff > 0 ? (!empty($d['bad']) ? $diff : 0.0) : -min(-$diff, max(0, (float)Db::val('SELECT COALESCE(SUM(qty),0) FROM returns WHERE item_id=? AND bad=1', [$i['id']])));
                foreach ([[$badN, 1], [round($diff - $badN, 2), 0]] as [$q, $b]) if ($q != 0) Db::insert('returns', ['order_id' => $id, 'item_id' => $i['id'], 'product_id' => $i['product_id'], 'name' => $i['name'], 'qty' => $q, 'price' => $i['price'], 'cost' => $i['cost'], 'bad' => $b, 'reason' => $diff > 0 ? s($d['reason'] ?? '', 80) : s(Db::val('SELECT reason FROM returns WHERE item_id=? AND bad=? AND qty>0 ORDER BY id DESC LIMIT 1', [$i['id'], $b]) ?? '', 80), 'user_id' => Auth::id(), 'created_at' => now()]);
                if ($o['legacy']) { // склад за перенесеним замовленням не вівся, тому повернення рахується окремо
                    if ($i['product_id']) Products::move((int)$i['product_id'], $diff, 'return', ['order_id' => $id, 'cost' => $i['cost'], 'note' => "Повернення із замовлення №{$o['num']}"]);
                    Db::run('UPDATE orders SET profit=profit-? WHERE id=?', [round($diff * ($i['price'] - $i['cost']), 2), $id]);
                }
                Orders::log($id, $diff > 0 ? "Клієнт повернув: {$i['name']}, {$diff} шт" . (!empty($d['bad']) ? ' (брак)' : '') . (s($d['reason'] ?? '') !== '' ? '. Причина: ' . s($d['reason'], 80) : '') : "Повернення скасовано: {$i['name']}, " . abs($diff) . ' шт');
                // Порядок важливий: склад не має піти в мінус навіть на мить.
                $off = fn() => $badN != 0 && $i['product_id'] ? Products::move((int)$i['product_id'], -$badN, 'writeoff', ['cost' => (float)$i['cost'], 'note' => ($badN > 0 ? 'Брак' : 'Скасовано брак') . ", повернення №{$o['num']}"]) : null;
                if ($badN < 0) $off(); Orders::syncStock($id); if ($badN > 0) $off();
            }
            Orders::recalc($id);
            if (($m = n($d['refund'] ?? 0)) > 0) {
                if ($m > $o['paid'] + 0.01) throw new UserError('Клієнт заплатив менше: ' . money($o['paid']));
                Orders::pay(['id' => $id, 'amount' => -$m, 'account_id' => $d['account_id'] ?? 0, 'note' => 'Повернення товару']);
            } elseif (!$any) throw new UserError('Вкажіть, скільки повернули');
            Db::run('UPDATE orders SET ver=ver+1,updated_at=? WHERE id=?', [now(), $id]);
            return ['id' => $id];
        });
    }
    /** Повернення постачальнику: прихід із мінусом, тому борг і склад рахуються самі. */
    static function supplier(array $d): array {
        Auth::need('stock');
        return Db::tx(function () use ($d) {
            $r = Db::one('SELECT * FROM receipts WHERE id=? FOR UPDATE', [(int)($d['id'] ?? 0)]) ?? throw new UserError('Прихід не знайдено');
            if ($r['parent_id']) throw new UserError('Це вже повернення');
            $L = []; $tot = 0; $sum = [];
            foreach ((array)($d['lines'] ?? []) as $iid => $v) {
                $q = n($v); if ($q == 0) continue; if ($q < 0) throw new UserError('Кількість має бути більшою за нуль');
                $i = Db::one('SELECT i.*,p.name,p.qty have FROM receipt_items i JOIN products p ON p.id=i.product_id WHERE i.id=? AND i.receipt_id=? FOR UPDATE', [(int)$iid, $r['id']]) ?? throw new UserError('Товар не знайдено в приході');
                $was = -(float)Db::val('SELECT COALESCE(SUM(x.qty),0) FROM receipt_items x JOIN receipts y ON y.id=x.receipt_id WHERE y.parent_id=? AND x.product_id=?', [$r['id'], $i['product_id']]);
                $all = (float)Db::val('SELECT SUM(qty) FROM receipt_items WHERE receipt_id=? AND product_id=?', [$r['id'], $i['product_id']]);
                $was += $sum[$i['product_id']] ?? 0; $sum[$i['product_id']] = ($sum[$i['product_id']] ?? 0) + $q; $i['have'] -= $sum[$i['product_id']] - $q; // той самий товар двома рядками
                if ($q > $all - $was + 0.001 || $q > $i['qty']) throw new UserError("З цього приходу можна повернути не більше " . max(0, min($i['qty'], $all - $was)) . " шт: {$i['name']}");
                if ($q > $i['have'] + 0.001) throw new UserError("На складі лише {$i['have']} шт: {$i['name']}");
                $L[] = [(int)$i['product_id'], $q, (float)$i['price']]; $tot += $q * $i['price'];
            }
            if (!$L) throw new UserError('Вкажіть, скільки повертаєте');
            Db::lockNum();
            $num = (int)Db::val('SELECT COALESCE(MAX(num),0)+1 FROM receipts');
            $id = Db::insert('receipts', ['num' => $num, 'parent_id' => $r['id'], 'supplier_id' => $r['supplier_id'], 'invoice' => $r['invoice'], 'total' => -round($tot, 2), 'note' => s($d['note'] ?? '') ?: "Повернення за приходом №{$r['num']}", 'user_id' => Auth::id(), 'created_at' => now()]);
            foreach ($L as [$p, $q, $pr]) { Db::insert('receipt_items', ['receipt_id' => $id, 'product_id' => $p, 'qty' => -$q, 'price' => $pr]); Products::move($p, -$q, 'return', ['receipt_id' => $id, 'cost' => $pr, 'note' => "Повернення постачальнику №$num"]); }
            if (($m = n($d['refund'] ?? 0)) > round($tot, 2) + 0.01) throw new UserError('Повернення на ' . money($tot) . ', більше постачальник повернути не може. Решту запишіть окремою операцією в «Грошах».');
            if ($m > 0) Money::add(['account_id' => $d['account_id'] ?? 0, 'amount' => $m, 'kind' => 'supplier', 'category' => 'Повернення від постачальника', 'contact_id' => $r['supplier_id'], 'receipt_id' => $id, 'note' => "Повернення №$num"]);
            return ['id' => $id, 'num' => $num];
        });
    }
    static function writeoff(array $d): array {
        Auth::need('stock'); $q = n($d['qty'] ?? 0); if ($q <= 0) throw new UserError('Вкажіть кількість');
        return Db::tx(function () use ($d, $q) {
            $p = Db::one('SELECT * FROM products WHERE id=? FOR UPDATE', [(int)($d['id'] ?? 0)]) ?? throw new UserError('Товар не знайдено');
            if ($q > $p['qty'] + 0.001) throw new UserError($p['qty'] > 0 ? "На складі лише {$p['qty']} шт" : 'Цього товару немає на складі');
            Products::move((int)$p['id'], -$q, 'writeoff', ['cost' => $p['cost'], 'note' => 'Списано: ' . (s($d['note'] ?? '', 200) ?: 'без причини')]);
            return ['id' => (int)$p['id']];
        });
    }
}

final class Counts {
    private static function row(int $id, bool $open = true): array {
        Auth::need('stock'); $c = Db::one('SELECT * FROM counts WHERE id=?', [$id]) ?? throw new UserError('Переоблік не знайдено');
        if ($open && $c['closed_at']) throw new UserError('Цей переоблік уже завершено'); return $c;
    }
    private static function scope(array $c): array { $w = ['p.active=1']; $p = []; if ($c['category'] !== '') { $w[] = 'p.category=?'; $p[] = $c['category']; } if ($c['supplier_id']) { $w[] = 'p.supplier_id=?'; $p[] = $c['supplier_id']; } return [implode(' AND ', $w), $p]; }
    static function list(): array {
        Auth::need('stock');
        return ['rows' => Db::all('SELECT c.*,u.name user,s.name supplier,(SELECT COUNT(*) FROM count_items i WHERE i.count_id=c.id) n FROM counts c LEFT JOIN users u ON u.id=c.user_id LEFT JOIN contacts s ON s.id=c.supplier_id ORDER BY c.id DESC LIMIT 50'), 'categories' => Db::col("SELECT DISTINCT category FROM products WHERE category<>'' AND active=1 ORDER BY category")];
    }
    static function start(array $d): array { Auth::need('stock'); return ['id' => Db::insert('counts', ['category' => s($d['category'] ?? '', 120), 'supplier_id' => idOrNull($d['supplier_id'] ?? 0), 'user_id' => Auth::id(), 'created_at' => now()])]; }
    static function get(int $id): array {
        $c = self::row($id, false); [$w, $p] = self::scope($c);
        $sql = 'SELECT p.id,p.name,p.sku,p.barcode,p.code,p.place,p.qty,p.cost,i.fact,i.expected FROM products p ' . ($c['closed_at'] ? 'JOIN' : 'LEFT JOIN') . ' count_items i ON i.product_id=p.id AND i.count_id=? ' . ($c['closed_at'] ? '' : "WHERE i.id IS NOT NULL OR ($w AND p.qty<>0) ") . "ORDER BY p.place='',p.place,p.name LIMIT 3000";
        $c['rows'] = Db::all($sql, $c['closed_at'] ? [$id] : [$id, ...$p]);
        if (!Auth::can('profit')) foreach ($c['rows'] as &$r) unset($r['cost']);
        return $c;
    }
    static function set(array $d): array {
        $c = self::row((int)($d['id'] ?? 0)); $pid = (int)($d['product_id'] ?? 0);
        $p = Db::one('SELECT id,qty FROM products WHERE id=?', [$pid]) ?? throw new UserError('Товар не знайдено');
        if (($d['fact'] ?? '') === '' || $d['fact'] === null) Db::run('DELETE FROM count_items WHERE count_id=? AND product_id=?', [$c['id'], $pid]);
        else { $f = n($d['fact']); if ($f < 0) throw new UserError('Кількість не може бути від’ємною'); Db::run('INSERT INTO count_items (count_id,product_id,expected,fact) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE expected=VALUES(expected),fact=VALUES(fact)', [$c['id'], $pid, $p['qty'], $f]); }
        return ['ok' => true];
    }
    /** Сканер або артикул + Enter: додає одну штуку. */
    static function scan(array $d): array {
        $c = self::row((int)($d['id'] ?? 0)); $q = s($d['q'] ?? '', 80); $k = skuN($q); $own = preg_match('/^29(\d{8})$/', $q, $m) ? (int)$m[1] : 0; if ($q === '') throw new UserError('Порожній код');
        $f = Db::all("SELECT id,name,qty FROM products WHERE active=1 AND (barcode=? OR code=? OR (sku_n<>'' AND sku_n=?) OR id=?) ORDER BY barcode=? DESC,qty>0 DESC LIMIT 3", [$q, $q, $k, $own, $q]);
        if (!$f) throw new UserError("Не знайдено: $q");
        Db::run('INSERT INTO count_items (count_id,product_id,expected,fact) VALUES (?,?,?,1) ON DUPLICATE KEY UPDATE expected=VALUES(expected),fact=fact+1', [$c['id'], $f[0]['id'], $f[0]['qty']]);
        return ['name' => $f[0]['name'], 'fact' => (float)Db::val('SELECT fact FROM count_items WHERE count_id=? AND product_id=?', [$c['id'], $f[0]['id']])];
    }
    static function close(array $d): array {
        return Db::tx(function () use ($d) {
            $c = self::row((int)($d['id'] ?? 0)); Db::one('SELECT id FROM counts WHERE id=? AND closed_at IS NULL FOR UPDATE', [$c['id']]) ?? throw new UserError('Цей переоблік уже завершено');
            if (!empty($d['zero'])) { [$w, $p] = self::scope($c); Db::run("INSERT INTO count_items (count_id,product_id,expected,fact) SELECT ?,p.id,p.qty,0 FROM products p WHERE $w AND p.qty<>0 AND NOT EXISTS(SELECT 1 FROM count_items i WHERE i.count_id=? AND i.product_id=p.id)", [$c['id'], ...$p, $c['id']]); }
            $L = Db::all('SELECT i.*,p.cost FROM count_items i JOIN products p ON p.id=i.product_id WHERE i.count_id=?', [$c['id']]); if (!$L) throw new UserError('Ще нічого не пораховано');
            $n = 0; $sum = 0;
            foreach ($L as $i) { $diff = round($i['fact'] - $i['expected'], 2); if ($diff == 0) continue; Products::move((int)$i['product_id'], $diff, 'count', ['cost' => $i['cost'], 'note' => "Переоблік №{$c['id']}"]); $n++; $sum += $diff * $i['cost']; }
            Db::update('counts', (int)$c['id'], ['closed_at' => now(), 'changed' => $n, 'total' => round($sum, 2)]);
            return ['changed' => $n];
        });
    }
    static function cancel(int $id): array { self::row($id); Db::tx(function () use ($id) { Db::run('DELETE FROM count_items WHERE count_id=?', [$id]); Db::run('DELETE FROM counts WHERE id=?', [$id]); }); return ['ok' => true]; }
}

final class Payroll {
    static function month(array $d): array {
        Auth::need('reports'); Auth::need('profit'); Auth::need('money');
        $m = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($d['month'] ?? '')) ? $d['month'] : date('Y-m'); $p = ["$m-01 00:00:00", date('Y-m-t 23:59:59', strtotime("$m-01"))]; $o = [];
        foreach (Db::all('SELECT id,name,active,pay_pct,pay_base,pay_fix FROM users ORDER BY active DESC,id') as $u) {
            $s = Db::one("SELECT COUNT(*) n, COALESCE(SUM(o.total),0) total, COALESCE(SUM(o.profit),0) profit FROM orders o JOIN statuses s ON s.id=o.status_id WHERE s.stage='done' AND o.manager_id=? AND o.closed_at BETWEEN ? AND ?", [$u['id'], ...$p]);
            $paid = -(float)Db::val('SELECT COALESCE(SUM(amount),0) FROM money WHERE staff_id=? AND pay_for=?', [$u['id'], $m]);
            $acc = round(max(0, $u['pay_base'] === 'total' ? $s['total'] : $s['profit']) * $u['pay_pct'] / 100 + $u['pay_fix'], 2);
            if (!$u['active'] && $paid == 0 && !$s['n']) continue;
            $o[] = $u + ['n' => (int)$s['n'], 'total' => $s['total'], 'profit' => $s['profit'], 'acc' => $acc, 'paid' => $paid, 'left' => round($acc - $paid, 2)];
        }
        return ['month' => $m, 'rows' => $o];
    }
    static function rate(array $d): array {
        if (Auth::$u['role'] !== 'owner') throw new UserError('Ставки змінює лише власник');
        Db::val('SELECT 1 FROM users WHERE id=?', [(int)($d['id'] ?? 0)]) ?? throw new UserError('Працівника не знайдено');
        Db::update('users', (int)$d['id'], ['pay_pct' => min(100, max(0, n($d['pay_pct'] ?? 0))), 'pay_fix' => max(0, n($d['pay_fix'] ?? 0)), 'pay_base' => ($d['pay_base'] ?? '') === 'total' ? 'total' : 'profit']);
        return ['ok' => true];
    }
    static function pay(array $d): array {
        Auth::need('money'); Auth::need('reports'); $u = Db::one('SELECT id,name FROM users WHERE id=?', [(int)($d['staff_id'] ?? 0)]) ?? throw new UserError('Працівника не знайдено');
        $a = n($d['amount'] ?? 0); if ($a <= 0) throw new UserError('Вкажіть суму'); if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string)($d['month'] ?? ''))) throw new UserError('Вкажіть місяць');
        return Db::tx(function () use ($d, $u, $a) { $id = Money::add(['account_id' => $d['account_id'] ?? 0, 'amount' => -$a, 'kind' => 'expense', 'category' => 'Зарплата', 'note' => $u['name'] . ', за ' . date('m.Y', strtotime($d['month'] . '-01'))]); Db::update('money', $id, ['staff_id' => $u['id'], 'pay_for' => $d['month']]); return ['id' => $id]; });
    }
}
