<?php
// Відправка: розпізнавання адреси з тексту, список на сьогодні, наліпки й реєстр одним натисканням.
final class Ship {
    private static function low(string $v): string { return trim(preg_replace('/\s+/u', ' ', str_replace(['’', '`', '‘', 'ʼ', '´'], "'", mb_strtolower($v)))); }
    /** «Чернівці НП11», «м. Лозова (Харківська обл., Лозівський р-н.), №2 (до 30 кг): вул…» → назва міста, підказки, номер, поштомат. */
    static function split(string $t): array {
        $t = trim(preg_replace('/\s+/u', ' ', $t)); $l = self::low($t); $l = preg_replace_callback('/\S*\p{Cyrillic}\S*/u', fn($m) => strtr($m[0], ['i' => 'і', 'o' => 'о', 'a' => 'а', 'e' => 'е', 'c' => 'с', 'p' => 'р', 'x' => 'х', 'y' => 'у']), $l); $l = preg_replace('/\b[\d\s]*кг\b/u', ' ', preg_replace('/\(\s*до\s*\d+\s*кг\s*\)/u', ' ', $l));
        $box = (bool)preg_match('/по[шч]?ш?томат|postomat/u', $l); $no = ''; $at = null; $len = 0;
        if (preg_match('/(?:(?:нова\s+пошта\s*,?\s*)?(?:відділенн?я|віділенн?я|відд?\.?|отделени[ея]|отд\.?|по[шч]?ш?томат|склад|н\.?\s?п\.?)(?:\s*["«]?нова пошта["»]?)?\s*(?:№|#|n|номер)?\s*|№\s*|#\s*)(\d{1,5})(?!\d)/u', $l, $m, PREG_OFFSET_CAPTURE)) { $no = $m[1][0]; $at = $m[0][1]; $len = strlen($m[0][0]); }
        elseif (preg_match('/(?<![\d\/])(\d{1,5})(?:\s*-?\s*(?:е|ше|те|ге|а)?\s*(?:відділенн?я|відд?\.?|отделени[ея]|нп|поштомат))/u', $l, $m, PREG_OFFSET_CAPTURE)) { $no = $m[1][0]; $at = $m[0][1]; $len = strlen($m[0][0]); }
        elseif (preg_match('/^([^\d:]{3,60}?)[\s,]+(\d{1,5})$/u', $l, $m, PREG_OFFSET_CAPTURE)) { $no = $m[2][0]; $at = $m[2][1]; $len = strlen($no); }
        $a = $at === null ? $l : substr($l, 0, $at); $z = $at === null ? '' : preg_replace('/:.*/us', '', substr($l, $at + $len));
        $hint = ''; $a = preg_replace_callback('/\(([^)]*)\)?/u', function ($m) use (&$hint) { $hint .= ' ' . $m[1]; return ' , '; }, $a);
        $a = preg_replace_callback('/[\p{L}\'-]+(?:ська|цька|ський|цький)\s+(?:обл|р-н|район)[\p{L}.]*/u', function ($m) use (&$hint) { $hint .= ' ' . $m[0]; return ' , '; }, $a);
        $clean = fn($x) => trim(preg_replace('/\b(?:нова пошта|доставка|відправка|адреса|місто|город|село|смт|пгт|м|г|с)\b\.?|["«».]/u', ' ', $x), " ,;:-\t");
        $seg = array_values(array_filter(array_map(fn($x) => trim(preg_replace('/\s+/u', ' ', $clean($x))), explode(',', $a)), fn($x) => $x !== ''));
        $reg = fn($x) => preg_match('/обл|р-н|район/u', $x); $city = ''; $alt = array_values(array_filter($seg, fn($x) => !$reg($x) && !preg_match('/\d|вул|просп|бульв|пров/u', $x))); foreach ($seg as $x) if ($city === '' && !$reg($x) && !preg_match('/\d/u', $x)) $city = $x; else $hint .= " $x";
        if ($city === '') { $zs = array_values(array_filter(array_map($clean, explode(',', preg_replace('/\([^)]*\)/u', ' ', $z))), fn($x) => $x !== '' && !preg_match('/\d|вул|просп|бульв|пров/u', $x))); $city = $zs[0] ?? ''; $hint .= ' ' . implode(' ', array_slice($zs, 1)); } else $hint .= " $z";
        return ['city' => trim($city), 'hint' => trim(preg_replace('/\s+/u', ' ', $hint)), 'alt' => array_slice($alt, 1, 2), 'no' => $no === '' ? '' : (string)(int)$no, 'box' => $box];
    }
    /** Текст → місто й відділення з довідника Нової Пошти. sure=false, коли варіантів кілька й потрібна людина. */
    static function parse(string $text, string $whRef = ''): array {
        $none = ['city' => '', 'city_ref' => '', 'wh' => '', 'wh_ref' => '', 'postomat' => false, 'sure' => false, 'why' => ''];
        if (preg_match('/^[a-f0-9-]{36}$/i', $whRef)) foreach (NP::call('Address', 'getWarehouses', ['Ref' => $whRef, 'Limit' => '1', 'Page' => '1']) as $w) if (($w['Ref'] ?? '') === $whRef && !empty($w['CityRef'])) return ['city' => self::cityName($w), 'city_ref' => $w['CityRef'], 'wh' => $w['Description'], 'wh_ref' => $whRef, 'postomat' => ($w['CategoryOfWarehouse'] ?? '') === 'Postomat', 'sure' => true, 'why' => ''];
        $p = self::split($text); if (preg_match('/самов/ui', $text)) return ['why' => 'Схоже на самовивіз'] + $none;
        if (mb_strlen($p['city']) < 2) return ['why' => 'Не бачу міста'] + $none;
        $words = explode(' ', $p['city']); $try = array_unique(array_filter([$p['city'], count($words) > 2 ? $words[0] . ' ' . $words[1] : '', count($words) > 1 ? $words[0] : '', count($words) > 2 ? implode(' ', array_slice($words, -2)) : '', count($words) > 1 ? end($words) : '', ...array_reverse($p['alt'])]));
        $hit = []; $q = ''; foreach ($try as $q) {
            foreach (NP::call('Address', 'searchSettlements', ['CityName' => $q, 'Limit' => '50', 'Page' => '1'])[0]['Addresses'] ?? [] as $x) if (!empty($x['DeliveryCity'])) { $nm = self::low($x['MainDescription'] ?? preg_replace('/^(?:м|с|смт|с-ще|сел)\.?\s+/u', '', explode(',', $x['Present'])[0])); if ($nm === $q) $hit[] = $x; }
            if ($hit) break;
        }
        if (!$hit) return ['why' => "Немає міста «{$p['city']}» у довіднику"] + $none;
        $hint = array_filter(preg_split('/[^\p{L}\'-]+/u', $p['hint'] . ' ' . str_replace($q, ' ', $p['city'])), fn($w) => mb_strlen($w) > 3 && !preg_match('/^(?:обл|район|нова|пошта)/u', $w));
        $score = function ($x) use ($hint) { $s = 0; $t = self::low(($x['Area'] ?? '') . ' ' . ($x['Region'] ?? '') . ' ' . $x['Present']); foreach ($hint as $w) if (str_contains($t, mb_substr($w, 0, max(4, mb_strlen($w) - 3)))) $s += 10; return $s + (preg_match('/^м\./u', $x['Present']) ? 2 : 0) + (preg_match('/р-н/u', $x['Present']) ? 0 : 3); };
        usort($hit, fn($a, $b) => $score($b) <=> $score($a)); $c = $hit[0]; $sure = count($hit) === 1 || $score($c) > $score($hit[1]);
        $r = ['city' => $c['Present'], 'city_ref' => $c['DeliveryCity'], 'sure' => $sure, 'why' => $sure ? '' : 'Таких міст кілька, перевірте область'] + $none;
        if ($p['no'] === '') return ['sure' => false, 'why' => 'Не бачу номера відділення'] + $r;
        $num = fn($w) => (string)(int)($w['Number'] ?? (preg_match('/№\s*(\d+)/u', $w['Description'] ?? '', $m) ? $m[1] : 0)); $W = [];
        foreach ([['WarehouseId' => $p['no']], ['FindByString' => $p['no']]] as $f) { $W = array_values(array_filter(NP::call('Address', 'getWarehouses', ['CityRef' => $r['city_ref'], 'Limit' => '200', 'Page' => '1'] + $f), fn($w) => $num($w) === $p['no'])); if ($W) break; }
        if (!$W) return ['sure' => false, 'why' => "У місті немає відділення №{$p['no']}"] + $r;
        $isB = fn($w) => ($w['CategoryOfWarehouse'] ?? '') === 'Postomat'; usort($W, fn($a, $b) => ($isB($b) === $p['box']) <=> ($isB($a) === $p['box']));
        return ['wh' => $W[0]['Description'], 'wh_ref' => $W[0]['Ref'], 'postomat' => $isB($W[0])] + $r;
    }
    private static function cityName(array $w): string {
        $n = trim(preg_replace('/\s*\(.*/u', '', (string)($w['CityDescription'] ?? ''))); $t = ['м' => 'м.', 'с' => 'с.'][mb_substr((string)($w['SettlementTypeDescription'] ?? ''), 0, 1)] ?? '';
        return trim("$t $n") . (!empty($w['SettlementAreaDescription']) ? ', ' . preg_replace('/\s*(область|обл\.?)$/u', '', $w['SettlementAreaDescription']) . ' обл.' : '');
    }
    /** Розпізнає адресу замовлення й зберігає, лише коли впевнена. */
    static function resolve(int $id): array {
        $o = Orders::row($id); if ($o['ship'] !== 'np' || $o['ttn'] !== '') return ['sure' => true, 'why' => ''];
        if ($o['ship_city_ref'] !== '' && $o['ship_wh_ref'] !== '') return ['sure' => true, 'city' => $o['ship_city'], 'wh' => $o['ship_wh'], 'why' => ''];
        $r = self::parse(trim($o['ship_city'] . ', ' . $o['ship_wh'], ' ,'), $o['ship_wh_ref']);
        if ($r['sure']) { Db::update('orders', $id, ['ship_city' => s($r['city'], 190), 'ship_city_ref' => $r['city_ref'], 'ship_wh' => s($r['wh']), 'ship_wh_ref' => $r['wh_ref'], 'ver' => $o['ver'] + 1]); $was = trim($o['ship_city'] . ', ' . $o['ship_wh'], ' ,'); if ($was !== $r['city'] . ', ' . $r['wh']) Orders::log($id, "Адресу «{$was}» знайдено в довіднику Нової Пошти"); }
        return $r;
    }
    static function list(): array {
        $c = "o.id,o.num,o.status_id,o.ship,o.ship_city,o.ship_city_ref,o.ship_wh,o.ship_wh_ref,o.ttn,o.ttn_ref,o.np_reg,o.track_text,o.pay,o.total,o.paid,o.note,o.client_note,o.created_at,o.legacy,c.name client,c.phone,c.flag";
        $q = fn(string $w, string $s) => Db::all("SELECT $c FROM orders o JOIN statuses s ON s.id=o.status_id LEFT JOIN contacts c ON c.id=o.client_id WHERE $w ORDER BY $s LIMIT 300");
        $P = $q("s.code='pack' AND NOT (" . Orders::OLD . ')', 'o.num'); $B = $q("s.code='returning'", 'o.status_at DESC'); $it = [];
        if ($ids = array_column(array_merge($P, $B), 'id')) foreach (Db::all('SELECT i.order_id,i.name,i.sku,i.qty-i.ret qty,p.place,p.pack FROM order_items i LEFT JOIN products p ON p.id=i.product_id WHERE i.order_id IN(' . Db::in($ids) . ') AND i.qty>i.ret ORDER BY i.sort,i.id', $ids) as $i) $it[$i['order_id']][] = $i;
        foreach ([&$P, &$B] as &$L) foreach ($L as &$o) { $o['items'] = $it[$o['id']] ?? []; $o['box'] = count($o['items']) === 1 && $o['items'][0]['qty'] == 1 ? self::unbox((string)($o['items'][0]['pack'] ?? '')) : null; } unset($L, $o);
        return ['pack' => $P, 'back' => $B];
    }
    static function unbox(string $v): ?array { $x = array_map('floatval', explode(';', $v)); return count($x) === 4 && $x[0] > 0 ? ['weight' => $x[0], 'len' => $x[1], 'wid' => $x[2], 'hei' => $x[3]] : null; }
    /** Вага й розміри товару запам'ятовуються після першої відправки, далі підставляються самі. */
    static function learn(int $order, array $box): void {
        $L = Db::all('SELECT product_id,qty FROM order_items WHERE order_id=? AND qty>ret', [$order]);
        if (count($L) === 1 && $L[0]['product_id'] && $L[0]['qty'] == 1) Db::update('products', (int)$L[0]['product_id'], ['pack' => implode(';', $box)]);
    }
    /** Реєстр приймання-передачі: кур'єр або відділення сканує один штрихкод замість усіх посилок. */
    static function registry(array $d): array {
        $ids = array_slice(array_map('intval', (array)($d['ids'] ?? [])), 0, 300); if (!$ids) throw new UserError('Немає посилок для реєстру');
        $L = Db::all("SELECT id,num,ttn,ttn_ref FROM orders WHERE id IN(" . Db::in($ids) . ") AND ttn_ref<>'' AND np_reg=''", $ids);
        if (!$L) throw new UserError('У реєстр додаються лише ТТН, створені в CRM, і кожна один раз');
        $r = NP::call('ScanSheet', 'insertDocuments', ['DocumentRefs' => array_column($L, 'ttn_ref')])[0] ?? []; $ref = (string)($r['Ref'] ?? ''); $no = (string)($r['Number'] ?? '');
        if ($ref === '') throw new UserError('Нова Пошта не створила реєстр' . (!empty($r['Errors']) ? ': ' . s(json_encode($r['Errors'], JSON_UNESCAPED_UNICODE), 200) : ''));
        $bad = []; $er = (array)($r['Errors'] ?? []); array_walk_recursive($er, function ($v) use (&$bad) { $bad[] = (string)$v; });
        foreach ($L as $o) if (!in_array($o['ttn_ref'], $bad, true)) { Db::update('orders', (int)$o['id'], ['np_reg' => "$ref|$no"]); Orders::log((int)$o['id'], "Додано в реєстр Нової Пошти №$no"); }
        return ['ref' => $ref, 'no' => $no, 'n' => count($L)];
    }
    static function pdf(string $path, string $name, string $err): void {
        $k = (string)Set::get('np_key', ''); if ($k === '') throw new UserError('Додайте ключ Нової Пошти в налаштуваннях');
        $c = curl_init((cfg('np_pdf') ?: 'https://my.novaposhta.ua') . $path . '/type/pdf/apiKey/' . rawurlencode($k));
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 60]); $r = (string)curl_exec($c);
        if (!str_starts_with($r, '%PDF')) throw new UserError($err);
        header('Content-Type: application/pdf'); header("Content-Disposition: inline; filename=\"$name.pdf\""); echo $r; exit;
    }
    static function labels(string $ids): void {
        $ids = array_slice(array_filter(array_map('intval', explode(',', $ids))), 0, 100); $T = $ids ? Db::col("SELECT ttn FROM orders WHERE ship='np' AND ttn<>'' AND id IN(" . Db::in($ids) . ') ORDER BY num', $ids) : [];
        if (!$T) throw new UserError('Немає ТТН для друку');
        self::pdf('/orders/printMarking100x100/' . implode('/', array_map(fn($t) => 'orders[]/' . rawurlencode($t), $T)), count($T) === 1 ? "ttn-{$T[0]}" : 'nalipky-' . date('Y-m-d'), 'Нова Пошта не віддала наліпки. Роздрукуйте їх у кабінеті.');
    }
    static function sheet(string $ref): void { if (!preg_match('/^[\w-]{3,40}$/', $ref)) throw new UserError('Реєстр не знайдено'); self::pdf("/scanSheet/printScanSheet/refs[]/$ref", 'reiestr', 'Нова Пошта не віддала реєстр. Його можна надрукувати в кабінеті, розділ «Реєстри».'); }
}
