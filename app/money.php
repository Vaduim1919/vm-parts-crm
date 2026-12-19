<?php
// Каси, звіти, звернення, працівники, налаштування, копії.
final class Money {
    const OUT = ['Реклама', 'Доставка', 'Комісія Prom', 'Оренда', 'Зарплата', 'Податки', 'Пакування', 'Пальне', 'Інше'];
    static function account(int $id): array { return Db::one('SELECT * FROM accounts WHERE id=? AND active=1', [$id]) ?? throw new UserError('Виберіть касу або рахунок'); }
    static function accounts(): array {
        $bal = Auth::can('money') ? ',COALESCE((SELECT SUM(amount) FROM money m WHERE m.account_id=a.id),0) balance' : '';
        return Db::all("SELECT a.id,a.name,a.kind,a.active$bal FROM accounts a WHERE a.active=1 ORDER BY a.sort,a.id");
    }
    /** Закритий період: після звірки старі гроші й приходи не змінює ніхто, доки власник не відкриє дату. */
    static function open(string $at): void { $l = (string)Set::get('lock_date', ''); if ($l !== '' && substr($at, 0, 10) <= $l) throw new UserError('Період до ' . date('d.m.Y', strtotime($l)) . ' закрито. Відкрити його може власник: Налаштування → Безпека.'); }
    static function add(array $d): int {
        $a = self::account((int)($d['account_id'] ?? 0));
        if (n($d['amount']) == 0) throw new UserError('Вкажіть суму');
        $at = day($d['created_at'] ?? ''); if ($at !== '') self::open($at);
        return Db::insert('money', ['account_id' => $a['id'], 'amount' => n($d['amount']), 'kind' => $d['kind'], 'category' => s($d['category'] ?? '', 80), 'order_id' => idOrNull($d['order_id'] ?? 0), 'receipt_id' => idOrNull($d['receipt_id'] ?? 0), 'contact_id' => idOrNull($d['contact_id'] ?? 0), 'pair_id' => idOrNull($d['pair_id'] ?? 0), 'note' => s($d['note'] ?? ''), 'user_id' => Auth::id(), 'created_at' => $at !== '' && $at !== date('Y-m-d') ? "$at 12:00:00" : now()]);
    }
    static function save(array $d): array {
        Auth::need('money');
        $a = abs(n($d['amount'] ?? 0));
        return Db::tx(function () use ($d, $a) {
            switch ($d['type'] ?? '') {
                case 'out': return ['id' => self::add(['amount' => -$a, 'kind' => 'expense', 'category' => s($d['category'] ?? '') ?: 'Інше'] + $d)];
                case 'in': return ['id' => self::add(['amount' => $a, 'kind' => 'income', 'category' => s($d['category'] ?? '') ?: 'Інший прихід'] + $d)];
                case 'supplier': if (!idOrNull($d['contact_id'] ?? 0)) throw new UserError('Виберіть постачальника'); return ['id' => self::add(['amount' => -$a, 'kind' => 'supplier', 'category' => 'Оплата постачальнику'] + $d)];
                case 'supback': if (!idOrNull($d['contact_id'] ?? 0)) throw new UserError('Виберіть постачальника'); return ['id' => self::add(['amount' => $a, 'kind' => 'supplier', 'category' => 'Повернення від постачальника'] + $d)];
                case 'transfer':
                    if ((int)($d['to_id'] ?? 0) === (int)($d['account_id'] ?? 0)) throw new UserError('Виберіть дві різні каси');
                    $x = self::add(['amount' => -$a, 'kind' => 'transfer', 'category' => 'Переказ між касами'] + $d);
                    $y = self::add(['amount' => $a, 'kind' => 'transfer', 'category' => 'Переказ між касами', 'account_id' => $d['to_id'], 'pair_id' => $x] + $d);
                    Db::update('money', $x, ['pair_id' => $y]);
                    return ['id' => $x];
                case 'fix':
                    $acc = self::account((int)$d['account_id']);
                    $diff = round(n($d['amount']) - (float)Db::val('SELECT COALESCE(SUM(amount),0) FROM money WHERE account_id=?', [$acc['id']]), 2);
                    if ($diff == 0) throw new UserError('Залишок уже такий');
                    return ['id' => self::add(['amount' => $diff, 'kind' => 'opening', 'category' => 'Коригування залишку'] + $d)];
            }
            throw new UserError('Невідома операція');
        });
    }
    static function list(array $f): array {
        $w = ['1=1']; $p = [];
        inF($f, 'account', 'm.account_id', $w, $p); inF($f, 'kind', 'm.kind', $w, $p); inF($f, 'category', 'm.category', $w, $p); inF($f, 'user', 'm.user_id', $w, $p); rangeF($f, 'sum', 'ABS(m.amount)', $w, $p);
        if ($v = s($f['from'] ?? '')) { $w[] = 'm.created_at>=?'; $p[] = "$v 00:00:00"; }
        if ($v = s($f['to'] ?? '')) { $w[] = 'm.created_at<=?'; $p[] = "$v 23:59:59"; }
        if ($q = s($f['q'] ?? '', 80)) { $w[] = '(m.note LIKE ? OR m.category LIKE ? OR c.name LIKE ? OR o.num=?)'; array_push($p, like($q), like($q), like($q), (int)$q); }
        $w = implode(' AND ', $w);
        $per = !empty($f['all']) ? 100000 : 50; $off = (max(1, (int)($f['page'] ?? 1)) - 1) * $per;
        $from = 'FROM money m JOIN accounts a ON a.id=m.account_id LEFT JOIN contacts c ON c.id=m.contact_id LEFT JOIN orders o ON o.id=m.order_id LEFT JOIN users u ON u.id=m.user_id LEFT JOIN receipts r ON r.id=m.receipt_id';
        $s = Db::one("SELECT COUNT(*) n, COALESCE(SUM(IF(m.amount>0 AND m.kind<>'transfer',m.amount,0)),0) plus, COALESCE(SUM(IF(m.amount<0 AND m.kind<>'transfer',m.amount,0)),0) minus $from WHERE $w", $p);
        return ['rows' => Db::all("SELECT m.*,a.name account,c.name contact,o.num order_num,r.num receipt_num,u.name user $from WHERE $w ORDER BY m.created_at DESC,m.id DESC LIMIT $per OFFSET $off", $p),
            'sum' => ['n' => (int)$s['n'], 'plus' => (float)$s['plus'], 'minus' => (float)$s['minus']], 'per' => $per, 'accounts' => self::accounts(), 'categories' => Db::col("SELECT category FROM money WHERE category<>'' GROUP BY category ORDER BY COUNT(*) DESC LIMIT 60")];
    }
    static function delete(int $id): array {
        Auth::need('money'); Auth::need('delete');
        $m = Db::one('SELECT * FROM money WHERE id=?', [$id]) ?? throw new UserError('Операцію не знайдено');
        if ($m['kind'] === 'order') return Orders::unpay(['id' => $id]); self::open($m['created_at']);
        Db::run('DELETE FROM money WHERE id=? OR id=?', [$id, $m['pair_id'] ?? 0]);
        return ['ok' => true];
    }
}

final class Reports {
    static function summary(array $f): array {
        $a = s($f['from'] ?? '') ?: date('Y-m-01'); $b = s($f['to'] ?? '') ?: date('Y-m-d');
        $p = ["$a 00:00:00", "$b 23:59:59"];
        $J = 'FROM orders o JOIN statuses s ON s.id=o.status_id';
        $created = Db::one("SELECT COUNT(*) n, COALESCE(SUM(o.total),0) total $J WHERE o.created_at BETWEEN ? AND ?", $p);
        $done = Db::one("SELECT COUNT(*) n, COALESCE(SUM(o.total),0) total, COALESCE(SUM(o.cost),0) cost, COALESCE(SUM(o.fee),0) fee, COALESCE(SUM(o.profit),0) profit $J WHERE s.stage='done' AND o.closed_at BETWEEN ? AND ?", $p);
        $ref = (int)Db::val("SELECT COUNT(*) $J WHERE s.stage='cancel' AND o.closed_at BETWEEN ? AND ?", $p);
        $exp = Db::all("SELECT category,-SUM(amount) total FROM money WHERE kind='expense' AND created_at BETWEEN ? AND ? GROUP BY category ORDER BY total DESC", $p);
        $inc = (float)Db::val("SELECT COALESCE(SUM(amount),0) FROM money WHERE kind='income' AND created_at BETWEEN ? AND ?", $p);
        $e = array_sum(array_column($exp, 'total'));
        [$pa, $pb] = More::prev($a, $b); $pp = ["$pa 00:00:00", "$pb 23:59:59"];
        $prev = Db::one("SELECT COUNT(*) n, COALESCE(SUM(o.total),0) total, COALESCE(SUM(o.profit),0) profit $J WHERE s.stage='done' AND o.closed_at BETWEEN ? AND ?", $pp) + ['from' => $pa, 'to' => $pb, 'created' => (int)Db::val("SELECT COUNT(*) $J WHERE o.created_at BETWEEN ? AND ?", $pp)];
        $off = (float)Db::val("SELECT COALESCE(SUM(-qty*cost),0) FROM stock_moves WHERE (kind='writeoff' OR kind='count') AND created_at BETWEEN ? AND ?", $p);
        $grp = fn(string $k, string $j = '') => Db::all("SELECT $k name, CAST(COALESCE(SUM(s.stage='done'),0) AS SIGNED) n, CAST(COALESCE(SUM(s.stage='cancel'),0) AS SIGNED) refused, COALESCE(SUM(IF(s.stage='done',o.total,0)),0) total, COALESCE(SUM(IF(s.stage='done',o.profit,0)),0) profit $J $j WHERE s.stage IN('done','cancel') AND o.closed_at BETWEEN ? AND ? GROUP BY $k ORDER BY total DESC LIMIT 20", $p);
        return ['prev' => $prev, 'returned' => (float)Db::val('SELECT COALESCE(SUM(qty*price),0) FROM returns WHERE created_at BETWEEN ? AND ?', $p), 'clients' => Db::all("SELECT c.id, COALESCE(c.name,'—') name, COUNT(*) n, SUM(o.total) total, SUM(o.profit) profit $J LEFT JOIN contacts c ON c.id=o.client_id WHERE s.stage='done' AND o.closed_at BETWEEN ? AND ? GROUP BY c.id,c.name ORDER BY total DESC LIMIT 20", $p), 'from' => $a, 'to' => $b, 'created' => $created, 'done' => $done, 'refused' => $ref, 'expenses' => $exp, 'expense' => $e, 'income' => $inc, 'off' => $off, 'net' => round($done['profit'] - $e + $inc - $off, 2),
            'days' => Db::all("SELECT DATE(o.created_at) d, COUNT(*) n, SUM(o.total) total $J WHERE o.created_at BETWEEN ? AND ? GROUP BY DATE(o.created_at) ORDER BY d", $p),
            'sources' => $grp("IF(o.source='','Не вказано',o.source)"), 'managers' => $grp("COALESCE(u.name,'—')", 'LEFT JOIN users u ON u.id=o.manager_id'),
            'products' => Db::all("SELECT i.name, i.sku, SUM(i.qty-i.ret) qty, SUM((i.qty-i.ret)*i.price) total, SUM((i.qty-i.ret)*(i.price-i.cost)) profit $J JOIN order_items i ON i.order_id=o.id WHERE s.stage='done' AND o.closed_at BETWEEN ? AND ? GROUP BY i.sku,i.name ORDER BY profit DESC LIMIT 20", $p),
            'suppliers' => Db::all('SELECT COALESCE(c.name,\'—\') name, COUNT(*) n, SUM(r.total) total FROM receipts r LEFT JOIN contacts c ON c.id=r.supplier_id WHERE r.created_at BETWEEN ? AND ? GROUP BY r.supplier_id,c.name ORDER BY total DESC LIMIT 20', $p)];
    }
}

final class Leads {
    const ST = ['new' => 'Нове', 'work' => 'В роботі', 'think' => 'Думає', 'done' => 'Замовив', 'lost' => 'Не купив'];
    static function list(array $f): array {
        $w = empty($f['closed']) ? "l.status IN('new','work','think')" : "l.status IN('done','lost')"; $p = [];
        $x = []; inF($f, 'source', 'l.source', $x, $p); inF($f, 'manager', 'l.manager_id', $x, $p); inF($f, 'status', 'l.status', $x, $p); rangeF(['a_from' => $f['from'] ?? '', 'a_to' => $f['to'] ?? ''], 'a', 'l.created_at', $x, $p); if ($x) $w .= ' AND ' . implode(' AND ', $x);
        if ($q = s($f['q'] ?? '', 80)) { $w .= ' AND (l.name LIKE ? OR l.phone LIKE ? OR l.text LIKE ? OR l.car LIKE ?)'; array_push($p, ...array_fill(0, 4, like($q))); }
        return ['rows' => Db::all("SELECT l.*,u.name manager,o.num order_num FROM leads l LEFT JOIN users u ON u.id=l.manager_id LEFT JOIN orders o ON o.id=l.order_id WHERE $w ORDER BY l.remind_at IS NULL, l.remind_at, l.id DESC LIMIT 300", $p)];
    }
    static function save(array $d): array {
        $r = [];
        foreach (['name' => 190, 'car' => 190, 'source' => 40, 'reason' => 80] as $k => $l) if (array_key_exists($k, $d)) $r[$k] = s($d[$k], $l);
        if (array_key_exists('phone', $d)) $r['phone'] = phoneF($d['phone']);
        if (array_key_exists('text', $d)) $r['text'] = s($d['text'], 5000);
        if (isset(self::ST[$d['status'] ?? ''])) $r['status'] = $d['status'];
        if (array_key_exists('order_id', $d)) $r['order_id'] = idOrNull($d['order_id']);
        if (array_key_exists('remind_at', $d)) { $t = strtotime(s($d['remind_at'])); $r['remind_at'] = $d['remind_at'] && $t ? date('Y-m-d H:i:s', $t) : null; $r['reminded'] = 0; }
        $id = idOrNull($d['id'] ?? 0);
        if (!$id && ($r['phone'] ?? '') === '' && ($r['text'] ?? '') === '' && ($r['name'] ?? '') === '') throw new UserError('Запишіть телефон або що шукає клієнт');
        if ($id) Db::update('leads', $id, $r); else $id = Db::insert('leads', $r + ['manager_id' => Auth::id(), 'created_at' => now()]);
        return ['id' => $id];
    }
    static function delete(int $id): array { Auth::need('delete'); Db::run('DELETE FROM leads WHERE id=?', [$id]); return ['ok' => true]; }
}

final class Admin {
    const SECRET = ['np_key', 'tg_token', 'bk_pass', 'nv_key', 'cb_key', 'cb_pin'];
    const OWNER = ['bk_on', 'bk_pass', 'lock_date', 'idle_h', 'nv_on', 'nv_id', 'nv_key', 'nv_mode', 'nv_acc', 'nv_fee', 'nv_cod', 'cb_on', 'cb_key', 'cb_pin', 'cb_net', 'cb_cod', 'cb_tax', 'cb_lab']; // захист і гроші клієнтів змінює лише власник
    const OPEN = ['company', 'company_phone', 'company_address', 'company_req', 'company_email', 'num_prefix', 'pub_client', 'warranty', 'sources', 'stuck_days', 'order_start', 'expense_cats', 'ret_reasons', 'gh_repo',
        'np_key', 'np_sender', 'np_contact', 'np_phone', 'np_city', 'np_city_ref', 'np_wh', 'np_wh_ref', 'np_payer', 'np_cod', 'np_descr', 'np_weight', 'np_pay', 'np_acc', 'tg_paid',
        'tg_token', 'tg_chat', 'tg_orders', 'tg_daily', 'prom_ack', 'prom_ttn', 'bk_on', 'bk_pass', 'lock_date', 'idle_h', 'nv_on', 'nv_id', 'nv_key', 'nv_mode', 'nv_acc', 'nv_fee', 'nv_cod', 'cb_on', 'cb_key', 'cb_pin', 'cb_net', 'cb_cod', 'cb_tax', 'cb_lab'];
    static function settings(): array {
        Auth::need('settings');
        $a = Set::all(); $o = [];
        foreach (self::OPEN as $k) $o[$k] = in_array($k, self::SECRET, true) ? (!empty($a[$k]) ? '••••' . (in_array($k, ['bk_pass', 'nv_key', 'cb_pin'], true) ? '' : substr($a[$k], -4)) : '') : ($a[$k] ?? '');
        $o['prom'] = array_map(fn($c) => ['id' => $c['id'], 'name' => $c['name'], 'on' => $c['on'], 'token' => $c['token'] ? '••••' . substr($c['token'], -4) : '', 'last' => $c['last'] ?? '', 'error' => $c['error'] ?? ''], $a['prom'] ?? []);
        $o['logo'] = (string)Set::get('logo', '') !== '' ? substr(md5((string)Set::get('logo')), 0, 8) : '';
        $o['msgs'] = Msg::all(); $o['markup'] = Set::get('markup') ?: [];
        return ['settings' => $o, 'users' => Auth::$u['role'] !== 'owner' ? [] : Db::all("SELECT id,name,login,role,perms,active,seen_at,pay_pct,pay_fix,pay_base,totp<>'' totp FROM users ORDER BY active DESC,id"), 'statuses' => array_values(Orders::statuses()), 'accounts' => Money::accounts(),
            'backups' => Backup::list(), 'update' => Update::info(), 'ro' => RoApi::state(), 'have' => RoFiles::have(), 'cron' => Set::get('cron_last', ''), 'version' => CRM_VERSION, 'php' => PHP_VERSION, 'cron_cmd' => '* * * * * ' . (is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php') . ' ' . dirname(__DIR__) . '/cron.php'];
    }
    static function save(array $d): array {
        Auth::need('settings');
        foreach (self::OPEN as $k) {
            if (!array_key_exists($k, $d)) continue;
            if (Auth::$u['role'] !== 'owner' && (in_array($k, self::OWNER, true) || in_array($k, ['tg_token', 'tg_chat'], true) && Set::get('bk_on') === '1')) continue;
            if ($k === 'lock_date' && $d[$k] !== '' && (!preg_match('/^\d{4}-\d\d-\d\d$/', (string)$d[$k]) || $d[$k] >= date('Y-m-d'))) throw new UserError('Закрити можна лише минулі дні');
            if ($k === 'nv_key' && !str_starts_with((string)$d[$k], '••••') && trim((string)$d[$k]) !== '' && !@openssl_pkey_get_private((string)$d[$k])) throw new UserError('Це не приватний ключ. Відкрийте файл .pem і скопіюйте весь текст від BEGIN до END.');
            if ($k === 'bk_pass' && !str_starts_with((string)$d[$k], '••••') && $d[$k] !== '' && mb_strlen((string)$d[$k]) < 10) throw new UserError('Пароль копії має бути не коротший за 10 символів');
            if ($k === 'gh_repo' && (Auth::$u['role'] !== 'owner' || !preg_match('~^([\w.-]+/[\w.-]+)?$~', (string)$d[$k]))) continue; // звідки беруться оновлення, вирішує власник
            if (in_array($k, self::SECRET, true) && str_starts_with((string)$d[$k], '••••')) continue;
            Set::put($k, is_array($d[$k]) ? array_values(array_filter(array_map(fn($x) => s($x, 80), $d[$k]), fn($x) => $x !== '')) : s($d[$k], 5000));
        }
        if (isset($d['markup']) && is_array($d['markup'])) { $m = array_values(array_filter(array_map(fn($x) => ['to' => max(0, n($x['to'] ?? 0)), 'pct' => max(0, n($x['pct'] ?? 0))], array_slice($d['markup'], 0, 20)), fn($x) => $x['pct'] > 0)); usort($m, fn($a, $b) => ($a['to'] ?: 1e12) <=> ($b['to'] ?: 1e12)); Set::put('markup', $m); }
        if (isset($d['msgs']) && is_array($d['msgs'])) Msg::save($d['msgs']);
        if (isset($d['prom']) && is_array($d['prom'])) {
            $was = array_column(Set::get('prom', []), null, 'id'); $out = [];
            foreach ($d['prom'] as $c) {
                if (s($c['name'] ?? '') === '' && s($c['token'] ?? '') === '') continue;
                $o = $was[$c['id'] ?? ''] ?? null;
                $out[] = ['id' => $o['id'] ?? 'p' . bin2hex(random_bytes(3)), 'name' => s($c['name'] ?? '') ?: 'Prom', 'on' => !empty($c['on']), 'token' => $o && str_starts_with((string)($c['token'] ?? ''), '••••') ? $o['token'] : s($c['token'] ?? '', 200), 'last' => $o['last'] ?? '', 'error' => ''];
            }
            Set::put('prom', $out);
        }
        return self::settings();
    }
    static function user(array $d): array {
        if (Auth::$u['role'] !== 'owner') throw new UserError('Працівників і їхні права змінює лише власник');
        $id = idOrNull($d['id'] ?? 0);
        $r = ['name' => s($d['name'] ?? '', 120), 'login' => mb_strtolower(s($d['login'] ?? '', 80)), 'role' => ($d['role'] ?? '') === 'owner' ? 'owner' : 'manager', 'perms' => json_encode(array_values(array_intersect(array_keys(Auth::PERMS), (array)($d['perms'] ?? [])))), 'active' => !empty($d['active']) ? 1 : 0];
        if ($r['name'] === '' || $r['login'] === '') throw new UserError('Вкажіть ім’я та логін');
        $me = $id ? Db::one('SELECT * FROM users WHERE id=?', [$id]) : null;
        if ($me && $me['role'] === 'owner' && ($r['role'] !== 'owner' || !$r['active']) && (int)Db::val("SELECT COUNT(*) FROM users WHERE role='owner' AND active=1") < 2) throw new UserError('Має лишатися хоча б один власник');
        if (Db::val('SELECT 1 FROM users WHERE login=? AND id<>?', [$r['login'], $id ?? 0])) throw new UserError('Такий логін уже є');
        if (($pw = (string)($d['pass'] ?? '')) !== '') { Auth::weak($pw, $r['login']); $r['pass'] = password_hash($pw, PASSWORD_DEFAULT); }
        elseif (!$id) throw new UserError('Вкажіть пароль');
        if ($me && !empty($d['totp_off'])) $r += ['totp' => '', 'recovery' => null];
        if ($id) Db::update('users', $id, $r); else $id = Db::insert('users', $r);
        if ($id === Auth::id() && isset($r['pass'])) { session_start(); $_SESSION['ph'] = substr(hash('sha256', $r['pass']), 0, 24); session_write_close(); } elseif ($id && (isset($r['pass']) || !$r['active'])) Db::run('DELETE FROM logins WHERE user_id=?', [$id]);
        return ['id' => $id];
    }
    static function status(array $d): array {
        Auth::need('settings');
        $id = idOrNull($d['id'] ?? 0); $o = $id ? Db::one('SELECT * FROM statuses WHERE id=?', [$id]) : null;
        if (!empty($d['delete'])) {
            if (!$o || $o['code']) throw new UserError('Основні статуси видаляти не можна, їх можна лише перейменувати');
            if (Db::val('SELECT 1 FROM orders WHERE status_id=? LIMIT 1', [$id])) throw new UserError('У цьому статусі є замовлення. Спершу перенесіть їх.');
            Db::run('DELETE FROM statuses WHERE id=?', [$id]);
        } else {
            $r = ['name' => s($d['name'] ?? '', 60), 'color' => preg_match('/^#[0-9a-f]{6}$/i', $d['color'] ?? '') ? $d['color'] : '#64748b', 'sort' => (int)($d['sort'] ?? 50), 'on_board' => !empty($d['on_board']) ? 1 : 0];
            if ($r['name'] === '') throw new UserError('Вкажіть назву статусу');
            if (!$o) { $st = in_array($d['stage'] ?? '', ['work', 'ship', 'done', 'cancel'], true) ? $d['stage'] : 'work'; $r += ['stage' => $st, 'stock_out' => in_array($st, ['ship', 'done'], true) ? 1 : 0]; }
            if ($id) Db::update('statuses', $id, $r); else Db::insert('statuses', $r);
        }
        Orders::flush();
        return ['statuses' => array_values(Orders::statuses())];
    }
    static function accountSave(array $d): array {
        Auth::need('settings');
        $id = idOrNull($d['id'] ?? 0); $nm = s($d['name'] ?? '', 80);
        if ($nm === '') throw new UserError('Вкажіть назву каси');
        if (isset($d['active']) && !$d['active'] && $id && abs((float)Db::val('SELECT COALESCE(SUM(amount),0) FROM money WHERE account_id=?', [$id])) > 0.009) throw new UserError('У касі є гроші. Спершу перекажіть залишок в іншу.');
        $r = ['name' => $nm, 'kind' => in_array($d['kind'] ?? '', ['cash', 'bank', 'card'], true) ? $d['kind'] : 'cash', 'active' => !isset($d['active']) || $d['active'] ? 1 : 0];
        if ($id) Db::update('accounts', $id, $r); else Db::insert('accounts', $r + ['sort' => 99]);
        return ['accounts' => Money::accounts()];
    }
}

final class Backup {
    static function list(): array {
        $r = [];
        foreach (glob(dataDir('backups') . '/crm-*.sql.gz') ?: [] as $f) $r[] = ['name' => basename($f), 'size' => filesize($f), 'at' => date('Y-m-d H:i:s', filemtime($f))];
        rsort($r);
        return $r;
    }
    static function make(): string {
        @set_time_limit(300);
        $f = dataDir('backups') . '/crm-' . date('Y-m-d-His') . '-' . bin2hex(random_bytes(6)) . '.sql.gz';
        $g = gzopen("$f.tmp", 'wb6') ?: throw new UserError('Не вдалося записати копію: перевірте права на папку даних');
        $own = !Db::pdo()->inTransaction(); if ($own) { Db::pdo()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'); Db::pdo()->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT'); } // уся копія на одну мить, навіть якщо саме зараз працюють
        $snap = $own; gzwrite($g, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\nSET sql_mode='NO_AUTO_VALUE_ON_ZERO';\n");
        $tables = array_unique(Db::col('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()'));
        preg_match_all('/CREATE TABLE (\w+)/', file_get_contents(__DIR__ . '/schema.php'), $own); $own = array_unique($own[1]); // лише таблиці CRM
        foreach (array_intersect($own, $tables) as $t) {
            gzwrite($g, "DROP TABLE IF EXISTS `$t`;\n" . Db::one("SHOW CREATE TABLE `$t`")['Create Table'] . ";\n");
            if (in_array($t, ['ro_raw', 'once', 'prices'], true)) continue; // тимчасове та прайси: лише порожня таблиця, рядки завантажуються знову
            $off = 0; $key = $t === 'settings' ? 'k' : 'id';
            do {
                $rows = Db::run("SELECT * FROM `$t` ORDER BY `$key` LIMIT 500 OFFSET $off")->fetchAll();
                if ($rows) gzwrite($g, "INSERT INTO `$t` VALUES\n" . implode(",\n", array_map(fn($r) => '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? $v : Db::pdo()->quote((string)$v)), $r)) . ')', $rows)) . ";\n");
                $off += 500;
            } while (count($rows) === 500);
        }
        if ($snap) Db::pdo()->exec('COMMIT'); gzwrite($g, "-- кінець копії\n"); gzclose($g); @chmod("$f.tmp", 0600);
        $z = gzopen("$f.tmp", 'rb'); $end = ''; while ($z && !gzeof($z)) { $b = (string)gzread($z, 1048576); if ($b === '') break; $end = substr($end . $b, -60); } if ($z) gzclose($z); // копія, яку не можна прочитати, гірша за її відсутність
        if (!str_contains($end, '-- кінець копії')) { @unlink("$f.tmp"); throw new UserError('Копія записалася не повністю. Перевірте вільне місце на хостингу.'); }
        rename("$f.tmp", $f);
        foreach (array_slice(self::list(), 14) as $old) @unlink(dataDir('backups') . '/' . $old['name']);
        return basename($f);
    }
    /** Найсвіжіша копія в архіві з паролем іде в Telegram: якщо хостинг зникне, база лишиться у вас. */
    static function send(): array {
        if (Set::get('bk_on') !== '1') throw new UserError('Спершу ввімкніть надсилання, задайте пароль і збережіть');
        $pw = (string)Set::get('bk_pass', ''); if (mb_strlen($pw) < 10) throw new UserError('Задайте пароль архіву, не коротший за 10 символів');
        if (!class_exists('ZipArchive') || !method_exists('ZipArchive', 'setEncryptionName')) throw new UserError('На хостингу PHP не вміє створювати архіви з паролем');
        $l = self::list()[0]['name'] ?? self::make(); $src = dataDir('backups') . "/$l"; $zf = dataDir('tmp') . '/' . preg_replace('/-[a-f0-9]{12}\.sql\.gz$/', '', $l) . '.zip'; @unlink($zf);
        $z = new ZipArchive(); if ($z->open($zf, ZipArchive::CREATE) !== true) throw new UserError('Не вдалося створити архів');
        $z->addFile($src, 'crm.sql.gz'); $z->setCompressionName('crm.sql.gz', ZipArchive::CM_STORE); if (!$z->setEncryptionName('crm.sql.gz', ZipArchive::EM_AES_256, $pw)) { $z->unchangeAll(); $z->close(); throw new UserError('Не вдалося зашифрувати архів'); }
        $z->close(); @chmod($zf, 0600);
        try { if (filesize($zf) > 49e6) throw new UserError('Копія більша за 49 МБ, Telegram її не прийме. Завантажуйте її вручну.'); TG::file($zf, 'Копія бази ' . CRM_NAME . ', ' . date('d.m.Y') . '. Відкривається паролем архіву (7-Zip або WinRAR).'); } finally { @unlink($zf); }
        Set::put('bk_at', now()); return ['at' => now()];
    }
}
