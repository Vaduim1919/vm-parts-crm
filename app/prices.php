<?php
// Прайси постачальників: файлом або за посиланням. Ціна й наявність видно в замовленні за артикулом.
final class Prices {
    const MAX = 250000;
    const F = ['sku' => ['Артикул', '^артик|артик|^sku|vendor.?code|^код|^code|номер|каталож'], 'name' => ['Назва', '^назва|наимен|^name|найменув|товар|опис'], 'price' => ['Ціна закупки, ₴', 'закуп|опт|ваша|^ціна|^цена|price|ціна|цена|варт'], 'qty' => ['Наявність', 'залиш|остат|наявн|налич|кільк|колич|к-сть|qty|stock|склад']];
    private static function need(): void { Auth::need('stock'); Auth::need('profit'); }
    private static function path(string $id): string { $p = dataDir('tmp') . "/$id"; if (!preg_match('/^[a-f0-9]{24}$/', $id) || !is_file($p)) throw new UserError('Завантажте файл ще раз'); return $p; }
    static function isXml(string $p): bool { return (bool)preg_match('/^(\xEF\xBB\xBF)?\s*<(\?xml|yml_catalog|shop|price|rss|!DOCTYPE)/i', (string)file_get_contents($p, false, null, 0, 300)); }
    static function upload(array $f): array {
        self::need(); if (($f['error'] ?? 1) !== 0) throw new UserError('Файл не завантажився. Можливо, він більший за дозволений хостингом розмір (' . ini_get('upload_max_filesize') . ').');
        foreach (glob(dataDir('tmp') . '/*') ?: [] as $x) if (filemtime($x) < time() - 86400) @unlink($x);
        $id = bin2hex(random_bytes(12)); if (!move_uploaded_file($f['tmp_name'], dataDir('tmp') . "/$id")) throw new UserError('Не вдалося зберегти файл'); return self::look($id);
    }
    /** Перші рядки й підібрані колонки. XML читається сам, колонок не потребує. */
    private static function look(string $id): array {
        $p = self::path($id); if (self::isXml($p)) { $r = []; foreach (self::xml($p) as $x) { $r[] = $x; if (count($r) > 4) break; } if (!$r) throw new UserError('У файлі немає товарів з артикулом і ціною'); return ['id' => $id, 'xml' => true, 'sample' => $r]; }
        $rows = Sheet::read($p, '', 40); if (count($rows) < 2) throw new UserError('У файлі немає рядків з даними');
        $h = 0; $best = 0; foreach (array_slice($rows, 0, 25) as $i => $r) { $c = 0; foreach (self::F as [, $re]) foreach ($r as $v) if ($v !== '' && mb_strlen($v) < 60 && preg_match("~$re~iu", $v)) { $c++; break; } if ($c > $best) { $best = $c; $h = $i; } }
        $map = []; $used = []; foreach (self::F as $k => [, $re]) foreach (explode('|', $re) as $part) foreach ($rows[$h] as $i => $v) if (!isset($map[$k]) && !isset($used[$i]) && $v !== '' && preg_match("~$part~iu", $v)) { $map[$k] = $i; $used[$i] = 1; }
        return ['id' => $id, 'xml' => false, 'head' => $rows[$h], 'skip' => $h + 1, 'sample' => array_slice($rows, $h + 1, 5), 'map' => (object)$map, 'fields' => array_map(fn($x) => $x[0], self::F)];
    }
    /** XML/YML, як для Prom, Rozetka чи Google: товар за товаром, тому великий файл не займає пам'ять. */
    private static function xml(string $p): Generator {
        $r = new XMLReader(); if (!@$r->open($p, null, LIBXML_NONET | LIBXML_PARSEHUGE | LIBXML_NOERROR | LIBXML_NOWARNING)) throw new UserError('Файл XML не читається');
        while (@$r->read()) {
            if ($r->nodeType === XMLReader::DOC_TYPE && !preg_match('/^yml_catalog$/i', $r->name)) throw new UserError('Такий XML не підтримується');
            if ($r->nodeType !== XMLReader::ELEMENT || !in_array(strtolower($r->localName), ['offer', 'item', 'product'], true)) continue;
            $av = (string)$r->getAttribute('available'); $x = @simplexml_load_string((string)$r->readOuterXml(), null, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NOCDATA); if (!$x) continue;
            $v = []; foreach ($x->children() as $k => $c) { $k = strtolower($k); if (!isset($v[$k]) && trim((string)$c) !== '') $v[$k] = trim((string)$c); } foreach ($x->children('g', true) as $k => $c) { $k = strtolower($k); if (!isset($v[$k])) $v[$k] = trim((string)$c); }
            $f = function (string ...$k) use ($v) { foreach ($k as $i) if (isset($v[$i])) return $v[$i]; return ''; };
            $sku = $f('vendorcode', 'vendor_code', 'article', 'sku', 'mpn', 'code', 'model'); $pr = $f('opt_price', 'wholesale_price', 'purchase_price', 'price', 'priceuah', 'price_uah'); if ($sku === '' || $pr === '') continue;
            yield ['sku' => $sku, 'name' => $f('name_ua', 'name_uk', 'name', 'title'), 'price' => $pr, 'qty' => $f('quantity_in_stock', 'stock_quantity', 'quantity', 'stock') ?: ($av !== '' ? $av : $f('available', 'availability'))];
        }
    }
    /** Наявність словами чи числом → [є/немає/невідомо, текст]. */
    static function has(string $q): array {
        $l = mb_strtolower(trim($q)); if ($l === '') return [null, '']; if (is_numeric(str_replace(',', '.', $l))) { $x = (float)str_replace(',', '.', $l); return [$x > 0 ? 1 : 0, $x > 0 ? rtrim(rtrim(number_format($x, 2, ',', ''), '0'), ',') . ' шт' : '']; }
        if (preg_match('/^(false|no|-|–|ні|нет|нема|немає|відсут|отсут|out|закінч|під замовл|под заказ)/u', $l)) return [0, preg_match('/замовл|заказ/u', $l) ? 'під замовлення' : '']; if (preg_match('/^(true|yes|\+|є|есть|так|да|in.?stock|в наявн|в налич|на складі)/u', $l)) return [1, '']; return [preg_match('/\d/', $l) ? 1 : null, s($q, 20)];
    }
    /** Записує прайс: старі рядки постачальника замінюються повністю, усе або нічого. */
    private static function load(int $sup, string $p, array $src): int {
        @set_time_limit(600); @ini_set('memory_limit', '512M'); $rate = (float)$src['rate'] > 0 ? (float)$src['rate'] : 1.0; $map = json_decode((string)$src['map'], true) ?: [];
        $it = self::isXml($p) ? self::xml($p) : (function () use ($p, $map, $src) { foreach (array_slice(Sheet::read($p, ''), (int)$src['skip']) as $r) { $o = []; foreach (self::F as $k => $_) $o[$k] = isset($map[$k]) ? trim((string)($r[$map[$k]] ?? '')) : ''; yield $o; } })();
        return Db::tx(function () use ($it, $sup, $rate) {
            Db::run('DELETE FROM prices WHERE supplier_id=?', [$sup]); $n = 0; $b = []; $seen = [];
            $put = function () use (&$b) { if ($b) Db::run('INSERT INTO prices (supplier_id,sku_n,sku,name,price,has,avail) VALUES ' . implode(',', array_fill(0, count($b) / 7, '(?,?,?,?,?,?,?)')), $b); $b = []; };
            foreach ($it as $x) {
                $k = skuN($x['sku']); $pr = round(Prom::sum($x['price']) * $rate, 2); if (mb_strlen($k) < 2 || $pr <= 0 || $pr > 9999999 || isset($seen[$k])) continue; $seen[$k] = 1; [$h, $q] = self::has((string)$x['qty']);
                array_push($b, $sup, $k, s($x['sku'], 80), s($x['name'] ?: $x['sku']), $pr, $h, $q); if (++$n >= self::MAX) break; if (count($b) >= 3500) $put();
            }
            $put(); if (!$n) throw new UserError('Не знайшов жодного товару з артикулом і ціною. Перевірте колонки.'); return $n;
        });
    }
    static function save(array $d): array {
        self::need(); $sup = (int)($d['supplier_id'] ?? 0); Db::val('SELECT 1 FROM contacts WHERE id=? AND is_supplier=1', [$sup]) ?? throw new UserError('Виберіть постачальника');
        $p = self::path((string)($d['id'] ?? '')); $xml = self::isXml($p); $map = array_map('intval', array_filter(array_intersect_key((array)($d['map'] ?? []), self::F), fn($v) => $v !== '' && $v !== null));
        if (!$xml && (!isset($map['sku']) || !isset($map['price']))) throw new UserError('Вкажіть колонки «Артикул» і «Ціна»'); $url = trim((string)($d['url'] ?? '')); if ($url !== '' && Auth::$u['role'] !== 'owner') throw new UserError('Посилання на прайс додає лише власник');
        $r = n($d['rate'] ?? 1); if ($r <= 0 || $r > 1000) throw new UserError('Множник ціни має бути більшим за нуль'); $s = ['url' => s($url, 500), 'map' => json_encode($map), 'skip' => max(0, (int)($d['skip'] ?? 0)), 'rate' => $r];
        $n = self::load($sup, $p, $s); Db::run('REPLACE INTO price_src (supplier_id,url,map,skip,rate,n,err,updated_at) VALUES (?,?,?,?,?,?,?,?)', [$sup, $s['url'], $s['map'], $s['skip'], $r, $n, '', now()]); @unlink($p); return ['n' => $n];
    }
    /** Завантажує прайс за посиланням. Внутрішні адреси сервера закриті, навіть через переадресацію. */
    private static function fetch(string $url): string {
        for ($i = 0; $i < 4; $i++) {
            $u = parse_url($url); $h = (string)($u['host'] ?? ''); if (!in_array($u['scheme'] ?? '', ['http', 'https'], true) || $h === '' || isset($u['user'])) throw new UserError('Посилання має починатися з https://'); $port = $u['port'] ?? ($u['scheme'] === 'https' ? 443 : 80);
            $ip = filter_var(trim($h, '[]'), FILTER_VALIDATE_IP) ? trim($h, '[]') : gethostbyname($h); if (!cfg('price_local') && (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) || !in_array($port, [80, 443, 8080, 8443], true))) throw new UserError('Адреса прайсу недоступна');
            $id = bin2hex(random_bytes(12)); $p = dataDir('tmp') . "/$id"; $f = fopen($p, 'w'); $c = curl_init($url);
            curl_setopt_array($c, [CURLOPT_FILE => $f, CURLOPT_TIMEOUT => 240, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_ENCODING => '', CURLOPT_RESOLVE => ["$h:$port:$ip"], CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'VMPartsCRM', CURLOPT_NOPROGRESS => false, CURLOPT_XFERINFOFUNCTION => fn($a, $b, $got) => $got > 120 * 1048576 ? 1 : 0]);
            $ok = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE); $to = (string)curl_getinfo($c, CURLINFO_REDIRECT_URL); fclose($f);
            if ($code >= 300 && $code < 400 && $to !== '') { @unlink($p); $url = $to; continue; } if (!$ok || $code !== 200 || !filesize($p)) { @unlink($p); throw new UserError($code ? "Сайт постачальника відповів помилкою $code" : 'Прайс не завантажився'); } return $id;
        }
        throw new UserError('Забагато переадресацій');
    }
    static function url(array $d): array { self::need(); if (Auth::$u['role'] !== 'owner') throw new UserError('Посилання на прайс додає лише власник'); @set_time_limit(300); return self::look(self::fetch(trim((string)($d['url'] ?? '')))); }
    private static function renew(array $s): int {
        try { $id = self::fetch($s['url']); $p = self::path($id); try { $n = self::load((int)$s['supplier_id'], $p, $s); } finally { @unlink($p); } Db::run("UPDATE price_src SET n=?,err='',updated_at=? WHERE supplier_id=?", [$n, now(), $s['supplier_id']]); return $n; }
        catch (Throwable $e) { if (!$e instanceof UserError) logErr('price ' . $e); Db::run('UPDATE price_src SET err=? WHERE supplier_id=?', [$e instanceof UserError ? s($e->getMessage(), 200) : 'Внутрішня помилка', $s['supplier_id']]); throw $e; }
    }
    static function refresh(int $sup): array { self::need(); return ['n' => self::renew(Db::one("SELECT * FROM price_src WHERE supplier_id=? AND url<>''", [$sup]) ?? throw new UserError('Для цього прайсу немає посилання, завантажте новий файл'))]; }
    static function auto(): void {
        foreach (Db::all("SELECT s.*,c.name FROM price_src s JOIN contacts c ON c.id=s.supplier_id WHERE s.url<>''") as $s) try { self::renew($s); } catch (Throwable $e) { if ($s['err'] === '') TG::send("⚠️ Прайс «{$s['name']}» не оновився: " . ($e instanceof UserError ? rtrim($e->getMessage(), '.') : 'внутрішня помилка') . '. У CRM лишилися попередні ціни.'); }
    }
    static function drop(int $sup): array { self::need(); Db::tx(function () use ($sup) { Db::run('DELETE FROM prices WHERE supplier_id=?', [$sup]); Db::run('DELETE FROM price_src WHERE supplier_id=?', [$sup]); }); return ['ok' => true]; }
    static function list(array $d): array {
        self::need(); $o = ['src' => Db::all('SELECT s.supplier_id,s.url,s.rate,s.n,s.err,s.updated_at,c.name FROM price_src s JOIN contacts c ON c.id=s.supplier_id ORDER BY c.name'), 'rows' => []];
        if (mb_strlen($q = s($d['q'] ?? '', 80)) > 1) $o['rows'] = self::search($q, 60); return $o;
    }
    private static function search(string $q, int $n): array {
        $k = skuN($q); $w = []; $p = []; foreach (array_slice(preg_split('/\s+/u', $q), 0, 6) as $t) { $w[] = 'p.name LIKE ?'; $p[] = like($t); } $x = '(' . implode(' AND ', $w) . ')'; if (mb_strlen($k) > 2) { $x .= ' OR p.sku_n LIKE ?'; $p[] = addcslashes($k, '%_\\') . '%'; }
        return Db::all("SELECT p.supplier_id,p.sku,p.name,p.price,p.has,p.avail,c.name supplier,s.updated_at at FROM prices p JOIN contacts c ON c.id=p.supplier_id JOIN price_src s ON s.supplier_id=p.supplier_id WHERE $x ORDER BY p.sku_n=? DESC, p.has=1 DESC, p.price LIMIT $n", [...$p, $k]);
    }
    /** Пропозиції за артикулами замовлення: спершу те, що є, далі дешевше. */
    static function find(array $d): array {
        if (!Auth::can('profit')) return ['map' => (object)[]]; $k = array_values(array_unique(array_filter(array_map(fn($x) => is_scalar($x) ? skuN($x) : '', array_slice((array)($d['skus'] ?? []), 0, 60)), fn($x) => mb_strlen($x) > 2))); if (!$k) return ['map' => (object)[]]; $o = [];
        foreach (Db::all('SELECT p.sku_n,p.supplier_id,p.price,p.has,p.avail,c.name supplier,s.updated_at at FROM prices p JOIN contacts c ON c.id=p.supplier_id JOIN price_src s ON s.supplier_id=p.supplier_id WHERE p.sku_n IN(' . Db::in($k) . ') ORDER BY p.has<=>0,p.price', $k) as $r) $o[$r['sku_n']][] = $r;
        $m = []; foreach ((array)$d['skus'] as $x) if (is_scalar($x) && isset($o[skuN($x)])) $m[(string)$x] = array_slice($o[skuN($x)], 0, 6); return ['map' => (object)$m];
    }
    /** Товари з прайсів, яких немає в довіднику: для пошуку в замовленні. */
    static function extra(string $q, array $have): array {
        if (!Auth::can('profit') || mb_strlen($q) < 3) return []; $h = array_flip(array_filter(array_map(fn($r) => skuN($r['sku']), $have))); $o = [];
        foreach (self::search($q, 20) as $r) { $k = skuN($r['sku']); if (isset($h[$k])) continue; $h[$k] = 1; $o[] = ['px' => 1, 'sku' => $r['sku'], 'name' => $r['name'], 'cost' => $r['price'], 'supplier_id' => $r['supplier_id'], 'supplier' => $r['supplier'], 'has' => $r['has'], 'avail' => $r['avail']]; if (count($o) >= 6) break; }
        return $o;
    }
}
