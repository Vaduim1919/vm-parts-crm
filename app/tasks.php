<?php
// Справи з нагадуваннями, швидкий пошук по всій CRM, повідомлення клієнтам.
final class Tasks {
    const SEL = 'SELECT t.*,u.name user,o.num order_num,c.name contact,c.phone FROM tasks t LEFT JOIN users u ON u.id=t.user_id LEFT JOIN orders o ON o.id=t.order_id LEFT JOIN contacts c ON c.id=COALESCE(t.contact_id,o.client_id) ';
    static function list(array $f): array {
        $w = [!empty($f['done']) ? 't.done_at IS NOT NULL' : 't.done_at IS NULL']; $p = [];
        if (empty($f['everyone'])) { $w[] = '(t.user_id=? OR t.user_id IS NULL)'; $p[] = Auth::id(); }
        return ['rows' => Db::all(self::SEL . 'WHERE ' . implode(' AND ', $w) . (!empty($f['done']) ? ' ORDER BY t.done_at DESC LIMIT 100' : ' ORDER BY t.due_at IS NULL,t.due_at,t.id LIMIT 500'), $p)];
    }
    static function forOrder(int $id): array { return Db::all(self::SEL . 'WHERE t.order_id=? ORDER BY t.done_at IS NOT NULL,t.due_at IS NULL,t.due_at,t.id', [$id]); }
    static function save(array $d): array {
        $id = idOrNull($d['id'] ?? 0); $r = [];
        $old = $id ? (Db::one('SELECT * FROM tasks WHERE id=?', [$id]) ?? throw new UserError('Справу не знайдено')) : null;
        if (array_key_exists('text', $d)) $r['text'] = s($d['text'], 500);
        if (!$id && ($r['text'] ?? '') === '' || isset($r['text']) && $r['text'] === '') throw new UserError('Напишіть, що треба зробити');
        if (array_key_exists('due_at', $d)) { $t = strtotime(s($d['due_at'])); $r['due_at'] = $d['due_at'] && $t ? date('Y-m-d H:i:s', $t) : null; if (!$old || $old['due_at'] !== $r['due_at']) $r['reminded'] = 0; }
        if (array_key_exists('user_id', $d)) { $r['user_id'] = idOrNull($d['user_id']); if ($r['user_id'] && !Db::val('SELECT 1 FROM users WHERE id=?', [$r['user_id']])) throw new UserError('Немає такого працівника'); }
        if (array_key_exists('done', $d)) $r['done_at'] = $d['done'] ? now() : null;
        if ($id) { Db::update('tasks', $id, $r); $oid = (int)$old['order_id']; }
        else {
            $oid = (int)($d['order_id'] ?? 0); if ($oid) Orders::row($oid);
            $cid = idOrNull($d['contact_id'] ?? 0); if ($cid && !Db::val('SELECT 1 FROM contacts WHERE id=?', [$cid])) throw new UserError('Клієнта не знайдено');
            $id = Db::insert('tasks', $r + ['user_id' => Auth::id(), 'order_id' => $oid ?: null, 'contact_id' => $cid, 'created_at' => now()]);
        }
        if ($oid && !empty($r['done_at'])) Orders::log($oid, 'Виконано справу: ' . ($r['text'] ?? $old['text']));
        return ['id' => $id];
    }
    static function delete(int $id): array { $u = Db::one('SELECT user_id FROM tasks WHERE id=?', [$id]) ?? throw new UserError('Справу не знайдено'); if ($u['user_id'] && (int)$u['user_id'] !== Auth::id()) Auth::need('delete'); Db::run('DELETE FROM tasks WHERE id=?', [$id]); return ['ok' => true]; }
    static function due(): int { return (int)Db::val('SELECT COUNT(*) FROM tasks WHERE done_at IS NULL AND due_at<=? AND (user_id=? OR user_id IS NULL)', [now(), Auth::id()]); }
    static function remind(): void {
        foreach (Db::all(self::SEL . 'WHERE t.done_at IS NULL AND t.reminded=0 AND t.due_at<=? LIMIT 20', [now()]) as $t) {
            Db::update('tasks', (int)$t['id'], ['reminded' => 1]);
            TG::send("⏰ {$t['text']}" . ($t['order_num'] ? "\nЗамовлення №{$t['order_num']}" : '') . ($t['contact'] ? "\n{$t['contact']} {$t['phone']}" : '') . ($t['user'] ? "\nВиконує: {$t['user']}" : ''));
        }
    }
}

final class Find {
    static function all(string $q): array {
        $q = s($q, 80); if (mb_strlen($q) < 2) return []; $o = [];
        $L = Orders::list(['q' => $q])['rows']; $d = preg_replace('/\D/', '', $q);
        usort($L, fn($a, $b) => ((string)$b['num'] === $d || $b['ttn'] === $d) <=> ((string)$a['num'] === $d || $a['ttn'] === $d)); // точний номер першим
        foreach (array_slice($L, 0, 6) as $r) $o[] = ['t' => 'o', 'id' => $r['id'], 'name' => "№{$r['num']} " . $r['client'], 'sub' => $r['item'] ?? '', 'sum' => $r['total'], 'status_id' => $r['status_id'], 'x' => strlen($d) > 0 && ((string)$r['num'] === $d || $r['ttn'] === $d) && preg_match('/^[\d\s№A-ZА-Я-]+$/u', $q)];
        foreach (array_slice(Contacts::suggest(['q' => $q]), 0, 5) as $r) $o[] = ['t' => 'c', 'id' => $r['id'], 'name' => $r['name'], 'sub' => trim($r['phone'] . ' ' . $r['city'])];
        foreach (array_slice(Products::suggest(['q' => $q]), 0, 6) as $r) $o[] = ['t' => 'p', 'id' => $r['id'], 'name' => $r['name'], 'sub' => $r['sku'], 'sum' => $r['price'], 'qty' => $r['qty'] - $r['reserved']];
        return $o;
    }
}

final class Msg {
    const DEF = [
        ['t' => 'Замовлення прийнято', 'x' => "Вітаємо! Замовлення №{номер} прийнято: {товари}. Сума {сума}. {магазин}"],
        ['t' => 'Реквізити для оплати', 'x' => "Замовлення №{номер}, до сплати {борг}.\n{реквізити}\nПісля оплати надішліть, будь ласка, квитанцію."],
        ['t' => 'Оплата онлайн', 'x' => "Замовлення №{номер}: {товари}. Оплатити карткою, Apple Pay або Google Pay можна тут:\n{посилання}\n{магазин}"],
        ['t' => 'Відправлено', 'x' => "Вітаємо! Замовлення №{номер} відправлено. ТТН {ттн}, {місто}, {відділення}. До сплати при отриманні: {борг}. {магазин}"],
        ['t' => 'Чекає на відділенні', 'x' => "Вітаємо! Посилка {ттн} вже чекає на вас: {місто}, {відділення}. Заберіть її, будь ласка, найближчими днями. {магазин}"],
        ['t' => 'Посилання на замовлення', 'x' => "Замовлення №{номер}: товари, статус і номер посилки за посиланням\n{посилання}"],
        ['t' => 'Товару немає', 'x' => "Вітаємо! На жаль, {товари} зараз немає в наявності. Можемо підібрати заміну, напишіть нам. {магазин}"],
    ];
    static function all(): array { $m = Set::get('msgs'); return is_array($m) && $m ? $m : array_values(array_filter(self::DEF, fn($x) => $x['t'] !== 'Оплата онлайн' || NvPay::on())); }
    static function save(array $a): void { Set::put('msgs', array_values(array_filter(array_map(fn($m) => ['t' => s($m['t'] ?? '', 80), 'x' => s($m['x'] ?? '', 2000)], array_slice($a, 0, 40)), fn($m) => $m['t'] !== '' && $m['x'] !== ''))); }
    static function sent(int $id, array $d): array { Orders::row($id); $t = s($d['t'] ?? '', 80); $x = trim(mb_substr((string)($d['x'] ?? ''), 0, 4000)); $c = in_array($d['c'] ?? '', ['Viber', 'Telegram', 'SMS'], true) ? ', ' . $d['c'] : '';
        Orders::log($id, 'Повідомлення клієнту' . $c . ($x !== '' ? ":\n$x" : ($t !== '' ? ": $t" : '')), $x !== '' ? 'msg' : 'log'); return ['id' => $id]; }
}
