<?php
declare(strict_types=1);
try { require __DIR__ . '/app/boot.php'; } catch (Throwable $e) { if (function_exists('logErr')) logErr((string)$e); http_response_code(503); header('Content-Type: application/json; charset=utf-8'); exit('{"error":"CRM оновлюється або немає зв’язку з базою. Спробуйте за хвилину."}'); }
header('Cache-Control: no-store');
function out($d, int $c = 200): never { http_response_code($c); header('Content-Type: application/json; charset=utf-8'); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION); exit; }
function csv(string $name, array $head, iterable $rows): never {
    header('Content-Type: text/csv; charset=utf-8'); header("Content-Disposition: attachment; filename=\"$name-" . date('Y-m-d') . '.csv"');
    $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF"); fputcsv($o, $head, ';', '"', '');
    foreach ($rows as $r) fputcsv($o, array_map(fn($v) => is_float($v) ? str_replace('.', ',', (string)$v) : (is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'$v" : $v), $r), ';', '"', '');
    exit;
}
try {
    $a = (string)($_GET['a'] ?? '');
    Auth::start();
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $multi = str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'multipart/');
    $d = $multi ? $_POST : ($post ? (json_decode(file_get_contents('php://input'), true) ?: []) : $_GET);
    Sec::headers();
    if ($a === 'login') { if (!$post || ($_SERVER['HTTP_X_CRM'] ?? '') !== '1') throw new UserError('Невірний запит'); out(Auth::login($d)); }
    if (!Auth::user()) out(['error' => 'Увійдіть', 'auth' => true], 401);
    $get = ['export', 'file', 'label', 'registry', 'backup.get', 'check'];
    if (!in_array($a, $get, true)) {
        if (!$post) out(['error' => 'Невірний запит'], 405);
        if ($a !== 'boot' && !hash_equals($_SESSION['csrf'] ?? '', $_SERVER['HTTP_X_CRM'] ?? '')) out(['error' => 'Сторінка застаріла, оновіть її'], 403);
        if ($a === 'boot' && ($_SERVER['HTTP_X_CRM'] ?? '') === '') out(['error' => 'Невірний запит'], 400);
    }
    if ($a !== 'logout') session_write_close();
    if (isset($d['f']) && is_string($d['f'])) $d += json_decode($d['f'], true) ?: []; // фільтри в посиланні на експорт
    $id = (int)($d['id'] ?? 0);
    $P = fn(string $p, callable $f) => function () use ($p, $f) { Auth::need($p); return $f(); };
    $R = [
        'boot' => fn() => ['csrf' => $_SESSION['csrf'], 'me' => ['id' => Auth::id(), 'name' => Auth::$u['name'], 'role' => Auth::$u['role'], 'totp' => Auth::$u['totp'] !== '', 'perms' => Auth::$u['perms']], 'statuses' => array_values(Orders::statuses()), 'accounts' => Money::accounts(), 'users' => Db::all('SELECT id,name FROM users WHERE active=1 ORDER BY id'), 'people' => Db::all('SELECT id,name,active FROM users ORDER BY active DESC,id'), 'srcs' => Db::col("SELECT source FROM orders WHERE source<>'' GROUP BY source ORDER BY COUNT(*) DESC LIMIT 40"), 'update' => Auth::$u['role'] === 'owner' && Update::info()['new'],
            'suppliers' => Db::all('SELECT id,name FROM contacts WHERE is_supplier=1 ORDER BY name'), 'sources' => Set::get('sources') ?: ['Prom', 'OLX', 'Сайт', 'Instagram', 'TikTok', 'Телефон', 'Магазин'], 'ship' => Orders::SHIP, 'pay' => Orders::PAY, 'cats' => Set::get('expense_cats') ?: Money::OUT, 'perms' => Auth::PERMS, 'lead_st' => Leads::ST,
            'np' => (bool)Set::get('np_key'), 'nv' => NvPay::on(), 'cb' => Fisc::on(), 'npd' => ['payer' => Set::get('np_payer', 'Recipient'), 'descr' => Set::get('np_descr', 'Автозапчастини'), 'weight' => Set::get('np_weight', '1')], 'prom' => count(Prom::cabs()), 'stuck' => (int)Set::get('stuck_days', 3), 'company' => Set::get('company', 'VM Parts'), 'late' => Auth::can('stock') ? Purchase::late() : 0, 'due' => (int)Db::val("SELECT COUNT(*) FROM leads WHERE status IN('new','work','think') AND remind_at<=?", [now()]), 'cron' => Set::get('cron_last', ''), 'todo' => Tasks::due(), 'msgs' => Msg::all(), 'markup' => Set::get('markup') ?: [], 'reasons' => Set::get('ret_reasons') ?: ['Не підійшло до авто', 'Брак', 'Помилка в замовленні', 'Передумав', 'Не забрав посилку', 'Інше'], 'req' => Set::get('company_req', '')],
        'find' => fn() => Find::all((string)($d['q'] ?? '')), 'tasks.list' => fn() => Tasks::list($d), 'tasks.save' => fn() => Tasks::save($d), 'tasks.delete' => fn() => Tasks::delete($id), 'orders.return' => fn() => Returns::client($d), 'receipts.return' => fn() => Returns::supplier($d), 'products.writeoff' => fn() => Returns::writeoff($d),
        'counts.list' => fn() => Counts::list(), 'counts.start' => fn() => Counts::start($d), 'counts.get' => fn() => Counts::get($id), 'counts.set' => fn() => Counts::set($d), 'counts.scan' => fn() => Counts::scan($d), 'counts.close' => fn() => Counts::close($d), 'counts.cancel' => fn() => Counts::cancel($id),
        'reports.flow' => fn() => More::flow($d), 'reports.returns' => fn() => More::returns($d), 'reports.stock' => fn() => More::stock($d), 'debts' => fn() => More::debts(), 'contacts.ledger' => fn() => More::ledger($d), 'recon' => fn() => More::recon(), 'recon.save' => fn() => More::reconSave($d), 'prom.merge' => fn() => Prom::merge(), 'reports.audit' => fn() => More::audit(), 'money.edit' => fn() => More::moneyEdit($d), 'receipts.edit' => fn() => More::receiptEdit($d), 'products.match' => fn() => More::match($d),
        'cars.save' => fn() => More::carSave($d), 'cars.delete' => fn() => More::carDelete($id), 'notes.save' => fn() => More::note($d), 'notes.delete' => fn() => More::noteDelete($id),
        'payroll' => fn() => Payroll::month($d), 'payroll.pay' => fn() => Payroll::pay($d), 'payroll.rate' => fn() => Payroll::rate($d),
        'orders.link' => fn() => Orders::link($id, !empty($d['off'])), 'orders.msg' => fn() => Msg::sent($id, $d),
        'logout' => function () { Sec::closed(); $_SESSION = []; session_destroy(); return ['ok' => true]; },
        'orders.board' => fn() => Orders::board($d), 'orders.list' => fn() => Orders::list(array_diff_key($d, ['all' => 1])), 'orders.get' => fn() => Orders::get($id), 'orders.save' => fn() => Orders::save(array_diff_key($d, ['ext_id' => 1, 'ext_cab' => 1])),
        'orders.status' => fn() => [Orders::setStatus($id, (int)($d['status_id'] ?? 0)), 'id' => $id], 'orders.next' => fn() => Orders::next($d), 'orders.pay' => fn() => Orders::pay($d), 'orders.unpay' => fn() => Orders::unpay($d), 'orders.delete' => fn() => Orders::delete($id),
        'orders.bulk' => fn() => Orders::bulk($d), 'orders.comment' => function () use ($id, $d) { Orders::row($id); if (($t = s($d['text'] ?? '', 3000)) === '') throw new UserError('Напишіть коментар'); Orders::log($id, $t, 'comment'); return ['id' => $id]; },
        'orders.alert' => function () use ($id) { Db::update('orders', $id, ['alert' => '']); return ['id' => $id]; },
        'contacts.before' => fn() => Contacts::before($d), 'contacts.suggest' => fn() => Contacts::suggest($d), 'contacts.list' => fn() => Contacts::list(array_diff_key($d, ['all' => 1])), 'contacts.get' => fn() => Contacts::get($id), 'contacts.save' => fn() => Contacts::save($d), 'contacts.delete' => fn() => Contacts::delete($id),
        'products.suggest' => fn() => Products::suggest($d), 'products.list' => fn() => Products::list(array_diff_key($d, ['all' => 1])), 'products.get' => fn() => Products::get($id), 'products.save' => $P('stock', fn() => Products::save($d)),
        'prices.list' => fn() => Prices::list($d), 'prices.find' => fn() => Prices::find($d), 'prices.upload' => fn() => Prices::upload($_FILES['file'] ?? []), 'prices.url' => fn() => Prices::url($d), 'prices.save' => fn() => Prices::save($d), 'prices.refresh' => fn() => Prices::refresh($id), 'prices.drop' => fn() => Prices::drop($id),
        'purchase.needs' => fn() => Purchase::needs(), 'purchase.mark' => fn() => Purchase::mark($d), 'purchase.receive' => fn() => Purchase::receive($d),
        'receipts.list' => $P('stock', fn() => Purchase::list(array_diff_key($d, ['all' => 1]))), 'receipts.get' => $P('stock', fn() => Purchase::get($id)), 'receipts.delete' => $P('stock', fn() => Purchase::delete($id)),
        'money.list' => $P('money', fn() => Money::list(array_diff_key($d, ['all' => 1]))), 'money.save' => fn() => Money::save($d), 'money.delete' => fn() => Money::delete($id),
        'reports' => $P('reports', function () use ($d) { Auth::need('profit'); return Reports::summary($d); }),
        'leads.list' => fn() => Leads::list($d), 'leads.save' => fn() => Leads::save($d), 'leads.delete' => fn() => Leads::delete($id),
        'settings' => fn() => Admin::settings(), 'settings.save' => fn() => Admin::save($d), 'users.save' => fn() => Admin::user($d), 'statuses.save' => fn() => Admin::status($d), 'accounts.save' => fn() => Admin::accountSave($d),
        'sec' => fn() => Sec::page(), 'sec.log' => fn() => Sec::journal($d), 'sec.begin' => fn() => Sec::begin($d), 'sec.enable' => fn() => Sec::enable($d), 'sec.disable' => fn() => Sec::disable($d), 'sec.others' => fn() => Sec::others(), 'sec.drop' => fn() => Sec::drop($id),
        'me.pass' => function () use ($d) { Auth::confirm((string)($d['old'] ?? '')); Auth::weak((string)($d['new'] ?? ''), Auth::$u['login']); $h = password_hash($d['new'], PASSWORD_DEFAULT); Db::update('users', Auth::id(), ['pass' => $h]); session_start(); $_SESSION['ph'] = substr(hash('sha256', $h), 0, 24); session_write_close(); Sec::keep((int)Auth::id()); return ['ok' => true]; },
        'ro.file' => fn() => RoFiles::upload($_FILES['file'] ?? []), 'ro.run' => fn() => RoFiles::run($d), 'ro.start' => fn() => RoApi::start($d), 'ro.stop' => fn() => RoApi::stop(), 'ro.forget' => fn() => RoApi::forget(), 'ro.step' => $P('settings', fn() => RoApi::step(12)), 'ro.check' => fn() => RoApi::check(), 'ro.apply' => fn() => RoApi::apply(), 'ro.verify' => $P('settings', fn() => RoApi::verify()),
        'update.check' => $P('settings', fn() => [Update::check(), 'ok' => true]), 'update.apply' => fn() => Update::apply(), 'update.back' => fn() => Update::back(),
        'import.run' => fn() => Import::run($d), 'import.upload' => fn() => Import::upload($_FILES['file'] ?? [], (string)($d['kind'] ?? '')),
        'backup.send' => $P('settings', function () { if (Auth::$u['role'] !== 'owner') throw new UserError('Копії надсилає лише власник'); return Backup::send(); }), 'backup.make' => $P('settings', fn() => ['name' => Backup::make(), 'list' => Backup::list()]),
        'np.cities' => fn() => NP::cities(s($d['q'] ?? '', 60)), 'np.warehouses' => fn() => NP::warehouses(s($d['city'] ?? '', 40), s($d['q'] ?? '', 60)), 'np.senders' => fn() => NP::senders(), 'np.create' => fn() => NP::create($d), 'np.cancel' => fn() => NP::cancel($id), 'np.link' => fn() => NP::link($d), 'ro.ttn' => $P('settings', fn() => ['n' => RoApi::ttns()]), 'np.track' => fn() => NP::track($id ? [$id] : []),
        'prom.sync' => function () { if (!Prom::cabs()) throw new UserError('Додайте кабінет Prom у налаштуваннях'); if (!Db::val("SELECT GET_LOCK('vmcrm_prom',5)")) throw new UserError('Синхронізація вже йде'); $r = Prom::sync(); Db::val("SELECT RELEASE_LOCK('vmcrm_prom')"); return $r; },
        'tg.test' => $P('settings', function () { TG::send('✅ ' . CRM_NAME . ' підключено', true); return ['ok' => true]; }), 'tg.chat' => fn() => TG::findChat(),
        'files.upload' => function () use ($id) {
            Orders::row($id); $f = $_FILES['file'] ?? null;
            if (!$f || $f['error'] !== 0) throw new UserError('Файл не завантажився, спробуйте менший (до ' . ini_get('upload_max_filesize') . ')');
            $m = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']); $ok = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf'];
            if (!isset($ok[$m])) throw new UserError('Можна додати фото або PDF');
            $p = bin2hex(random_bytes(16)) . '.' . $ok[$m];
            if (!move_uploaded_file($f['tmp_name'], dataDir('files') . "/$p")) throw new UserError('Не вдалося зберегти файл');
            Db::insert('files', ['order_id' => $id, 'name' => s($f['name'], 190), 'path' => $p, 'mime' => $m, 'size' => $f['size'], 'user_id' => Auth::id(), 'created_at' => now()]);
            return ['id' => $id]; },
        'logo.upload' => $P('settings', function () {
            $f = $_FILES['file'] ?? null; if (!$f || $f['error'] !== 0) throw new UserError('Файл не завантажився, спробуйте менший');
            $x = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name'])] ?? throw new UserError('Потрібна картинка PNG, JPG або WEBP');
            if ($f['size'] > 2e6) throw new UserError('Логотип завеликий, потрібно до 2 МБ');
            $n = 'logo-' . bin2hex(random_bytes(6)) . ".$x"; if (!move_uploaded_file($f['tmp_name'], dataDir('files') . "/$n")) throw new UserError('Не вдалося зберегти файл');
            if ($old = (string)Set::get('logo', '')) @unlink(dataDir('files') . '/' . basename($old)); Set::put('logo', $n); return ['ok' => true]; }),
        'logo.delete' => $P('settings', function () { if ($old = (string)Set::get('logo', '')) @unlink(dataDir('files') . '/' . basename($old)); Set::put('logo', ''); return ['ok' => true]; }),
        'files.delete' => function () use ($id) { $f = Db::one('SELECT * FROM files WHERE id=?', [$id]) ?? throw new UserError('Файл не знайдено'); if ((int)$f['user_id'] !== Auth::id()) Auth::need('delete'); @unlink(dataDir('files') . '/' . $f['path']); Db::run('DELETE FROM files WHERE id=?', [$id]); return ['id' => (int)$f['order_id']]; },
        'file' => function () use ($id) { $f = Db::one('SELECT * FROM files WHERE id=?', [$id]) ?? throw new UserError('Файл не знайдено'); header('Content-Type: ' . $f['mime']); header('X-Content-Type-Options: nosniff'); header('Content-Security-Policy: sandbox'); header('Content-Disposition: inline; filename*=UTF-8\'\'' . rawurlencode($f['name'])); readfile(dataDir('files') . '/' . $f['path']); exit; },
        'label' => function () use ($id, $d) { Ship::labels($id ? (string)$id : (string)($d['ids'] ?? '')); }, 'registry' => function () use ($d) { Ship::sheet((string)($d['ref'] ?? '')); },
        'pay.link' => fn() => NvPay::link($d), 'pay.check' => fn() => NvPay::refresh($id), 'pay.refund' => fn() => NvPay::refund($id), 'pay.test' => fn() => NvPay::test(),
        'fiscal.issue' => fn() => Fisc::issue($d), 'fiscal.retry' => fn() => Fisc::retry($id), 'fiscal.back' => fn() => Fisc::back($d), 'fiscal.drop' => fn() => Fisc::drop($id), 'fiscal.test' => fn() => Fisc::test(), 'fiscal.close' => $P('money', fn() => Fisc::closeNow()), 'check' => function () use ($id) { Fisc::pdf($id); },
        'ship.list' => fn() => Ship::list(), 'np.resolve' => fn() => Ship::resolve($id), 'np.parse' => fn() => Ship::parse(s($d['text'] ?? '', 400)), 'np.registry' => fn() => Ship::registry($d),
        'backup.get' => $P('settings', function () use ($d) { if (Auth::$u['role'] !== 'owner') throw new UserError('Копії може завантажувати лише власник'); $n = basename((string)($d['name'] ?? '')); $p = dataDir('backups') . "/$n"; if (!preg_match('/^crm-[\da-f-]+\.sql\.gz$/', $n) || !is_file($p)) throw new UserError('Копію не знайдено'); header('Content-Type: application/gzip'); header("Content-Disposition: attachment; filename=\"$n\""); header('Content-Length: ' . filesize($p)); readfile($p); exit; }),
        'export' => function () use ($d) {
            Auth::need('export');
            $f = ['all' => 1] + $d; $x = Auth::can('profit');
            switch ($d['kind'] ?? '') {
                case 'orders': $st = Orders::statuses(); csv('orders', ['Номер', 'Дата', 'Статус', 'Клієнт', 'Телефон', 'Товар', 'Сума', 'Оплачено', 'Джерело', 'ТТН', 'Місто', 'Примітка'], array_map(fn($o) => [$o['num'], $o['created_at'], $st[$o['status_id']]['name'], $o['client'], $o['phone'], $o['item'] . ($o['items_n'] > 1 ? ' +' . ($o['items_n'] - 1) : ''), $o['total'], $o['paid'], $o['source'], $o['ttn'], $o['ship_city'], $o['note']], Orders::list($f)['rows']));
                case 'products': csv('products', ['Артикул', 'Назва', 'Бренд', 'Категорія', 'Залишок', 'Продаж', 'Закупка', 'Місце'], array_map(fn($p) => [$p['sku'], $p['name'], $p['brand'], $p['category'], $p['qty'], $p['price'], $x ? $p['cost'] : '', $p['place']], Products::list($f)['rows']));
                case 'contacts': csv('contacts', ['Ім’я', 'Телефон', 'Місто', 'Адреса', 'Авто', 'Замовлень', 'Сума'], array_map(fn($c) => [$c['name'], $c['phone'], $c['city'], $c['address'], $c['car'], $c['orders'], $c['total'] ?? ''], Contacts::list($f)['rows']));
                case 'money': Auth::need('money'); csv('money', ['Дата', 'Каса', 'Сума', 'Категорія', 'Контакт', 'Замовлення', 'Примітка'], array_map(fn($m) => [$m['created_at'], $m['account'], $m['amount'], $m['category'], $m['contact'], $m['order_num'], $m['note']], Money::list($f)['rows']));
                case 'receipts': Auth::need('stock'); csv('receipts', ['Номер', 'Дата', 'Постачальник', 'Накладна', 'Сума', 'Оплачено'], array_map(fn($r) => [$r['num'], $r['created_at'], $r['supplier'], $r['invoice'], $r['total'], (float)$r['paid']], Purchase::list($f)['rows']));
            }
            throw new UserError('Нічого вивантажувати'); },
    ];
    if (!isset($R[$a])) throw new UserError('Невідома дія');
    // Той самий запит, надісланий двічі (подвійне натискання, обрив зв'язку), виконується один раз.
    $rid = in_array($a, ['orders.save', 'fiscal.issue', 'orders.pay', 'purchase.receive', 'money.save', 'orders.return', 'receipts.return', 'products.writeoff', 'payroll.pay'], true) && preg_match('/^[\w-]{12,30}$/', (string)($d['rid'] ?? '')) ? Auth::id() . ':' . $d['rid'] : '';
    if ($rid !== '') { if (!Db::val('SELECT GET_LOCK(?,20)', ['vmcrm_' . md5($rid)])) throw new UserError('Запит ще виконується, зачекайте'); if (($was = Db::val('SELECT res FROM once WHERE id=?', [$rid])) !== null) out(json_decode($was, true)); }
    $note = Sec::about($a, $d, $id); if ($note !== '' && in_array($a, ['export', 'backup.get'], true)) { if (Auth::can($a === 'export' ? 'export' : 'settings')) Sec::log($a, $note); $note = ''; } // ці дії віддають файл і завершують роботу
    $res = $R[$a](); if ($rid !== '') Db::run('INSERT IGNORE INTO once (id,res,at) VALUES (?,?,?)', [$rid, json_encode($res, JSON_UNESCAPED_UNICODE), now()]); if ($note !== '') Sec::log($a, $note);
    out($res);
} catch (UserError $e) {
    out(['error' => $e->getMessage()], 422);
} catch (PDOException $e) { // число чи текст, що не влазить у базу, це помилка вводу, а не збій
    $m = [1264 => 'Завелике число. Перевірте кількість, ціну й суму.', 1406 => 'Завеликий текст. Скоротіть його.', 1292 => 'Неправильна дата або число.', 1366 => 'Неправильне число.'][(int)($e->errorInfo[1] ?? 0)] ?? '';
    if ($m === '') logErr(($a ?? '') . ' ' . $e);
    out(['error' => $m ?: 'Внутрішня помилка. Подробиці записано в error.log'], $m ? 422 : 500);
} catch (TypeError | ValueError $e) { // зіпсований запит: не збій системи, але слід у журналі лишається
    logErr(($a ?? '') . ' ' . $e);
    out(['error' => 'Невірні дані запиту. Подробиці записано в error.log'], 400);
} catch (Throwable $e) {
    logErr(($a ?? '') . ' ' . $e);
    out(['error' => 'Внутрішня помилка. Подробиці записано в error.log'], 500);
}
