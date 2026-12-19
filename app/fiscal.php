<?php
// Фіскальні чеки через Checkbox (ПРРО). Повна оплата — чек продажу; частина — ланцюжок «передплата → післяплата».
final class Fisc {
    const HOW = ['net' => 'Платіж через інтегратора NovaPay', 'cod' => 'Платіж через інтегратора NovaPay', 'card' => 'Картка', 'cash' => 'Готівка'];
    private static ?string $tok = null;
    static function on(): bool { return Set::get('cb_on') === '1' && Set::get('cb_key') && Set::get('cb_pin'); }
    private static function uuid(): string { $b = random_bytes(16); $b[6] = chr(ord($b[6]) & 15 | 64); $b[8] = chr(ord($b[8]) & 63 | 128); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }
    private static function k(float $v): int { return (int)round($v * 100); }
    /** Запит до Checkbox. CbDown означає «чи пройшло, невідомо»: такий чек CRM спершу шукає, а вже потім повторює. */
    private static function call(string $m, string $path, ?array $b = null, bool $raw = false) {
        if (self::$tok === null && $path !== '/cashier/signinPinCode') { $t = self::call('POST', '/cashier/signinPinCode', ['pin_code' => (string)Set::get('cb_pin')])['access_token'] ?? ''; if ($t === '') throw new UserError('Checkbox не впустив касира'); self::$tok = $t; }
        $c = curl_init((cfg('cb_url') ?: 'https://api.checkbox.ua/api/v1') . $path);
        curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $m, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => array_values(array_filter(['Content-Type: application/json', 'X-Client-Name: VM Parts CRM', 'X-Client-Version: ' . CRM_VERSION, 'X-License-Key: ' . Set::get('cb_key'), self::$tok ? 'Authorization: Bearer ' . self::$tok : '']))]);
        if ($b !== null) curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($b ?: new stdClass, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $r = curl_exec($c); $h = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE); if ($r === false || $h === 0 || $h >= 500 || $h === 429) throw new CbDown('Checkbox не відповідає');
        if ($raw && $h === 200) return $r; $d = json_decode((string)$r, true); if ($h >= 200 && $h < 300) return is_array($d) ? $d : [];
        if ($h === 404 && $m === 'GET') return null;
        $x = is_array($d) ? ($d['message'] ?? '') : ''; if (!$x && !empty($d['detail'])) $x = is_array($d['detail']) ? ($d['detail'][0]['msg'] ?? '') : $d['detail']; logErr("checkbox $path $h " . s((string)$r, 500));
        throw new CbNo('Checkbox: ' . (s((string)$x, 200) ?: ($path === '/cashier/signinPinCode' ? 'ключ каси або PIN не підходить' : "помилка $h")), (string)($d['code'] ?? ''));
    }
    private static function shift(): void {
        $s = self::call('GET', '/cashier/shift'); $st = $s['status'] ?? '';
        if ($st === 'OPENED') {
            if (date('Y-m-d', strtotime((string)($s['opened_at'] ?? 'now'))) === date('Y-m-d')) return;
            if ($s['id'] !== Set::get('cb_shift')) throw new UserError('У Checkbox відкрита стара зміна. Закрийте її в кабінеті Checkbox і повторіть.');
            self::close();
        }
        if (!in_array($st, ['CREATED', 'OPENING'], true)) { $s = self::call('POST', '/shifts', ['id' => self::uuid()]); Set::put('cb_shift', (string)($s['id'] ?? '')); }
        for ($i = 0; $i < 15; $i++) { $x = self::call('GET', '/shifts/' . $s['id']); if (($x['status'] ?? '') === 'OPENED') return; if (($x['status'] ?? '') === 'CLOSED') throw new UserError('Зміна не відкрилася. Перевірте підпис касира в Checkbox.'); sleep(1); }
        throw new CbDown('Зміна Checkbox ще відкривається');
    }
    private static function close(): void {
        $s = self::call('POST', '/shifts/close', []); for ($i = 0; $i < 15; $i++) { $x = self::call('GET', '/shifts/' . ($s['id'] ?? Set::get('cb_shift'))); if (($x['status'] ?? 'CLOSED') === 'CLOSED') { Set::put('cb_shift', ''); return; } sleep(1); }
        throw new CbDown('Зміна Checkbox ще закривається');
    }
    static function closeNow(): array { $s = self::call('GET', '/cashier/shift'); if (($s['status'] ?? '') !== 'OPENED') throw new UserError('Відкритої зміни немає'); self::close(); return ['ok' => true]; }

    static function issued(int $order): float { return round((float)Db::val("SELECT COALESCE(SUM(amount-ret),0) FROM fiscal WHERE order_id=? AND kind<>'ret' AND status IN('wait','CREATED','DONE')", [$order]), 2); }
    /** Відкритий ланцюжок передплати: його закриває чек післяплати. */
    static function chain(int $order): string { return (string)Db::val("SELECT rel FROM fiscal WHERE order_id=? AND kind='pre' AND rel<>'' AND status IN('CREATED','DONE') AND ret=0 ORDER BY id DESC LIMIT 1", [$order]); }
    private static function add(array $o, float $sum, string $how, bool $auto): int {
        return Db::tx(function () use ($o, $sum, $how, $auto) {
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$o['id']]) ?? throw new UserError('Замовлення не знайдено'); $was = self::issued((int)$o['id']); $due = round($o['total'] - $was, 2);
            if ($sum < 0.01) throw new UserError('Вкажіть суму чека'); if ($sum > $due + 0.01) throw new UserError($due > 0 ? 'Чек можна видати щонайбільше на ' . money($due) : 'На всю суму замовлення чек уже видано');
            $rel = self::chain((int)$o['id']); if ($was > 0 && $rel === '') throw new UserError('Попередній чек ще обробляється або вже закрив замовлення. Якщо сума змінилася, поверніть той чек і видайте новий.');
            $id = self::uuid(); $kind = $rel !== '' ? 'post' : (abs($sum - $o['total']) < 0.01 ? 'sell' : 'pre');
            $L = array_map(fn($i) => ['i' => (int)$i['id'], 'code' => s($i['sku'] ?: 'T' . ($i['product_id'] ?: $i['id']), 60), 'name' => s($i['name'], 250), 'price' => self::k((float)$i['price']), 'q' => (int)round($i['q'] * 1000), 'r' => 0], Db::all('SELECT id,sku,product_id,name,price,qty-ret q FROM order_items WHERE order_id=? AND qty>ret AND price>0 ORDER BY sort,id', [$o['id']]));
            if (!$L) throw new UserError('У замовленні немає товарів із ціною'); if (abs(self::sumL($L) - self::k((float)$o['discount']) - self::k((float)$o['total'])) > 1) throw new UserError('Сума товарів не сходиться із сумою замовлення');
            return Db::insert('fiscal', ['order_id' => $o['id'], 'uid' => $id, 'rel' => $rel ?: ($kind === 'pre' ? 'vm-' . $id : ''), 'kind' => $kind, 'amount' => $sum, 'how' => $how, 'auto' => $auto ? 1 : 0, 'goods' => json_encode(['L' => $L, 'd' => self::k((float)$o['discount'])], JSON_UNESCAPED_UNICODE), 'status' => 'wait', 'created_at' => now()]);
        });
    }
    private static function sumL(array $L): int { return (int)array_sum(array_map(fn($g) => round($g['price'] * $g['q'] / 1000), $L)); }
    private static function body(array $r): array {
        $g = json_decode($r['goods'], true); $tax = array_values(array_filter(preg_split('/[\s,;]+/', (string)Set::get('cb_tax', '')))); $lab = s($r['how'] === 'net' || $r['how'] === 'cod' ? (Set::get('cb_lab') ?: self::HOW['net']) : (self::HOW[$r['how']] ?? 'Картка'), 128);
        $b = ['id' => $r['uid'], 'payments' => [['type' => $r['how'] === 'cash' ? 'CASH' : 'CASHLESS', 'value' => self::k((float)$r['amount']), 'label' => $lab]]]; if ($r['kind'] === 'post') return $b;
        $b['goods'] = array_map(fn($x) => ['good' => ['code' => $x['code'], 'name' => $x['name'], 'price' => $x['price']] + ($tax ? ['tax' => $tax] : []), 'quantity' => $x['q']] + ($r['kind'] === 'ret' ? ['is_return' => true] : []), $g['L']);
        if ($g['d'] > 0) $b['discounts'] = [['type' => 'DISCOUNT', 'mode' => 'VALUE', 'value' => $g['d'], 'name' => 'Знижка']];
        if ($r['kind'] === 'pre') $b['custom_relation_id'] = $r['rel']; if ($r['kind'] === 'ret') $b['related_receipt_id'] = Db::val('SELECT uid FROM fiscal WHERE id=?', [$r['back_of']]);
        return $b;
    }
    private static function apply(array $r, array $x): array {
        return Db::tx(function () use ($r, $x) {
            $r = Db::one('SELECT * FROM fiscal WHERE id=? FOR UPDATE', [$r['id']]); if ($r['status'] === 'DONE') return $r; $st = in_array($x['status'] ?? '', ['DONE', 'ERROR'], true) ? $x['status'] : (in_array($x['status'] ?? '', ['CANCELLED', 'CANCELLATION'], true) ? 'ERROR' : 'CREATED');
            $u = ['status' => $st, 'fcode' => s((string)($x['fiscal_code'] ?? ''), 60), 'err' => $st === 'ERROR' ? s('Податкова не прийняла чек. ' . ($x['transaction']['response_error_message'] ?? ''), 250) : ''];
            if ($st === 'DONE') {
                $u['done_at'] = now(); Orders::log((int)$r['order_id'], ['sell' => 'Видано чек', 'pre' => 'Видано чек передплати', 'post' => 'Видано чек післяплати', 'ret' => 'Видано чек повернення'][$r['kind']] . ' ' . money($r['amount']), 'pay');
                if ($r['kind'] === 'ret') { if ($r['rel'] !== '') Db::run("UPDATE fiscal SET ret=amount WHERE rel=? AND kind<>'ret' AND status='DONE'", [$r['rel']]); else { $s = Db::one('SELECT * FROM fiscal WHERE id=?', [$r['back_of']]); $g = json_decode($s['goods'], true); $q = array_column(json_decode($r['goods'], true)['L'], 'q', 'i'); foreach ($g['L'] as &$l) $l['r'] += $q[$l['i']] ?? 0; unset($l); Db::update('fiscal', (int)$s['id'], ['goods' => json_encode($g, JSON_UNESCAPED_UNICODE), 'ret' => $s['ret'] + $r['amount']]); } }
            }
            Db::update('fiscal', (int)$r['id'], $u); return $u + $r;
        });
    }
    static function run(int $id): array {
        if (!Db::val('SELECT GET_LOCK(?,40)', ['vmcrm_cbx'])) throw new CbDown('Каса зайнята іншим чеком');
        try {
            $r = Db::one('SELECT * FROM fiscal WHERE id=?', [$id]) ?? throw new UserError('Чек не знайдено'); if (!in_array($r['status'], ['wait', 'CREATED'], true)) return $r; $chainRet = $r['kind'] === 'ret' && $r['rel'] !== ''; @set_time_limit(180); Db::run('UPDATE fiscal SET tries=tries+1 WHERE id=?', [$id]);
            if (($r['tries'] > 0 || $r['status'] === 'CREATED') && !$chainRet && ($x = self::call('GET', '/receipts/' . $r['uid']))) $r = self::apply($r, $x); // спроба вже була: спершу шукаємо, чи чек не створено
            else {
                self::shift();
                if ($chainRet) { try { $x = self::call('POST', "/prepayment-receipts/{$r['rel']}/return", []); $y = $x[0] ?? []; if (!empty($y['id'])) Db::update('fiscal', $id, ['uid' => s($y['id'], 36)]); } catch (CbNo $e) { if (!str_contains($e->c, 'already_returned')) throw $e; $y = []; } return self::apply($r, ['status' => 'DONE'] + $y); }
                $r = self::apply($r, self::call('POST', ['sell' => '/receipts/sell', 'ret' => '/receipts/sell', 'pre' => '/prepayment-receipts', 'post' => "/prepayment-receipts/{$r['rel']}"][$r['kind']], self::body($r)));
            }
            for ($i = 0; $i < 8 && $r['status'] === 'CREATED'; $i++) { sleep(1); if ($x = self::call('GET', '/receipts/' . $r['uid'])) $r = self::apply($r, $x); }
            return $r;
        } catch (CbDown $e) { Db::update('fiscal', $id, ['err' => $e->getMessage() . ', CRM повторить сама']); throw $e; }
        catch (UserError $e) { Db::run("UPDATE fiscal SET status='ERROR',err=? WHERE id=? AND status='wait'", [s($e->getMessage(), 250), $id]); throw $e; }
        finally { Db::val('SELECT RELEASE_LOCK(?)', ['vmcrm_cbx']); }
    }
    private static function man(int $id): array { // видача вручну: чітка відмова не лишає сліду, немає зв’язку — чек чекає в черзі
        try { $r = self::run($id); } catch (CbDown $e) { throw new UserError($e->getMessage() . '. Чек у черзі, CRM видасть його сама.'); } catch (UserError $e) { Db::run("DELETE FROM fiscal WHERE id=? AND status='ERROR' AND fcode=''", [$id]); throw $e; }
        if ($r['status'] === 'ERROR') throw new UserError($r['err']); return ['status' => $r['status']];
    }
    private static function need(): void { if (!self::on()) throw new UserError('Спершу підключіть Checkbox: Налаштування → Чеки'); }
    static function issue(array $d): array { self::need(); $o = Orders::row((int)($d['id'] ?? 0)); if ($o['legacy']) throw new UserError('Це замовлення перенесене з RO App'); $h = (string)($d['how'] ?? ''); if (!isset(self::HOW[$h])) throw new UserError('Виберіть, як заплатив клієнт'); return self::man(self::add($o, n($d['sum'] ?? 0), $h, false)); }
    static function retry(int $id): array {
        self::need(); $r = Db::one('SELECT * FROM fiscal WHERE id=?', [$id]) ?? throw new UserError('Чек не знайдено');
        if ($r['status'] === 'ERROR') { // невдалий чек податкова не отримала, тому новий іде з новим номером
            Db::run('DELETE FROM fiscal WHERE id=?', [$id]); if ($r['kind'] === 'ret') return self::back(['id' => $r['order_id'], 'full' => $r['rel'] !== '' || (float)$r['amount'] >= (float)Db::val('SELECT amount-ret FROM fiscal WHERE id=?', [$r['back_of']]) - 0.01]); return self::man(self::add(Orders::row((int)$r['order_id']), (float)$r['amount'], $r['how'], false));
        }
        return self::man($id);
    }
    static function drop(int $id): array { Auth::need('money'); if (!Db::run("DELETE FROM fiscal WHERE id=? AND status='ERROR'", [$id])->rowCount()) throw new UserError('Прибрати можна лише невдалий чек'); return ['ok' => true]; }
    /** Чек повернення: на повернуті товари, а з full — на весь попередній чек. Ланцюжок передплати Checkbox повертає лише цілим. */
    static function back(array $d, bool $sys = false): array {
        self::need(); if (!$sys) Auth::need('money'); $o = (int)($d['id'] ?? 0); $full = !empty($d['full']);
        $id = Db::tx(function () use ($o, $full) {
            Db::one('SELECT id FROM orders WHERE id=? FOR UPDATE', [$o]); if (Db::val("SELECT 1 FROM fiscal WHERE order_id=? AND status IN('wait','CREATED')", [$o])) throw new UserError('Попередній чек ще обробляється');
            $s = Db::one("SELECT * FROM fiscal WHERE order_id=? AND kind<>'ret' AND status='DONE' AND ret<amount ORDER BY id DESC LIMIT 1", [$o]) ?? throw new UserError('Немає чека, який можна повернути'); $row = ['order_id' => $o, 'uid' => self::uuid(), 'kind' => 'ret', 'how' => $s['how'], 'back_of' => $s['id'], 'status' => 'wait', 'created_at' => now()];
            if ($s['rel'] !== '') { if (!$full) throw new UserError('Чеки передплати й післяплати повертаються лише разом'); return Db::insert('fiscal', $row + ['rel' => $s['rel'], 'goods' => '', 'amount' => (float)Db::val("SELECT SUM(amount) FROM fiscal WHERE rel=? AND kind<>'ret' AND status='DONE'", [$s['rel']])]); }
            $g = json_decode($s['goods'], true); $now = array_column(Db::all('SELECT id,qty-ret q FROM order_items WHERE order_id=?', [$o]), 'q', 'id'); $L = []; $rest = 0;
            foreach ($g['L'] as $l) { $q = $l['q'] - $l['r'] - ($full ? 0 : max(0, (int)round(($now[$l['i']] ?? 0) * 1000))); if ($q > 0) $L[] = ['q' => $q] + $l; $rest += $l['q'] - $l['r'] - max(0, $q); }
            if (!$L) throw new UserError('Спершу запишіть повернення товару'); $dsc = $rest > 0 ? 0 : $g['d']; $sum = (self::sumL($L) - $dsc) / 100;
            return Db::insert('fiscal', $row + ['rel' => '', 'goods' => json_encode(['L' => $L, 'd' => $dsc], JSON_UNESCAPED_UNICODE), 'amount' => min($sum, round($s['amount'] - $s['ret'], 2))]);
        });
        return self::man($id);
    }
    /** Чек без участі людини: онлайн-оплата й накладений платіж, якщо це ввімкнено. Помилка чека ніколи не заважає записати гроші. */
    static function auto(int $order, float $sum, string $how): void {
        try {
            if (!self::on() || ($how === 'net' ? Set::get('cb_net', '1') !== '1' || Set::get('nv_mode') === 'test' : Set::get('cb_cod') !== '1' && self::chain($order) === '')) return; $o = Orders::row($order); if ($o['legacy']) return;
            $id = self::add($o, $sum, $how, true); self::run($id);
        } catch (CbDown $e) {} catch (Throwable $e) { if (!$e instanceof UserError) logErr('fiscal ' . $e); self::tell($order, $e instanceof UserError ? $e->getMessage() : 'внутрішня помилка'); }
    }
    private static function tell(int $order, string $m): void { try { Orders::log($order, "Чек не видано: $m"); TG::send('🧾 Чек не видано, замовлення №' . Db::val('SELECT num FROM orders WHERE id=?', [$order]) . "\n$m"); } catch (Throwable $e) { logErr('fiscal tg ' . $e->getMessage()); } }
    static function autoBack(int $order, float $sum): void { try { if (self::on() && abs(self::issued($order) - $sum) < 0.01) self::back(['id' => $order, 'full' => 1], true); } catch (Throwable $e) { self::tell($order, 'повернення: ' . $e->getMessage()); } }
    static function poll(): void {
        if (!self::on()) return;
        foreach (Db::all("SELECT * FROM fiscal WHERE status IN('wait','CREATED') ORDER BY id LIMIT 20") as $r) try { self::run((int)$r['id']); } catch (CbDown $e) { if ((int)$r['tries'] === 8) self::tell((int)$r['order_id'], $e->getMessage()); break; } catch (Throwable $e) { self::tell((int)$r['order_id'], $e->getMessage()); }
        if (($z = (string)Set::get('cb_shift', '')) !== '') { $s = self::call('GET', '/cashier/shift'); if (($s['id'] ?? '') !== $z) Set::put('cb_shift', ''); elseif (($s['status'] ?? '') === 'OPENED' && (date('Hi') >= '2330' || date('Y-m-d', strtotime((string)($s['opened_at'] ?? 'now'))) !== date('Y-m-d'))) self::close(); } // зміну, яку відкрила CRM, вона ж і закриває щодня
    }
    static function pdf(int $id): void {
        $r = Db::one("SELECT * FROM fiscal WHERE id=? AND status='DONE'", [$id]) ?? throw new UserError('Чек не знайдено'); $b = self::call('GET', "/receipts/{$r['uid']}/pdf", null, true); if (!is_string($b) || !str_starts_with($b, '%PDF')) throw new UserError('Checkbox не віддав чек');
        header('Content-Type: application/pdf'); header('Content-Disposition: inline; filename="check.pdf"'); header('Content-Length: ' . strlen($b)); echo $b;
    }
    static function test(): array { Auth::need('settings'); $i = self::call('GET', '/cash-registers/info') ?? []; $s = self::call('GET', '/cashier/shift') ?? []; return ['reg' => (string)($i['fiscal_number'] ?? ''), 'test' => !empty($i['is_test']), 'open' => ($s['status'] ?? '') === 'OPENED']; }
}
/** Немає зв’язку або результат невідомий: чек лишається в черзі. */
final class CbDown extends UserError {}
/** Чітка відмова Checkbox із кодом причини. */
final class CbNo extends UserError { function __construct(string $m, public string $c = '') { parent::__construct($m); } }
