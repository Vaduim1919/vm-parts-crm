<?php
// Звіти за гроші, повернення, склад; борги; розширена картка клієнта.
final class More {
    private static function per(array $f): array { $ok = fn($v) => preg_match('/^\d{4}-\d\d-\d\d$/', (string)$v); $a = $ok($f['from'] ?? '') ? $f['from'] : date('Y-m-01'); $b = $ok($f['to'] ?? '') ? $f['to'] : date('Y-m-d'); return [$a, $b, ["$a 00:00:00", "$b 23:59:59"]]; }
    /** Такий самий за довжиною період перед вибраним; цілий місяць порівнюється з попереднім місяцем. */
    static function prev(string $a, string $b): array {
        if (substr($a, 8) === '01' && $b === date('Y-m-t', strtotime($a))) { $x = date('Y-m-01', strtotime("$a -1 day")); return [$x, date('Y-m-t', strtotime($x))]; }
        if (substr($a, 8) === '01' && substr($a, 0, 7) === substr($b, 0, 7)) { $x = date('Y-m-01', strtotime("$a -1 day")); return [$x, substr($x, 0, 8) . sprintf('%02d', min((int)substr($b, 8), (int)date('t', strtotime($x))))]; }
        $n = (int)round((strtotime("$b 12:00") - strtotime("$a 12:00")) / 86400) + 1;
        return [date('Y-m-d', strtotime("$a -$n days")), date('Y-m-d', strtotime("$a -1 day"))];
    }
    static function flow(array $f): array {
        Auth::need('reports'); Auth::need('money'); [$a, $b, $p] = self::per($f);
        $acc = Db::all("SELECT a.id,a.name,a.active,COALESCE(SUM(IF(m.created_at<?,m.amount,0)),0) start0, COALESCE(SUM(IF(m.created_at BETWEEN ? AND ? AND m.amount>0,m.amount,0)),0) plus, COALESCE(SUM(IF(m.created_at BETWEEN ? AND ? AND m.amount<0,m.amount,0)),0) minus FROM accounts a LEFT JOIN money m ON m.account_id=a.id GROUP BY a.id,a.name,a.active,a.sort ORDER BY a.sort,a.id", [$p[0], ...$p, ...$p]);
        foreach ($acc as &$x) { foreach (['start0', 'plus', 'minus'] as $k) $x[$k] = (float)$x[$k]; $x['end0'] = round($x['start0'] + $x['plus'] + $x['minus'], 2); } unset($x);
        $cat = fn(string $s) => Db::all("SELECT IF(category='','Без статті',category) name, COUNT(*) n, ABS(SUM(amount)) total FROM money WHERE kind<>'transfer' AND amount$s AND created_at BETWEEN ? AND ? GROUP BY IF(category='','Без статті',category) ORDER BY total DESC", $p);
        return ['from' => $a, 'to' => $b, 'accounts' => array_values(array_filter($acc, fn($x) => $x['active'] || $x['plus'] || $x['minus'] || $x['start0'])), 'in' => $cat('>0'), 'out' => $cat('<0'),
            'months' => Db::all("SELECT DATE_FORMAT(created_at,'%Y-%m') m, COALESCE(SUM(IF(amount>0,amount,0)),0) plus, -COALESCE(SUM(IF(amount<0,amount,0)),0) minus FROM money WHERE kind NOT IN('transfer','opening') AND created_at>=? GROUP BY DATE_FORMAT(created_at,'%Y-%m') ORDER BY m", [date('Y-m-01 00:00:00', strtotime(substr($b, 0, 7) . '-01 -11 months'))])];
    }
    static function returns(array $f): array {
        Auth::need('reports'); [$a, $b, $p] = self::per($f); $x = Auth::can('profit');
        $W = 'FROM returns r WHERE r.created_at BETWEEN ? AND ?';
        $s = Db::one("SELECT COUNT(DISTINCT r.order_id) n, COALESCE(SUM(r.qty),0) qty, COALESCE(SUM(r.qty*r.price),0) total, COALESCE(SUM(IF(r.bad=1,r.qty*r.cost,0)),0) cost $W", $p);
        $sold = (float)Db::val("SELECT COALESCE(SUM(o.total),0) FROM orders o JOIN statuses s ON s.id=o.status_id WHERE s.stage='done' AND o.closed_at BETWEEN ? AND ?", $p);
        return ['from' => $a, 'to' => $b, 'sum' => $x ? $s : array_diff_key($s, ['cost' => 1]), 'sold' => $sold,
            'reasons' => Db::all("SELECT IF(r.reason='','Не вказано',r.reason) name, SUM(r.qty) qty, SUM(r.qty*r.price) total $W GROUP BY IF(r.reason='','Не вказано',r.reason) HAVING qty>0 ORDER BY total DESC", $p),
            'products' => Db::all("SELECT r.product_id, r.name, SUM(r.qty) qty, SUM(r.qty*r.price) total $W GROUP BY r.product_id,r.name HAVING qty>0 ORDER BY qty DESC,total DESC LIMIT 30", $p),
            'rows' => Db::all("SELECT r.*,o.num order_num,c.name client,u.name user FROM returns r LEFT JOIN orders o ON o.id=r.order_id LEFT JOIN contacts c ON c.id=o.client_id LEFT JOIN users u ON u.id=r.user_id WHERE r.created_at BETWEEN ? AND ? ORDER BY r.id DESC LIMIT 300", $p),
            'suppliers' => $x ? Db::all("SELECT r.id,r.num,r.total,r.note,r.created_at,c.name supplier FROM receipts r LEFT JOIN contacts c ON c.id=r.supplier_id WHERE r.parent_id IS NOT NULL AND r.created_at BETWEEN ? AND ? ORDER BY r.id DESC LIMIT 200", $p) : []];
    }
    static function stock(array $f): array {
        Auth::need('reports'); Auth::need('profit'); $d = min(1000, max(7, (int)($f['days'] ?? 90))); $cut = date('Y-m-d H:i:s', time() - $d * 86400);
        $grp = fn(string $k, string $j = '') => Db::all("SELECT $k name, COUNT(*) n, SUM(p.qty) qty, SUM(p.qty*p.cost) cost, SUM(p.qty*p.price) total FROM products p $j WHERE p.active=1 AND p.qty>0 GROUP BY $k ORDER BY cost DESC LIMIT 30");
        $L = "(SELECT MAX(o.created_at) FROM order_items i JOIN orders o ON o.id=i.order_id JOIN statuses s ON s.id=o.status_id WHERE i.product_id=p.id AND s.stage<>'cancel')"; $R = "(SELECT MAX(r.created_at) FROM receipt_items i JOIN receipts r ON r.id=i.receipt_id WHERE i.product_id=p.id AND i.qty>0)";
        $dead = Db::all("SELECT * FROM (SELECT p.id,p.name,p.sku,p.qty,p.cost,p.qty*p.cost total,$L sold_at,$R got_at FROM products p WHERE p.active=1 AND p.qty>0) t WHERE (sold_at IS NULL OR sold_at<?) AND (got_at IS NULL OR got_at<?) ORDER BY total DESC LIMIT 200", [$cut, $cut]);
        return ['days' => $d, 'sum' => Db::one('SELECT COUNT(*) n, COALESCE(SUM(qty),0) qty, COALESCE(SUM(qty*cost),0) cost, COALESCE(SUM(qty*price),0) total FROM products WHERE active=1 AND qty>0'), 'cats' => $grp("IF(p.category='','Без категорії',p.category)"), 'suppliers' => $grp("COALESCE(c.name,'Не вказано')", 'LEFT JOIN contacts c ON c.id=p.supplier_id'), 'dead' => $dead,
            'offs' => Db::all("SELECT m.created_at,m.note,m.qty,m.cost,p.name,p.id FROM stock_moves m JOIN products p ON p.id=m.product_id WHERE m.kind='writeoff' ORDER BY m.id DESC LIMIT 50")];
    }
    static function debts(): array {
        Auth::need('money');
        $o = Db::all("SELECT o.id,o.num,o.total,o.paid,o.total-o.paid debt,o.status_id,COALESCE(o.arrived_at,o.status_at) since,o.client_id,c.name client,c.phone,s.code,s.stage FROM orders o JOIN statuses s ON s.id=o.status_id LEFT JOIN contacts c ON c.id=o.client_id WHERE s.stage IN('ship','done') AND COALESCE(s.code,'')<>'returning' AND o.total>o.paid+0.009 ORDER BY o.status_at LIMIT 1000");
        $road = array_values(array_filter($o, fn($x) => in_array($x['code'], ['sent', 'arrived'], true))); $owe = array_values(array_filter($o, fn($x) => !in_array($x['code'], ['sent', 'arrived'], true)));
        $sup = Auth::can('profit') ? array_values(array_filter(Db::all("SELECT * FROM (SELECT c.id,c.name,c.phone,COALESCE(c.debt0,0)+COALESCE((SELECT SUM(r.total) FROM receipts r WHERE r.supplier_id=c.id AND r.legacy=0),0)+COALESCE((SELECT SUM(m.amount) FROM money m WHERE m.contact_id=c.id AND m.kind='supplier' AND m.ext IS NULL),0) debt FROM contacts c WHERE c.is_supplier=1) t ORDER BY debt DESC"), fn($x) => abs($x['debt']) > 0.009)) : [];
        return ['road' => $road, 'owe' => $owe, 'suppliers' => $sup];
    }
    /** Усе, що показує картка клієнта понад самі поля. */
    static function contact(array $c): array {
        $id = (int)$c['id']; $x = Auth::can('profit');
        $s = Db::one("SELECT COUNT(*) n, COALESCE(SUM(s.stage='done'),0) done, COALESCE(SUM(s.stage='cancel' OR s.code='returning'),0) refused, COALESCE(SUM(IF(s.stage='done',o.total,0)),0) total, COALESCE(SUM(IF(s.stage='done',o.profit,0)),0) profit, COALESCE(SUM(IF(s.stage IN('ship','done') AND COALESCE(s.code,'')<>'returning',o.total-o.paid,0)),0) debt, MIN(o.created_at) first_at, MAX(o.created_at) last_at FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.client_id=?", [$id]);
        $s['returned'] = (float)Db::val('SELECT COALESCE(SUM(r.qty*r.price),0) FROM returns r JOIN orders o ON o.id=r.order_id WHERE o.client_id=?', [$id]); $s['done'] = (int)$s['done']; $s['refused'] = (int)$s['refused'];
        if (!$x) unset($s['profit']);
        $cars = Db::all('SELECT id,car,vin,plate FROM contact_cars WHERE contact_id=? ORDER BY id DESC', [$id]); $was = array_map(fn($k) => mb_strtolower($k['car']), $cars);
        foreach (array_unique(array_filter([$c['car'], ...Db::col("SELECT car FROM orders WHERE client_id=? AND car<>'' GROUP BY car ORDER BY MAX(id) DESC LIMIT 10", [$id])])) as $k) if (!in_array(mb_strtolower($k), $was, true)) $cars[] = ['id' => 0, 'car' => $k, 'vin' => '', 'plate' => ''];
        $o = ['stat' => $s, 'cars' => $cars, 'notes' => Db::all('SELECT n.*,u.name user FROM contact_notes n LEFT JOIN users u ON u.id=n.user_id WHERE n.contact_id=? ORDER BY n.id DESC LIMIT 100', [$id]),
            'tasks' => Db::all(Tasks::SEL . 'WHERE t.done_at IS NULL AND (t.contact_id=? OR o.client_id=?) ORDER BY t.due_at IS NULL,t.due_at LIMIT 50', [$id, $id]),
            'goods' => Db::all("SELECT i.product_id,i.name,i.sku,SUM(i.qty-i.ret) qty,SUM((i.qty-i.ret)*i.price) total,MAX(o.created_at) last_at FROM order_items i JOIN orders o ON o.id=i.order_id JOIN statuses s ON s.id=o.status_id WHERE o.client_id=? AND s.stage<>'cancel' GROUP BY i.product_id,i.name,i.sku HAVING qty>0 ORDER BY last_at DESC LIMIT 100", [$id]),
            'rets' => Db::all('SELECT r.*,o.num order_num FROM returns r JOIN orders o ON o.id=r.order_id WHERE o.client_id=? ORDER BY r.id DESC LIMIT 100', [$id]),
            'pays' => Db::all("SELECT m.id,m.amount,m.category,m.note,m.created_at,a.name account,o.num order_num,o.id order_id,r.num receipt_num FROM money m JOIN accounts a ON a.id=m.account_id LEFT JOIN orders o ON o.id=m.order_id LEFT JOIN receipts r ON r.id=m.receipt_id WHERE (o.client_id=?" . ($c['is_supplier'] && Auth::can('money') ? " OR (m.contact_id=? AND m.order_id IS NULL)" : '') . ') ORDER BY m.created_at DESC,m.id DESC LIMIT 100', $c['is_supplier'] && Auth::can('money') ? [$id, $id] : [$id])];
        if ($c['is_supplier'] && $x) {
            $o['sup'] = ['total' => (float)Db::val('SELECT COALESCE(SUM(total),0) FROM receipts WHERE supplier_id=?', [$id]), 'debt' => (float)($c['debt0'] ?? 0) + (float)Db::val('SELECT COALESCE(SUM(total),0) FROM receipts WHERE supplier_id=? AND legacy=0', [$id]) + (float)Db::val("SELECT COALESCE(SUM(amount),0) FROM money WHERE contact_id=? AND kind='supplier' AND ext IS NULL", [$id])];
            $z = fn(string $q) => (float)Db::val($q, [$id]); $o['ro'] = ['in' => $z('SELECT COALESCE(SUM(total),0) FROM receipts WHERE supplier_id=? AND legacy=1 AND total>0'), 'back' => -$z('SELECT COALESCE(SUM(total),0) FROM receipts WHERE supplier_id=? AND legacy=1 AND total<0'), 'paid' => -$z("SELECT COALESCE(SUM(amount),0) FROM money WHERE contact_id=? AND order_id IS NULL AND kind<>'transfer' AND ext IS NOT NULL")];
            $o['bought'] = Db::all('SELECT i.product_id,p.name,p.sku,SUM(i.qty) qty,SUM(i.qty*i.price) total,MAX(r.created_at) last_at,SUBSTRING_INDEX(GROUP_CONCAT(i.price ORDER BY r.id DESC),\',\',1) cost FROM receipt_items i JOIN receipts r ON r.id=i.receipt_id JOIN products p ON p.id=i.product_id WHERE r.supplier_id=? GROUP BY i.product_id,p.name,p.sku HAVING qty>0 ORDER BY last_at DESC LIMIT 100', [$id]);
        }
        return $o;
    }
    static function carSave(array $d): array {
        $c = (int)($d['contact_id'] ?? 0); Db::val('SELECT 1 FROM contacts WHERE id=?', [$c]) ?? throw new UserError('Клієнта не знайдено');
        $r = ['car' => s($d['car'] ?? '', 190), 'vin' => mb_strtoupper(preg_replace('/\s+/', '', s($d['vin'] ?? '', 40))), 'plate' => mb_strtoupper(s($d['plate'] ?? '', 20))]; if ($r['car'] === '') throw new UserError('Вкажіть авто');
        $id = idOrNull($d['id'] ?? 0); if ($id) Db::run('UPDATE contact_cars SET car=?,vin=?,plate=? WHERE id=? AND contact_id=?', [...array_values($r), $id, $c]); else $id = Db::insert('contact_cars', $r + ['contact_id' => $c, 'created_at' => now()]);
        return ['id' => $id];
    }
    static function carDelete(int $id): array { Db::run('DELETE FROM contact_cars WHERE id=?', [$id]); return ['ok' => true]; }
    static function note(array $d): array { $c = (int)($d['id'] ?? 0); Db::val('SELECT 1 FROM contacts WHERE id=?', [$c]) ?? throw new UserError('Клієнта не знайдено'); if (($t = s($d['text'] ?? '', 3000)) === '') throw new UserError('Напишіть коментар'); return ['id' => Db::insert('contact_notes', ['contact_id' => $c, 'user_id' => Auth::id(), 'text' => $t, 'created_at' => now()])]; }
    static function noteDelete(int $id): array { $n = Db::one('SELECT * FROM contact_notes WHERE id=?', [$id]) ?? throw new UserError('Коментар не знайдено'); if ((int)$n['user_id'] !== Auth::id()) Auth::need('delete'); Db::run('DELETE FROM contact_notes WHERE id=?', [$id]); return ['ok' => true]; }
    /** Вставка з Excel: за списком артикулів віддає знайдені товари. */
    static function match(array $d): array {
        $o = []; foreach (array_slice(array_unique(array_filter(array_map(fn($x) => skuN($x), (array)($d['skus'] ?? [])))), 0, 1000) as $k) if ($p = Db::one("SELECT id,name,sku,price FROM products WHERE active=1 AND (sku_n=? OR code=? OR barcode=?) ORDER BY sku_n=? DESC,qty>0 DESC,id LIMIT 1", [$k, $k, $k, $k])) $o[$k] = $p;
        $r = []; foreach ((array)($d['skus'] ?? []) as $s) if (is_scalar($s) && isset($o[skuN($s)])) $r[(string)$s] = $o[skuN($s)];
        return ['map' => (object)$r];
    }
    static function receiptEdit(array $d): array {
        Auth::need('stock');
        return Db::tx(function () use ($d) {
            $r = Db::one('SELECT * FROM receipts WHERE id=? FOR UPDATE', [(int)($d['id'] ?? 0)]) ?? throw new UserError('Прихід не знайдено'); $u = [];
            if (array_key_exists('invoice', $d)) $u['invoice'] = s($d['invoice'], 60); if (array_key_exists('note', $d)) $u['note'] = s($d['note']);
            if (preg_match('/^\d{4}-\d\d-\d\d$/', $t = (string)($d['date'] ?? '')) && $t !== substr($r['created_at'], 0, 10)) { if ($t > date('Y-m-d')) throw new UserError('Дата ще не настала'); $u['created_at'] = $t . substr($r['created_at'], 10); }
            if (array_key_exists('supplier_id', $d) && idOrNull($d['supplier_id']) !== idOrNull($r['supplier_id'])) {
                if ($r['parent_id']) throw new UserError('Постачальник змінюється в самому приході'); $s = idOrNull($d['supplier_id']); if ($s) Db::val('SELECT 1 FROM contacts WHERE id=? AND is_supplier=1', [$s]) ?? throw new UserError('Постачальника не знайдено');
                $u['supplier_id'] = $s; Db::run("UPDATE money SET contact_id=? WHERE kind='supplier' AND receipt_id IN(SELECT id FROM receipts WHERE id=? OR parent_id=?)", [$s, $r['id'], $r['id']]); Db::run('UPDATE receipts SET supplier_id=? WHERE parent_id=?', [$s, $r['id']]);
            }
            Db::update('receipts', (int)$r['id'], $u); return ['id' => (int)$r['id']];
        });
    }
    static function moneyEdit(array $d): array {
        Auth::need('money');
        return Db::tx(function () use ($d) {
            $m = Db::one('SELECT * FROM money WHERE id=? FOR UPDATE', [(int)($d['id'] ?? 0)]) ?? throw new UserError('Операцію не знайдено'); $u = ['note' => s($d['note'] ?? $m['note'])];
            if (in_array($m['kind'], ['expense', 'income'], true) && !$m['staff_id'] && s($d['category'] ?? '') !== '') $u['category'] = s($d['category'], 80);
            if (preg_match('/^\d{4}-\d\d-\d\d$/', $t = (string)($d['created_at'] ?? '')) && $t !== substr($m['created_at'], 0, 10)) { if ($t > date('Y-m-d')) throw new UserError('Дата ще не настала'); $u['created_at'] = $t . substr($m['created_at'], 10); }
            foreach (array_filter([(int)$m['id'], (int)$m['pair_id']]) as $i) Db::update('money', $i, $u); return ['id' => (int)$m['id']];
        });
    }
}
