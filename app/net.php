<?php
// Нова Пошта, Prom, Telegram.
final class NP {
    static string $url = 'https://api.novaposhta.ua/v2.0/json/';
    static function call(string $m, string $f, array $p = []): array {
        $k = Set::get('np_key', '');
        if (!$k) throw new UserError('Додайте ключ Нової Пошти в налаштуваннях');
        for ($i = 0; ; $i++) { // Нова Пошта обмежує частоту запитів: чекаємо й повторюємо
            $j = httpJson(cfg('np_url') ?: self::$url, ['apiKey' => $k, 'modelName' => $m, 'calledMethod' => $f, 'methodProperties' => (object)$p])['json'];
            if ($i >= 5 || !empty($j['success']) || !preg_match('/many requests|limit/i', implode(' ', array_map('strval', array_values($j['errors'] ?? []))))) break;
            sleep(cfg('np_url') ? 0 : 2 + $i * 2);
        }
        if (empty($j['success'])) throw new UserError('Нова Пошта: ' . (implode('; ', array_map('strval', array_values($j['errors'] ?? []))) ?: 'немає відповіді'));
        return $j['data'] ?? [];
    }
    static function cities(string $q): array {
        if (mb_strlen($q) < 2) return [];
        $r = self::call('Address', 'searchSettlements', ['CityName' => $q, 'Limit' => '15', 'Page' => '1']);
        return array_map(fn($a) => ['name' => $a['Present'], 'ref' => $a['DeliveryCity']], $r[0]['Addresses'] ?? []);
    }
    static function warehouses(string $city, string $q): array {
        if (!$city) return [];
        return array_map(fn($a) => ['name' => $a['Description'], 'ref' => $a['Ref'], 'postomat' => ($a['CategoryOfWarehouse'] ?? '') === 'Postomat'], self::call('Address', 'getWarehouses', ['CityRef' => $city, 'FindByString' => $q, 'Limit' => '40', 'Page' => '1']));
    }
    static function senders(): array {
        Auth::need('settings'); $o = [];
        foreach (self::call('Counterparty', 'getCounterparties', ['CounterpartyProperty' => 'Sender', 'Page' => '1']) as $c)
            foreach (self::call('Counterparty', 'getCounterpartyContactPersons', ['Ref' => $c['Ref'], 'Page' => '1']) as $p)
                $o[] = ['sender' => $c['Ref'], 'contact' => $p['Ref'], 'phone' => $p['Phones'] ?? '', 'name' => trim(($c['Description'] ?? '') . ' — ' . ($p['Description'] ?? ''))];
        return $o;
    }
    static function create(array $d): array {
        if (!Db::val('SELECT GET_LOCK(?,0)', ['vmcrm_ttn_' . (int)($d['id'] ?? 0)])) throw new UserError('ТТН для цього замовлення вже створюється'); // подвійне натискання не створить дві ТТН
        $o = Orders::row((int)$d['id']); if (n($d['cod'] ?? 0) > 0) { NvPay::close((int)$o['id']); $o = Orders::row((int)$d['id']); if (n($d['cod']) > round($o['total'] - $o['paid'], 2) + 1 && Db::val("SELECT 1 FROM nvpay WHERE order_id=? AND status='paid'", [$o['id']])) throw new UserError('Клієнт уже заплатив частину онлайн. Накладений платіж має бути не більший за ' . money(max(0, $o['total'] - $o['paid']))); }
        if ($o['ttn']) throw new UserError('У замовленні вже є ТТН ' . $o['ttn']);
        foreach (['np_sender', 'np_contact', 'np_city_ref', 'np_wh_ref'] as $k) if (!Set::get($k)) throw new UserError('Заповніть відправника в налаштуваннях Нової Пошти');
        $city = s($d['city_ref'] ?? $o['ship_city_ref'], 40); $wh = s($d['wh_ref'] ?? $o['ship_wh_ref'], 40);
        if (!$city || !$wh) throw new UserError('Виберіть місто й відділення зі списку Нової Пошти');
        $last = s($d['last'] ?? '', 60); $first = s($d['first'] ?? '', 60); $ph = phoneN($d['phone'] ?? '');
        if ($last === '' || $first === '' || strlen($ph) !== 12) throw new UserError('Вкажіть прізвище, ім’я та повний телефон отримувача');
        $r = self::call('Counterparty', 'save', ['FirstName' => $first, 'MiddleName' => s($d['middle'] ?? '', 60), 'LastName' => $last, 'Phone' => $ph, 'Email' => '', 'CounterpartyType' => 'PrivatePerson', 'CounterpartyProperty' => 'Recipient'])[0] ?? [];
        $w = max(0.1, n($d['weight'] ?? 1)); [$l, $b, $h] = array_map(fn($k) => max(1, (int)($d[$k] ?? 10)), ['len', 'wid', 'hei']);
        $cod = max(0, round(n($d['cod'] ?? 0))); $cost = max(1, n($d['cost'] ?? $o['total']));
        $p = ['PayerType' => ($d['payer'] ?? '') === 'Sender' ? 'Sender' : 'Recipient', 'PaymentMethod' => 'Cash', 'DateTime' => date('d.m.Y'), 'CargoType' => 'Parcel', 'VolumeGeneral' => (string)round($l * $b * $h / 1e6, 4), 'Weight' => (string)$w,
            'ServiceType' => !empty($d['postomat']) ? 'WarehousePostomat' : 'WarehouseWarehouse', 'SeatsAmount' => '1', 'Description' => s($d['descr'] ?? '', 100) ?: 'Автозапчастини', 'Cost' => (string)$cost,
            'CitySender' => Set::get('np_city_ref'), 'Sender' => Set::get('np_sender'), 'SenderAddress' => Set::get('np_wh_ref'), 'ContactSender' => Set::get('np_contact'), 'SendersPhone' => phoneN(Set::get('np_phone', '')),
            'CityRecipient' => $city, 'Recipient' => $r['Ref'] ?? '', 'RecipientAddress' => $wh, 'ContactRecipient' => $r['ContactPerson']['data'][0]['Ref'] ?? '', 'RecipientsPhone' => $ph,
            'OptionsSeat' => [['volumetricVolume' => (string)round($l * $b * $h / 4000, 2), 'volumetricWidth' => (string)$b, 'volumetricLength' => (string)$l, 'volumetricHeight' => (string)$h, 'weight' => (string)$w]]];
        if ($cod > 0) { if (Set::get('np_cod') === 'control') $p['AfterpaymentOnGoodsCost'] = (string)$cod; else $p['BackwardDeliveryData'] = [['PayerType' => 'Recipient', 'CargoType' => 'Money', 'RedeliveryString' => (string)$cod]]; }
        $t = self::call('InternetDocument', 'save', $p)[0] ?? [];
        if (empty($t['IntDocNumber'])) throw new UserError('Нова Пошта не повернула номер ТТН');
        Db::update('orders', (int)$o['id'], ['ttn' => $t['IntDocNumber'], 'ttn_ref' => $t['Ref'] ?? '', 'np_reg' => '', 'track_code' => 1, 'track_text' => 'ТТН створено', 'ship_city_ref' => $city, 'ship_wh_ref' => $wh, 'ver' => $o['ver'] + 1, 'updated_at' => now()]);
        Orders::log((int)$o['id'], "Створено ТТН {$t['IntDocNumber']}, доставка " . money($t['CostOnSite'] ?? 0));
        Ship::learn((int)$o['id'], [$w, $l, $b, $h]);
        Prom::sendTtn((int)$o['id']);
        return ['ttn' => $t['IntDocNumber'], 'price' => (float)($t['CostOnSite'] ?? 0), 'date' => $t['EstimatedDeliveryDate'] ?? ''];
    }
    static function cancel(int $id): array {
        $o = Orders::row($id);
        if (!$o['ttn_ref']) throw new UserError('Цю ТТН створено не в CRM, видаліть її в кабінеті Нової Пошти');
        self::call('InternetDocument', 'delete', ['DocumentRefs' => $o['ttn_ref']]);
        Db::update('orders', $id, ['ttn' => '', 'ttn_ref' => '', 'track_code' => null, 'track_text' => '', 'ver' => $o['ver'] + 1]);
        Orders::log($id, "Видалено ТТН {$o['ttn']}");
        return ['id' => $id];
    }
    /** Статус посилки → статус замовлення. */
    static function target(int $c): ?string {
        return match (true) { in_array($c, [4, 41, 5, 6, 101, 104, 112, 12], true) => 'sent', in_array($c, [7, 8], true) => 'arrived', in_array($c, [9, 10, 11, 106], true) => 'taken', in_array($c, [102, 103, 105, 108], true) => 'returning', default => null };
    }
    static function track(array $ids = []): array {
        $rows = Db::all("SELECT o.id,o.num,o.ttn,o.total,o.paid,o.pay,o.legacy,o.track_code,s.code,c.phone_n,c.name client FROM orders o JOIN statuses s ON s.id=o.status_id LEFT JOIN contacts c ON c.id=o.client_id WHERE o.ship='np' AND o.ttn<>'' AND (s.code IN('pack','sent','arrived','returning') OR (o.legacy=0 AND s.code IN('new','buy','wait')) OR (s.code='taken' AND o.paid<o.total AND o.status_at>'" . date('Y-m-d', time() - 60 * 86400) . "'))" . ($ids ? ' AND o.id IN(' . Db::in($ids) . ')' : '') . ' ORDER BY o.track_at LIMIT 1000', $ids);
        $n = 0;
        foreach (array_chunk($rows, 100) as $part) {
            $by = []; foreach ($part as $r) $by[$r['ttn']][] = $r; // в одній посилці бувають товари кількох замовлень
            foreach (self::call('TrackingDocument', 'getStatusDocuments', ['Documents' => array_map(fn($r) => ['DocumentNumber' => $r[0]['ttn'], 'Phone' => $r[0]['phone_n']], array_values($by))]) as $t) foreach ($by[$t['Number'] ?? ''] ?? [] as $o) try {
                $code = (int)($t['StatusCode'] ?? 0);
                $u = ['track_code' => $code, 'track_text' => s($t['Status'] ?? ''), 'track_at' => now()];
                if (in_array($code, [7, 8], true) && ($x = strtotime((string)($t['ActualDeliveryDate'] ?? ''))) && $x > 0) $u['arrived_at'] = date('Y-m-d H:i:s', $x);
                Db::update('orders', $o['id'], $u);
                $to = self::target($code);
                if ($to === 'taken') { $to = self::received($o, $t, $code); if ($o['code'] === 'taken' && $to === 'done') { Orders::setStatus((int)$o['id'], (int)Orders::byCode('done')['id'], 'Нова Пошта'); if ($o['legacy']) RoApi::settle((int)$o['id']); $n++; continue; } }
                $rank = ['new' => 0, 'buy' => 0, 'wait' => 0, 'pack' => 0, 'sent' => 1, 'arrived' => 2, 'taken' => 3, 'returning' => 3, 'done' => 4];
                if ($to && $to !== $o['code'] && $o['code'] !== 'returning' && $rank[$to] > $rank[$o['code']]) { Orders::setStatus((int)$o['id'], (int)Orders::byCode($to)['id'], 'Нова Пошта'); if ($to === 'done' && $o['legacy']) RoApi::settle((int)$o['id']); $n++; }
            } catch (Throwable $e) { logErr("track №{$o['num']} " . ($e instanceof UserError ? $e->getMessage() : $e)); }
        }
        return ['checked' => count($rows), 'moved' => $n];
    }
    const TTN = '/(?<!\d)(?:20[4-9]\d|59\d\d)\d{10}(?!\d)/';
    /** Підтягує ТТН з кабінету Нової Пошти до замовлень: за телефоном отримувача й датою. */
    static function link(array $d, bool $auto = false): array {
        if (!$auto) Auth::need('settings'); @set_time_limit(600); $m = min(24, max(1, (int)($d['months'] ?? 12))); $docs = [];
        $one = isset($d['back']) ? min(24, max(0, (int)$d['back'])) : null; // по місяцю за запит, щоб сторінка не чекала довго
        for ($i = $one ?? 0; $i < ($one === null ? $m : $one + 1); $i++) {
            $a = strtotime(date('Y-m-01') . " -$i month"); $b = min(time() + 86400, strtotime(date('Y-m-t', $a)));
            for ($p = 1; $p <= 40; $p++) {
                $L = self::call('InternetDocument', 'getDocumentList', ['DateTimeFrom' => date('d.m.Y', $a), 'DateTimeTo' => date('d.m.Y', $b), 'Page' => (string)$p, 'GetFullList' => '0']); $new = 0;
                foreach ($L as $x) {
                    $n = (string)($x['IntDocNumber'] ?? ''); if ($n === '' || isset($docs[$n])) continue; $new++; $ph = '';
                    foreach ($x as $k => $v) if (is_scalar($v) && preg_match('/recipient.*phone/i', $k) && strlen(phoneN($v)) === 12) { $ph = phoneN($v); break; }
                    $docs[$n] = ['n' => $n, 'ref' => (string)($x['Ref'] ?? ''), 'phone' => $ph, 'at' => strtotime((string)(($x['CreateTime'] ?? '') ?: ($x['DateTime'] ?? ''))) ?: $a, 'sum' => (float)($x['Cost'] ?? 0)];
                }
                if (!$new) break; usleep(700000);
            }
        }
        uasort($docs, fn($a, $b) => $a['at'] <=> $b['at']); $n = $was = 0; $no = $hit = [];
        Db::tx(function () use ($docs, $auto, &$n, &$was, &$no, &$hit) {
            foreach ($docs as $x) {
                if (Db::val('SELECT 1 FROM orders WHERE ttn=? LIMIT 1', [$x['n']])) { $was++; continue; }
                $o = $x['phone'] === '' ? null : Db::one("SELECT o.id,o.total FROM orders o JOIN contacts c ON c.id=o.client_id JOIN statuses s ON s.id=o.status_id WHERE " . ($auto ? "s.stage IN('new','work','ship') AND " : '') . " (c.phone_n=? OR c.phone2=?) AND o.ttn='' AND o.ship IN('np','other') AND o.created_at<=? AND o.created_at>=? ORDER BY ABS(o.total-?)<1 DESC, o.created_at DESC LIMIT 1", [$x['phone'], phoneF($x['phone']), date('Y-m-d 23:59:59', $x['at']), date('Y-m-d 00:00:00', $x['at'] - 45 * 86400), $x['sum']]);
                if (!$o) { $no[] = $x['n']; continue; }
                Db::update('orders', (int)$o['id'], ['ttn' => $x['n'], 'ttn_ref' => '', 'ship' => 'np']); Db::run('UPDATE orders SET ver=ver+1 WHERE id=? AND legacy=0', [$o['id']]); Orders::log((int)$o['id'], "ТТН {$x['n']} знайдено в Новій Пошті"); $n++; $hit[] = (int)$o['id'];
            }
        });
        if ($auto) foreach ($hit as $i) try { Prom::sendTtn($i); } catch (Throwable $e) { logErr('ttn→prom ' . $e->getMessage()); }
        return ['found' => count($docs), 'linked' => $n, 'was' => $was, 'left' => count($no), 'sample' => array_slice(array_reverse($no), 0, 50)];
    }
    /** ТТН, створені в кабінеті, самі потрапляють у замовлення. Запит робиться, лише коли є замовлення без ТТН. */
    static function auto(): void {
        if (!Db::val("SELECT 1 FROM orders o JOIN statuses s ON s.id=o.status_id WHERE o.ttn='' AND o.ship='np' AND s.stage IN('new','work','ship') AND o.created_at>? LIMIT 1", [date('Y-m-d', time() - 45 * 86400)])) return;
        self::link(['back' => 0], true); if ((int)date('j') < 8) self::link(['back' => 1], true);
    }
    /** Клієнт забрав посилку: зараховує накладений платіж у вибрану касу. Повертає, у який статус перевести замовлення. */
    private static function received(array $o, array $t, int $code): string {
        $got = 0.0; $k = 'vmcrm_cod_' . $o['ttn']; Db::val('SELECT GET_LOCK(?,20)', [$k]);
        try { $to = Db::tx(function () use ($o, $t, $code, &$got) { $got = 0.0; return self::credit($o, $t, $code, $got); }); } finally { Db::val('SELECT RELEASE_LOCK(?)', [$k]); }
        if ($got > 0) { // чек і сповіщення — після запису грошей, щоб їхній збій оплату не скасував
            Fisc::auto((int)$o['id'], $got, 'cod');
            if (Set::get('tg_paid', '1') === '1') TG::send("💰 Посилку забрали, зараховано " . money($got) . "\nЗамовлення №{$o['num']}, {$o['client']}");
        }
        return $to;
    }
    private static function credit(array $o, array $t, int $code, float &$got): string {
        $o = array_merge($o, Db::one('SELECT total,paid,pay,ttn FROM orders WHERE id=? FOR UPDATE', [$o['id']]) ?? []); // поки Нова Пошта відповідала, оплату могли вже записати
        $left = round($o['total'] - $o['paid'], 2); if ($left <= 0.01) return 'done';
        $at = null; foreach (['RecipientDateTime', 'ActualDeliveryDate'] as $k) if (($x = strtotime((string)($t[$k] ?? ''))) && $x > 946684800) { $at = $x; break; }
        if ($o['legacy']) { // гроші за посилки, забрані ще до переходу, вже враховані в касах RO App
            $cut = strtotime((string)Set::get('ro_applied', '')) ?: time();
            if (!$at || $at < $cut - 3 * 86400) return 'done';
            if ($at < $cut) return 'taken';
        }
        if (Db::val("SELECT 1 FROM money WHERE order_id=? AND kind='order' AND amount>0 AND note=? LIMIT 1", [$o['id'], "Нова Пошта, ТТН {$o['ttn']}"])) return 'taken'; // переказ за цією ТТН уже зараховано
        $mode = Set::get('np_pay', 'taken'); if ($mode === 'off' || ($mode === 'paid' && $code !== 11)) return 'taken';
        $has = array_key_exists('RedeliverySum', $t) || array_key_exists('AfterpaymentOnGoodsCost', $t); $cod = max((float)($t['RedeliverySum'] ?? 0), (float)($t['AfterpaymentOnGoodsCost'] ?? 0));
        if ($has) $cod = round($cod - (float)Db::val("SELECT COALESCE(SUM(amount),0) FROM money WHERE kind='order' AND amount>0 AND note=?", ["Нова Пошта, ТТН {$o['ttn']}"]), 2); // одна ТТН на кілька замовлень: переказ ділиться, а не множиться
        if ($has ? $cod <= 0 : $o['pay'] !== 'cod') return 'taken'; // без накладеного платежу гроші підтверджує людина
        $sum = $has ? min($left, $cod) : $left;
        $acc = (int)Set::get('np_acc', 0); if (!$acc || !Db::val('SELECT 1 FROM accounts WHERE id=? AND active=1', [$acc])) $acc = (int)Db::val("SELECT id FROM accounts WHERE active=1 ORDER BY kind='bank' DESC,sort,id LIMIT 1");
        Orders::pay(['id' => (int)$o['id'], 'amount' => $sum, 'account_id' => $acc, 'note' => "Нова Пошта, ТТН {$o['ttn']}"]);
        $got = $sum; if ($sum + 1 > $left) Orders::even((int)$o['id']);
        $x = Orders::row((int)$o['id']); return $x['paid'] + 0.01 >= $x['total'] ? 'done' : 'taken';
    }
}

final class Prom {
    static string $url = 'https://my.prom.ua/api/v1/';
    static function cabs(): array { return array_values(array_filter(Set::get('prom', []), fn($c) => $c['on'] && $c['token'])); }
    private static function api(array $c, string $path, ?array $body = null): array {
        $r = httpJson((cfg('prom_url') ?: self::$url) . $path, $body, ['Authorization: Bearer ' . $c['token'], 'X-LANGUAGE: uk']);
        if ($r['code'] === 401 || $r['code'] === 403) throw new UserError("Prom «{$c['name']}»: ключ не підходить або не має прав на замовлення");
        if ($r['code'] >= 400) throw new UserError("Prom «{$c['name']}»: помилка {$r['code']} " . s($r['json']['error'] ?? '', 120));
        return $r['json'];
    }
    static function sum($v): float { return n(rtrim(preg_replace('/[^\d.,\-]/u', '', (string)$v), '.,')); }
    static function sync(): array {
        $new = 0; $errs = []; $all = Set::get('prom', []);
        foreach ($all as &$c) {
            if (!$c['on'] || !$c['token']) continue;
            try {
                $from = date('Y-m-d\TH:i:s', strtotime(($c['last'] ?? '') ?: '-1 day') - 5 * 86400);
                $at = now();
                $seen = $bad = []; $last = 0;
                for ($p = 0; $p < 30; $p++) { // Prom віддає до 100 замовлень за раз, далі — від найменшого номера
                    $L = array_filter(self::api($c, 'orders/list?' . http_build_query(['limit' => 100, 'date_from' => $from] + ($last ? ['last_id' => $last] : [])))['orders'] ?? [], fn($o) => !isset($seen[$o['id']]));
                    foreach ($L as $o) { $seen[$o['id']] = 1; try { $new += self::import($c, $o) ? 1 : 0; } catch (Throwable $e) { if (!$e instanceof UserError) logErr("prom {$o['id']} $e"); $bad[$o['id']] = $e instanceof UserError ? $e->getMessage() : 'внутрішня помилка'; } } // одне зіпсоване замовлення не зупиняє решту
                    if (count($L) < 99) break; $last = min(array_keys($seen));
                }
                $was = $c['bad'] ?? []; $c['bad'] = array_map('strval', array_keys($bad)); $c['last'] = $at; $c['error'] = $bad ? 'Не перенесено замовлення Prom №' . implode(', №', array_slice(array_keys($bad), 0, 5)) . ': ' . reset($bad) : '';
                foreach ($bad as $i => $m) if (!in_array((string)$i, $was, true)) TG::send("⚠️ Замовлення Prom №$i ({$c['name']}) не перенеслося: $m. Внесіть його вручну.");
                if ($bad) $errs[] = $c['error'];
            } catch (Throwable $e) { $c['error'] = $errs[] = $e instanceof UserError ? $e->getMessage() : 'Внутрішня помилка'; if (!$e instanceof UserError) logErr('prom ' . $e); }
        }
        unset($c);
        Set::put('prom', $all);
        return ['new' => $new, 'errors' => $errs];
    }
    private static function import(array $c, array $o): bool {
        $ex = Db::one('SELECT o.id,o.alert,o.ttn,o.ship,o.ver,o.legacy,s.code,s.stage FROM orders o JOIN statuses s ON s.id=o.status_id WHERE (o.ext_cab=? AND o.ext_id=?) OR o.prom_ref=? LIMIT 1', [$c['id'], (string)$o['id'], $ref = $c['id'] . ':' . $o['id']]);
        $st = $o['status'] ?? '';
        if ($ex) {
            if ($st === 'canceled' && $ex['alert'] === '' && in_array($ex['code'], ['new', 'buy', 'wait', 'pack'], true)) { Db::update('orders', (int)$ex['id'], ['alert' => 'Скасовано на Prom']); Orders::log((int)$ex['id'], 'Клієнт скасував замовлення на Prom'); }
            $t = preg_replace('/\s+/', '', s($o['delivery_provider_data']['declaration_number'] ?? '', 40));
            if ($t !== '' && $ex['ttn'] === '' && !$ex['legacy'] && in_array($ex['stage'], ['new', 'work', 'ship'], true) && !Db::val('SELECT 1 FROM orders WHERE ttn=? LIMIT 1', [$t])) { Db::update('orders', (int)$ex['id'], ['ttn' => $t, 'ttn_ref' => '', 'track_code' => null, 'track_text' => '', 'ver' => $ex['ver'] + 1]); Orders::log((int)$ex['id'], "ТТН $t узято з Prom"); } // ТТН створили в кабінеті Prom
            return false;
        }
        if (!in_array($st, ['pending', 'received', 'paid'], true)) return false;
        $d = self::map($c, $o);
        if ($t = self::twin(phoneN($d['client']['phone']), array_sum(array_map(fn($i) => n($i['qty']) * n($i['price']), $d['items'])), $d['created_at'] ?? now())) { Db::update('orders', (int)$t['id'], ['prom_ref' => $ref]); Orders::log((int)$t['id'], 'Це замовлення є і на Prom, дубль не створено'); return false; }
        $id = Orders::save($d)['id'];
        Db::update('orders', $id, ['manager_id' => null]);
        if (!empty($o['cpa_commission']['amount'])) { Db::update('orders', $id, ['fee' => self::sum($o['cpa_commission']['amount'])]); Orders::recalc($id); }
        if ($d['ship'] === 'np' && Set::get('np_key')) try { Ship::resolve($id); } catch (Throwable $e) { if (!$e instanceof UserError) logErr('resolve ' . $e); } // адреса готова до того, як ви відкриєте замовлення
        if (Set::get('prom_ack') === '1' && $st === 'pending') try { self::api($c, 'orders/set_status', ['status' => 'received', 'ids' => [(int)$o['id']]]); } catch (UserError $e) { Orders::log($id, $e->getMessage()); }
        if (Set::get('tg_orders', '1') === '1') TG::send("🛒 Нове замовлення №" . Orders::row($id)['num'] . " ({$c['name']})\n" . $d['client']['name'] . ', ' . phoneF($d['client']['phone']) . "\n" . implode("\n", array_map(fn($i) => "• {$i['name']} × {$i['qty']}", $d['items'])) . "\n" . money(Orders::row($id)['total']));
        return true;
    }
    /** Те саме замовлення, уже внесене в RO App: телефон, сума з точністю до гривні (RO App округлює) і до 5 днів різниці. */
    private static function twin(string $ph, float $sum, string $at): ?array {
        return $ph === '' ? null : Db::one("SELECT o.id,o.num FROM orders o JOIN contacts c ON c.id=o.client_id WHERE o.legacy=1 AND o.prom_ref IS NULL AND c.phone_n=? AND LEAST(ABS(o.total-?),ABS(o.total+o.discount-?))<1.01 AND o.created_at BETWEEN ? - INTERVAL 5 DAY AND ? + INTERVAL 5 DAY ORDER BY ABS(TIMESTAMPDIFF(SECOND,o.created_at,?)) LIMIT 1", [$ph, round($sum, 2), round($sum, 2), $at, $at, $at]);
    }
    /** Дублі, що з'явилися раніше: нове неоплачене замовлення з Prom і таке саме з RO App. Кожному замовленню RO App відповідає лише одне. */
    static function dups(): array {
        $o = $used = [];
        foreach (Db::all("SELECT o.id,o.num,o.total,o.ttn,o.created_at,o.ext_cab,o.ext_id,c.name,c.phone_n FROM orders o JOIN statuses s ON s.id=o.status_id JOIN contacts c ON c.id=o.client_id WHERE o.legacy=0 AND COALESCE(o.ext_id,'')<>'' AND COALESCE(o.ext_cab,'') NOT IN('','ro') AND s.code='new' AND o.paid=0 ORDER BY o.created_at") as $p)
            foreach (Db::all("SELECT o.id,o.num FROM orders o JOIN contacts c ON c.id=o.client_id WHERE o.legacy=1 AND o.prom_ref IS NULL AND c.phone_n=? AND c.phone_n<>'' AND (?='' OR o.ttn='' OR o.ttn=?) AND LEAST(ABS(o.total-?),ABS(o.total+o.discount-?))<1.01 AND o.created_at BETWEEN ? - INTERVAL 5 DAY AND ? + INTERVAL 5 DAY ORDER BY ABS(TIMESTAMPDIFF(SECOND,o.created_at,?))", [$p['phone_n'], $p['ttn'], $p['ttn'], $p['total'], $p['total'], $p['created_at'], $p['created_at'], $p['created_at']]) as $t)
                if (!isset($used[$t['id']])) { $used[$t['id']] = 1; $o[] = $p + ['twin' => (int)$t['id'], 'twin_num' => (int)$t['num']]; break; }
        return $o;
    }
    static function merge(): array {
        Auth::need('delete'); $n = 0;
        foreach (self::dups() as $p) { Orders::delete((int)$p['id']); Db::update('orders', $p['twin'], ['prom_ref' => $p['ext_cab'] . ':' . $p['ext_id']] + ($p['ttn'] !== '' ? ['ttn' => $p['ttn'], 'ship' => 'np'] : [])); Orders::log($p['twin'], "Об’єднано з дублем №{$p['num']} із Prom"); $n++; }
        return ['n' => $n];
    }
    static function map(array $c, array $o): array {
        $items = [];
        foreach ($o['products'] ?? [] as $p) {
            $sku = s($p['sku'] ?? '', 80); $name = is_array($p['name'] ?? '') ? ($p['name']['uk'] ?? reset($p['name'])) : ($p['name'] ?? '');
            $x = $sku !== '' ? Db::one('SELECT id,cost,supplier_id FROM products WHERE sku_n=? AND active=1 LIMIT 1', [skuN($sku)]) : null;
            $items[] = ['name' => s($name) ?: 'Товар з Prom', 'sku' => $sku, 'qty' => n($p['quantity'] ?? 1) ?: 1, 'price' => self::sum($p['price'] ?? 0), 'product_id' => $x['id'] ?? null, 'supplier_id' => $x['supplier_id'] ?? null];
        }
        $dn = mb_strtolower((string)($o['delivery_option']['name'] ?? '')); $pn = mb_strtolower((string)($o['payment_option']['name'] ?? ''));
        $ship = str_contains($dn, 'укр') ? 'ukr' : (str_contains($dn, 'самов') ? 'pickup' : (str_contains($dn, 'нов') || $dn === '' ? 'np' : 'other'));
        $pay = str_contains($pn, 'пром') || str_contains($pn, 'prom') ? 'prom' : (str_contains($pn, 'наклад') || str_contains($pn, 'налож') || str_contains($pn, 'післяпл') ? 'cod' : (str_contains($pn, 'готів') ? 'cash' : (str_contains($pn, 'рахун') || str_contains($pn, 'карт') ? 'fop' : 'cod')));
        $adr = s($o['delivery_address'] ?? ''); $parts = preg_match('/^((?:[^,(]|\([^)]*\))+),\s*(.+)$/us', $adr, $pm) ? [trim($pm[1]), $pm[2]] : [$adr]; // кома в дужках місто не розриває
        $t = strtotime((string)($o['date_created'] ?? ''));
        return ['client' => ['name' => trim(($o['client_first_name'] ?? '') . ' ' . ($o['client_last_name'] ?? '')), 'phone' => $o['phone'] ?? ''], 'items' => $items, 'source' => $c['name'], 'ext_cab' => $c['id'], 'ext_id' => (string)$o['id'],
            'ship' => $ship, 'pay' => $pay, 'ship_city' => count($parts) === 2 ? $parts[0] : '', 'ship_wh' => $parts[1] ?? $adr, 'ship_wh_ref' => s($o['delivery_provider_data']['recipient_warehouse_id'] ?? '', 40), 'ttn' => s($o['delivery_provider_data']['declaration_number'] ?? '', 40),
            'client_note' => s($o['client_notes'] ?? '', 2000), 'note' => '', 'created_at' => $t ? date('Y-m-d H:i:s', $t) : now()];
    }
    static function sendTtn(int $id): void {
        if (Set::get('prom_ttn') !== '1') return;
        $o = Orders::row($id); if ($o['ttn'] === '' || !in_array($o['ship'], ['np', 'ukr'], true)) return;
        [$cab, $eid] = !empty($o['prom_ref']) ? explode(':', $o['prom_ref'], 2) : [$o['ext_cab'], $o['ext_id']];
        foreach (self::cabs() as $c) if ((string)$c['id'] === (string)$cab) try {
            try { $now = self::api($c, 'orders/' . (int)$eid)['order']['delivery_provider_data']['declaration_number'] ?? ''; } catch (UserError $e) { $now = ''; }
            if ((string)$now === $o['ttn']) return; // на Prom уже стоїть ця сама ТТН
            self::api($c, 'delivery/save_declaration_id', ['order_id' => (int)$eid, 'declaration_id' => $o['ttn'], 'delivery_type' => $o['ship'] === 'ukr' ? 'ukrposhta' : 'nova_poshta']);
            Orders::log($id, 'ТТН передано на Prom');
        } catch (UserError $e) { Orders::log($id, 'ТТН не передано на Prom: ' . $e->getMessage()); }
    }
}

final class TG {
    static function send(string $t, bool $strict = false): void {
        $k = Set::get('tg_token', ''); $c = Set::get('tg_chat', '');
        if (!$k || !$c) { if ($strict) throw new UserError('Вкажіть токен бота і чат'); return; }
        try {
            foreach (preg_split('/[\s,;]+/', (string)$c) as $id) { $r = httpJson((cfg('tg_url') ?: 'https://api.telegram.org') . "/bot$k/sendMessage", ['chat_id' => $id, 'text' => $t, 'disable_web_page_preview' => true], [], 10); if (empty($r['json']['ok'])) throw new UserError('Telegram: ' . ($r['json']['description'] ?? 'немає відповіді')); }
        } catch (UserError $e) { if ($strict) throw $e; logErr('telegram: ' . $e->getMessage()); }
    }
    static function file(string $path, string $cap): void {
        $k = Set::get('tg_token', ''); $ids = preg_split('/[\s,;]+/', (string)Set::get('tg_chat', ''), -1, PREG_SPLIT_NO_EMPTY); if (!$k || !$ids) throw new UserError('Спершу підключіть Telegram: вкажіть токен бота й чат');
        $c = curl_init((cfg('tg_url') ?: 'https://api.telegram.org') . "/bot$k/sendDocument"); // лише перший чат: це ваш особистий
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_POSTFIELDS => ['chat_id' => $ids[0], 'caption' => $cap, 'document' => new CURLFile($path, 'application/zip', basename($path))]]);
        $r = json_decode((string)curl_exec($c), true); if (empty($r['ok'])) throw new UserError('Telegram не прийняв файл: ' . s($r['description'] ?? 'немає відповіді', 150));
    }
    static function findChat(): array {
        Auth::need('settings'); $k = Set::get('tg_token', '');
        if (!$k) throw new UserError('Спершу збережіть токен бота');
        $o = [];
        foreach (httpJson((cfg('tg_url') ?: 'https://api.telegram.org') . "/bot$k/getUpdates", null, [], 10)['json']['result'] ?? [] as $u) if ($c = $u['message']['chat'] ?? null) $o[$c['id']] = ['id' => (string)$c['id'], 'name' => $c['title'] ?? trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''))];
        if (!$o) throw new UserError('Напишіть своєму боту будь-що в Telegram і натисніть ще раз');
        return array_values($o);
    }
    static function daily(): void {
        $f = Orders::focus(); $b = [];
        foreach (Db::all('SELECT s.name, COUNT(*) n FROM orders o JOIN statuses s ON s.id=o.status_id WHERE s.on_board=1 GROUP BY s.id,s.name,s.sort ORDER BY s.sort') as $r) $b[] = "{$r['name']}: {$r['n']}";
        $y = date('Y-m-d', time() - 86400); $p = ["$y 00:00:00", "$y 23:59:59"]; $n = Db::one('SELECT COUNT(*) n, COALESCE(SUM(total),0) s FROM orders WHERE legacy=0 AND created_at BETWEEN ? AND ?', $p); $x = [];
        $mv = fn(string $c) => (int)Db::val("SELECT COUNT(DISTINCT e.order_id) FROM events e WHERE e.kind='status' AND e.created_at BETWEEN ? AND ? AND e.text LIKE ?", [...$p, '%→ ' . Orders::byCode($c)['name'] . '%']);
        if ($n['n']) $x[] = "нових {$n['n']} на " . money($n['s']); if ($k = $mv('sent')) $x[] = "відправлено $k"; if ($k = $mv('done')) $x[] = "виконано $k"; if ($k = $mv('refused')) $x[] = "відмов $k";
        $late = Purchase::late(); $al = (int)($f['alert']['n'] ?? 0); $nt = (int)($f['nottn']['n'] ?? 0);
        if ($x) $b[] = "\nВчора: " . implode(', ', $x); if ($al) $b[] = "\n⚠️ Скасовано на Prom, ще відкриті: $al"; if ($late) $b[] = "\n⚠️ Відправлено без приходу: $late"; if ($nt) $b[] = "\n⚠️ У дорозі без ТТН: $nt";
        self::send("☀️ Доброго ранку! На сьогодні:\n" . ($b ? implode("\n", $b) : 'активних замовлень немає') . ($f['stuck']['n'] ? "\n\n⚠️ Довго лежать на відділенні: {$f['stuck']['n']}" : ''));
    }
    static function reminders(): void {
        foreach (Db::all("SELECT * FROM leads WHERE reminded=0 AND remind_at<=? AND status IN('new','work','think') LIMIT 20", [now()]) as $l) { Db::update('leads', $l['id'], ['reminded' => 1]); self::send("⏰ Нагадування: {$l['name']} {$l['phone']}\n{$l['text']}"); }
    }
}
