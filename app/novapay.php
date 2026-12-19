<?php
// Онлайн-оплата через NovaPay: клієнт відкриває сторінку замовлення, платить карткою, гроші самі записуються в касу.
final class NvPay {
    const END = ['paid', 'expired', 'voided', 'blocked']; // failed тут немає: після невдалої спроби клієнт може заплатити ще раз
    const URL = ['test' => 'https://api-qecom.novapay.ua', 'prod' => 'https://api-ecom.novapay.ua'];
    static function on(): bool { return Set::get('nv_on') === '1' && Set::get('nv_key') && (string)Set::get('nv_id', '') !== ''; }
    private static function call(string $path, array $b): array {
        $k = openssl_pkey_get_private((string)Set::get('nv_key', '')); if (!$k) throw new UserError('Ключ NovaPay не читається. Вставте його ще раз повністю.');
        $j = json_encode(['merchant_id' => (string)Set::get('nv_id')] + $b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); $sg = ''; if (!openssl_sign($j, $sg, $k, OPENSSL_ALGO_SHA256)) throw new UserError('Не вдалося підписати запит до NovaPay'); // підписуються саме ті байти, що надсилаються
        $c = curl_init((cfg('nv_url') ?: self::URL[Set::get('nv_mode') === 'test' ? 'test' : 'prod']) . $path);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $j, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'x-sign: ' . base64_encode($sg)], CURLOPT_USERAGENT => 'VMPartsCRM/' . CRM_VERSION]);
        $r = curl_exec($c); $h = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE); if ($r === false || $h === 0) throw new UserError('NovaPay не відповідає, спробуйте за хвилину');
        $d = json_decode((string)$r, true); if ($h >= 200 && $h < 300) return is_array($d) ? $d : [];
        $m = ''; if (is_array($d)) { $m = $d['error'] ?? $d['message'] ?? ''; if (!$m && !empty($d['errors'])) $m = json_encode($d['errors'], JSON_UNESCAPED_UNICODE); if (is_array($m)) $m = json_encode($m, JSON_UNESCAPED_UNICODE); }
        logErr("novapay $path $h " . s((string)$r, 500));
        throw new UserError('NovaPay: ' . (in_array($h, [401, 403], true) ? 'ключ або ID мерчанта не підходить' : (s((string)$m, 180) ?: "помилка $h")));
    }
    /** Чому зараз платити онлайн не можна; порожньо, якщо можна. Головне: не дати заплатити двічі. */
    static function why(array $o): string {
        $st = Orders::statuses()[$o['status_id']] ?? [];
        return match (true) { !empty($o['legacy']) => 'Це замовлення перенесене з RO App', !in_array($st['stage'] ?? '', ['new', 'work', 'ship'], true) || ($st['code'] ?? '') === 'returning' => 'Замовлення вже закрите', round($o['total'] - $o['paid'], 2) < 1 => 'Замовлення вже оплачене',
            $o['pay'] === 'prom' => 'Це замовлення оплачується через Prom', $o['pay'] === 'cod' && $o['ttn'] !== '' => 'ТТН уже створено з накладеним платежем: клієнт заплатив би двічі', default => '' };
    }
    static function sum(array $o): float { $due = round($o['total'] - $o['paid'], 2); $ask = (float)($o['pay_sum'] ?? 0); return $ask >= 1 && $ask < $due ? $ask : $due; }
    /** Кнопка на сторінці клієнта: у накладеному платежі лише тоді, коли ви самі попросили оплату або ввімкнули це в налаштуваннях. */
    static function shown(array $o): bool { return self::on() && self::why($o) === '' && (Set::get('nv_mode') !== 'test' || $o['pay_sum'] !== null) && ($o['pay'] !== 'cod' || $o['pay_sum'] !== null || Set::get('nv_cod') === '1'); }
    static function site(): string { return (Sec::https() ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/'; }

    /** Адреса сторінки оплати. Відкрита раніше сесія на ту саму суму використовується знову. */
    static function start(array $o): string {
        if (!self::shown($o)) throw new UserError(self::why($o) ?: 'Онлайн-оплату вимкнено');
        if (!Db::val('SELECT GET_LOCK(?,15)', ["vmcrm_nv{$o['id']}"])) throw new UserError('Оплата вже відкривається');
        foreach (Db::all("SELECT * FROM nvpay WHERE order_id=? AND status NOT IN('" . implode("','", self::END) . "')", [$o['id']]) as $r) {
            $r = self::check($r); if ($r['status'] === 'paid') throw new UserError('Оплату вже отримано, дякуємо!');
            if (in_array($r['status'], self::END, true)) continue;
            if ($r['status'] !== 'failed' && (float)$r['amount'] === self::sum($o) && strtotime($r['created_at']) > time() - 1200 && $r['url'] !== '') return $r['url'];
            if (in_array($r['status'], ['processing', 'processing_void', 'holded'], true)) throw new UserError('Попередня оплата ще обробляється. Оновіть сторінку за хвилину.');
            self::expire($r);
        }
        $ph = phoneN((string)$o['phone']); if (strlen($ph) !== 12) throw new UserError('У замовленні немає телефону клієнта, а NovaPay його вимагає');
        $sum = self::sum($o); $full = abs($sum - round($o['total'] - $o['paid'], 2)) < 0.01 && (float)$o['paid'] === 0.0; $no = Set::get('num_prefix', '') . $o['num']; $page = self::site() . 'p.php?k=' . $o['pub']; $nm = preg_split('/\s+/', trim((string)$o['client']));
        $s = self::call('/v1/session', array_filter(['client_first_name' => s(count($nm) > 1 ? implode(' ', array_slice($nm, 0, -1)) : ($nm[0] ?? ''), 60), 'client_last_name' => count($nm) > 1 ? s((string)end($nm), 60) : '', 'client_phone' => "+$ph", 'metadata' => ['order' => (string)$no], 'callback_url' => self::site() . 'pay.php', 'success_url' => "$page&paid=1", 'fail_url' => "$page&paid=0"], fn($v) => $v !== ''));
        $sid = (string)($s['id'] ?? ''); if (!preg_match('/^[\w-]{8,64}$/', $sid)) throw new UserError('NovaPay не створила оплату, спробуйте ще раз');
        $L = $full ? array_map(fn($i) => ['description' => s($i['name'], 120), 'count' => (float)$i['qty'], 'price' => (float)$i['price']], Db::all('SELECT name,qty-ret qty,price FROM order_items WHERE order_id=? AND qty>ret ORDER BY sort,id', [$o['id']])) : [];
        if (!$L || abs(array_sum(array_map(fn($i) => $i['count'] * $i['price'], $L)) - $sum) > 0.01) $L = [['description' => ($full ? 'Оплата' : 'Часткова оплата') . " замовлення №$no", 'count' => 1, 'price' => $sum]]; // зі знижкою рядки не сходяться із сумою
        $id = Db::insert('nvpay', ['order_id' => $o['id'], 'sid' => $sid, 'amount' => $sum, 'status' => 'created', 'url' => '', 'created_at' => now(), 'checked_at' => now()]);
        $p = self::call('/v1/payment', ['session_id' => $sid, 'external_id' => "$no-$id", 'amount' => $sum, 'products' => $L]); $u = (string)($p['url'] ?? '');
        if (!preg_match('~^https://([a-z0-9-]+\.)*novapay\.ua/~i', $u) && !cfg('nv_url')) throw new UserError('NovaPay не віддала посилання на оплату');
        Db::update('nvpay', $id, ['url' => s($u, 1000)]); Orders::log((int)$o['id'], 'Клієнт відкрив оплату на ' . money($sum));
        return $u;
    }
    private static function expire(array $r): void { try { self::call('/v1/expire', ['session_id' => $r['sid']]); Db::update('nvpay', (int)$r['id'], ['status' => 'expired']); } catch (UserError $e) { $r = self::check($r); if ($r['status'] === 'paid') throw new UserError('Оплату вже отримано, дякуємо!'); if (!in_array($r['status'], [...self::END, 'failed'], true)) throw $e; } }
    /** Перед накладеним платежем відкриті оплати закриваються, щоб клієнт не заплатив і карткою, і на пошті. */
    static function close(int $order): void {
        if (!self::on()) return;
        foreach (Db::all("SELECT * FROM nvpay WHERE order_id=? AND status NOT IN('" . implode("','", self::END) . "')", [$order]) as $r) { $r = self::check($r); if ($r['status'] === 'paid') throw new UserError('Клієнт щойно оплатив онлайн. Відкрийте замовлення ще раз: накладений платіж змінився.'); if (!in_array($r['status'], self::END, true)) self::expire($r); }
    }
    /** Єдине місце, де оплата стає грошима: статус питаємо в самої NovaPay, сповіщенням ззовні не віримо. */
    static function check(array $r): array {
        $x = self::call('/v1/get-status', ['session_id' => $r['sid']]); $st = s((string)($x['status'] ?? ''), 30); if ($st === '') return $r;
        $do = ''; $sum = isset($x['amount']) && (float)$x['amount'] > 0 ? round((float)$x['amount'], 2) : (float)$r['amount']; $tell = '';
        $r = Db::tx(function () use ($r, $st, $sum, &$tell, &$do) {
            $r = Db::one('SELECT * FROM nvpay WHERE id=? FOR UPDATE', [$r['id']]); $u = ['status' => $st, 'checked_at' => now()]; $o = Orders::row((int)$r['order_id']);
            if ($st === 'paid' && !$r['money_id']) {
                $acc = Db::one('SELECT * FROM accounts WHERE id=? AND active=1', [(int)Set::get('nv_acc', 0)]) ?? Db::one("SELECT * FROM accounts WHERE active=1 ORDER BY kind='bank' DESC,sort,id LIMIT 1") ?? throw new UserError('Немає жодної каси');
                $u['money_id'] = Db::insert('money', ['account_id' => $acc['id'], 'amount' => $sum, 'kind' => 'order', 'category' => 'Оплата замовлення', 'order_id' => $o['id'], 'contact_id' => $o['client_id'], 'note' => Set::get('nv_mode') === 'test' ? 'NovaPay, ТЕСТ, не справжні гроші' : 'NovaPay, онлайн', 'user_id' => null, 'created_at' => now()]); $u['amount'] = $sum; $u['paid_at'] = now();
                if (($pc = (float)str_replace(',', '.', (string)Set::get('nv_fee', ''))) > 0 && $pc < 20) Db::insert('money', ['account_id' => $acc['id'], 'amount' => -round($sum * $pc / 100, 2), 'kind' => 'expense', 'category' => 'Комісія NovaPay', 'note' => "Замовлення №{$o['num']}", 'user_id' => null, 'created_at' => now()]);
                Db::run('UPDATE orders SET pay_sum=NULL,ver=ver+1,updated_at=? WHERE id=?', [now(), $o['id']]); Orders::log((int)$o['id'], 'Оплата онлайн ' . money($sum) . ' — ' . $acc['name'], 'pay'); Orders::recalc((int)$o['id']);
                $do = 'paid'; $tell = "💳 Оплата онлайн " . money($sum) . "\nЗамовлення №{$o['num']}"; $due = round($o['total'] - $o['paid'] - $sum, 2); if ($due > 0) $tell .= ', лишилося ' . money($due); if ($due < -0.01) $tell .= "\nУвага: клієнт переплатив " . money(-$due);
                if ((Orders::statuses()[$o['status_id']]['stage'] ?? '') === 'cancel') $tell .= "\nУвага: замовлення скасоване, гроші треба повернути";
            }
            if ($st === 'voided' && $r['money_id'] && !$r['back_id']) {
                $m = Db::one('SELECT * FROM money WHERE id=?', [$r['money_id']]);
                if ($m) { $u['back_id'] = Db::insert('money', ['account_id' => $m['account_id'], 'amount' => -$m['amount'], 'kind' => 'order', 'category' => 'Повернення клієнту', 'order_id' => $o['id'], 'contact_id' => $o['client_id'], 'note' => 'NovaPay, повернення', 'user_id' => Auth::id(), 'created_at' => now()]); Orders::log((int)$o['id'], 'NovaPay повернула клієнту ' . money($m['amount']), 'pay'); Orders::recalc((int)$o['id']); $do = 'back'; $tell = '↩️ NovaPay повернула ' . money($m['amount']) . ", замовлення №{$o['num']}"; }
            }
            Db::update('nvpay', (int)$r['id'], $u); return $u + $r;
        });
        if ($tell !== '') try { TG::send($tell); } catch (Throwable $e) { logErr('nvpay tg ' . $e->getMessage()); }
        if ($do === 'paid') Fisc::auto((int)$r['order_id'], (float)$r['amount'], 'net'); elseif ($do === 'back') Fisc::autoBack((int)$r['order_id'], (float)$r['amount']);
        return $r;
    }
    /** Фонова перевірка: оплата запишеться, навіть якщо сповіщення від NovaPay не дійшло. */
    static function poll(): void {
        if (!self::on()) return;
        foreach (Db::all("SELECT * FROM nvpay WHERE status NOT IN('" . implode("','", self::END) . "') AND created_at>? AND (status<>'failed' OR created_at>?) ORDER BY checked_at LIMIT 40", [date('Y-m-d H:i:s', time() - 5 * 86400), date('Y-m-d H:i:s', time() - 86400)]) as $r) try { self::check($r); } catch (Throwable $e) { logErr('nvpay ' . $e->getMessage()); }
    }
    static function link(array $d): array {
        if (!self::on()) throw new UserError('Спершу підключіть NovaPay: Налаштування → Онлайн-оплата'); $id = (int)($d['id'] ?? 0); $o = Orders::row($id); if ($w = self::why($o)) throw new UserError($w);
        if (strlen(phoneN((string)Db::val('SELECT phone FROM contacts WHERE id=?', [$o['client_id']]))) !== 12) throw new UserError('Вкажіть телефон клієнта: NovaPay його вимагає');
        $due = round($o['total'] - $o['paid'], 2); $sum = round(n($d['sum'] ?? 0), 2) ?: $due; if ($sum < 1 || $sum > $due + 0.01) throw new UserError('Сума має бути від 1 ₴ до ' . money($due));
        if ((float)$sum !== (float)($o['pay_sum'] ?? 0)) { Db::update('orders', $id, ['pay_sum' => $sum]); Orders::log($id, 'Посилання на оплату ' . money($sum)); }
        return ['k' => Orders::link($id, false)['k'], 'sum' => $sum];
    }
    static function refresh(int $order): array { foreach (Db::all('SELECT * FROM nvpay WHERE order_id=? ORDER BY id DESC LIMIT 5', [$order]) as $r) if ($r['status'] !== 'expired') self::check($r); return ['ok' => true]; }
    static function refund(int $id): array {
        Auth::need('money'); Auth::need('delete'); $r = Db::one('SELECT * FROM nvpay WHERE id=?', [$id]) ?? throw new UserError('Оплату не знайдено'); if ($r['status'] !== 'paid') throw new UserError('Повернути можна лише отриману оплату');
        self::call('/v1/void', ['session_id' => $r['sid']]); $r = self::check($r); return ['status' => $r['status']];
    }
    /** Перевірка ключа без списання грошей: сесія створюється й одразу закривається. */
    static function test(): array {
        Auth::need('settings'); $ph = phoneN((string)Set::get('company_phone', '')) ?: '380501112233';
        $s = self::call('/v1/session', ['client_phone' => "+$ph", 'metadata' => ['order' => 'test']]); if (empty($s['id'])) throw new UserError('NovaPay відповіла без номера сесії'); try { self::call('/v1/expire', ['session_id' => $s['id']]); } catch (UserError $e) {} return ['ok' => true];
    }
}
