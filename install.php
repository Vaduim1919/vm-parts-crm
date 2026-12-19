<?php
// Встановлення: перевірка сервера, база даних, перший користувач.
declare(strict_types=1);
header('X-Robots-Tag: noindex'); header('Cache-Control: no-store');
if (PHP_VERSION_ID < 80100) { http_response_code(500); exit('<meta charset="utf-8">Потрібен PHP 8.1 або новіший, зараз ' . PHP_VERSION . '. Перемкніть версію PHP для сайту в панелі хостингу і оновіть сторінку.'); }
foreach (['core', 'secure', 'migrate', 'orders', 'catalog', 'money', 'net', 'ship', 'novapay', 'fiscal', 'prices', 'import', 'xls', 'ro', 'update', 'tasks', 'stock', 'reports'] as $f) require_once __DIR__ . "/app/$f.php";
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES);
$have = is_file(__DIR__ . '/app/config.php');
$code = is_file(__DIR__ . '/app/install-code.php') ? (string)require __DIR__ . '/app/install-code.php' : '';
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
$need = ['pdo_mysql' => 'База даних', 'mbstring' => 'Українські літери', 'curl' => 'Нова Пошта, Prom, Telegram', 'zip' => 'Файли Excel', 'xmlreader' => 'Файли Excel', 'fileinfo' => 'Фото в замовленнях', 'zlib' => 'Резервні копії', 'json' => 'Обмін даними'];
$bad = array_filter(array_keys($need), fn($x) => !extension_loaded($x));
// Папка з файлами й копіями має лежати поза public_html, щоб її не можна було відкрити з інтернету.
$data = preg_match('~^(.*?)/(public_html|private_html|www|htdocs)(/|$)~', __DIR__, $m) ? $m[1] . '/vmparts_crm_data' : dirname(__DIR__) . '/vmparts_crm_data';
if (!is_dir($data) && !@mkdir($data, 0750, true) || !is_writable($data)) $data = __DIR__ . '/storage';
if (!is_writable(__DIR__ . '/app')) $bad[] = 'запис у папку app (права 755)';
if (!is_writable($data)) $bad[] = 'запис у папку storage (права 755)';
$err = ''; $ok = false; $p = $_POST + ['host' => 'localhost', 'name' => '', 'user' => '', 'uname' => '', 'login' => '', 'code' => ''];
if (!$have && !$bad && $_SERVER['REQUEST_METHOD'] === 'POST') try {
    if ($code === '' || !hash_equals($code, strtoupper(trim((string)$p['code'])))) { sleep(1); throw new UserError('Код встановлення невірний. Він записаний у файлі «Як встановити.txt».'); }
    if (s($p['uname']) === '' || s($p['login']) === '') throw new UserError('Вкажіть ваше ім’я та логін');
    if (mb_strlen((string)($p['pass'] ?? '')) < 8) throw new UserError('Пароль має бути не коротший за 8 символів');
    [$h, $port] = array_pad(explode(':', trim((string)$p['host']), 2), 2, '');
    $db = ['host' => $h ?: 'localhost', 'port' => (int)$port ?: '', 'name' => trim((string)$p['name']), 'user' => trim((string)$p['user']), 'pass' => (string)($p['dbpass'] ?? '')];
    try { Db::connect($db); } catch (PDOException $x) { throw new UserError('База не відкривається. Перевірте назву, користувача й пароль. Відповідь сервера: ' . $x->getMessage()); }
    if (Db::val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN('orders','users','settings','products')") && !Db::val("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='orders' AND column_name='stock_out' OR table_schema=DATABASE() AND table_name='orders' AND column_name='legacy'")) throw new UserError('У цій базі вже є таблиці іншого сайту. Створіть для CRM окрему порожню базу.');
    migrate();
    if (!Db::val('SELECT COUNT(*) FROM users')) {
        Db::insert('users', ['name' => s($p['uname'], 120), 'login' => mb_strtolower(s($p['login'], 80)), 'pass' => password_hash($p['pass'], PASSWORD_DEFAULT), 'role' => 'owner', 'perms' => '[]']);
        foreach (['company' => 'VM Parts', 'tg_orders' => '1', 'tg_daily' => '1', 'prom' => []] as $k => $v) Set::put($k, $v);
    }
    if (file_put_contents(__DIR__ . '/app/config.php', "<?php\nreturn " . var_export(['db' => $db, 'data_dir' => $data], true) . ";\n") === false) throw new UserError('Не вдалося записати app/config.php');
    @chmod(__DIR__ . '/app/config.php', 0600);
    $ok = true; @unlink(__DIR__ . '/app/install-code.php'); $gone = @unlink(__FILE__);
} catch (UserError $x) { $err = $x->getMessage(); } catch (Throwable $x) { $err = 'Помилка: ' . $x->getMessage(); }
$cron = '* * * * * ' . (is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : '/usr/local/bin/php') . ' ' . __DIR__ . '/cron.php';
?><!DOCTYPE html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Встановлення VM Parts CRM</title><link rel="stylesheet" href="assets/app.css"><style>html,body{height:auto}.w{width:min(620px,calc(100% - 32px));margin:32px auto 60px;display:grid;gap:14px}</style></head><body><div class="w"><h1>Встановлення VM Parts CRM</h1>
<?php if ($ok): ?>
<section class="sec"><h2 class="ok">Встановлено</h2><p>Залишився один крок: додайте в панелі хостингу (розклад завдань, cron) завдання щохвилини. Якщо період там вибирається окремо, вставте команду без зірочок. Воно оновлює посилки, забирає замовлення з Prom і робить копії.</p><code><?= $e($cron) ?></code><?php if (!$gone): ?><div class="warn">Видаліть файл install.php вручну.</div><?php endif ?><div><a class="b p" href="index.php">Увійти в CRM</a></div></section>
<?php elseif ($have): ?><section class="sec"><p>CRM уже встановлено.</p><div><a class="b p" href="index.php">Відкрити</a></div></section>
<?php else: ?>
<?php if ($bad): ?><div class="warn"><div><b>На сервері бракує:</b> <?= $e(implode(', ', $bad)) ?>.<br>Увімкніть розширення в панелі хостингу (налаштування PHP) або попросіть підтримку, потім оновіть сторінку.</div></div><?php else: ?><p class="ok">Сервер підходить: PHP <?= $e(PHP_VERSION) ?>, усі розширення є.</p><?php endif ?>
<?php if (!$https): ?><div class="warn">Сторінку відкрито без https. Спершу випустіть безкоштовний SSL для цього адреса, бо паролі передаватимуться відкрито.</div><?php endif ?>
<?php if ($err): ?><div class="warn" role="alert"><?= $e($err) ?></div><?php endif ?>
<form method="post" class="col">
<section class="sec"><h2>1. База даних</h2><p class="mut">Створіть порожню базу в панелі хостингу (розділ MySQL, «Бази даних») і впишіть її дані. Сервер теж указаний там: на adm.tools це адреса на зразок назва.mysql.tools.</p><div class="ff"><label class="f"><span class="t">Назва бази</span><input name="name" required value="<?= $e($p['name']) ?>"></label><label class="f"><span class="t">Користувач бази</span><input name="user" required value="<?= $e($p['user']) ?>"></label></div><div class="ff"><label class="f"><span class="t">Пароль бази</span><input name="dbpass" type="password" autocomplete="off"></label><label class="f"><span class="t">Сервер</span><input name="host" required value="<?= $e($p['host']) ?>"></label></div></section>
<section class="sec"><h2>2. Ваш вхід</h2><div class="ff"><label class="f"><span class="t">Ім’я</span><input name="uname" required value="<?= $e($p['uname']) ?>"></label><label class="f"><span class="t">Логін</span><input name="login" required autocapitalize="none" autocomplete="username" value="<?= $e($p['login']) ?>"></label></div><label class="f"><span class="t">Пароль, не менше 8 символів</span><input name="pass" type="password" required minlength="8" autocomplete="new-password"></label></section>
<section class="sec"><h2>3. Код встановлення</h2><label class="f"><span class="t">Записаний у файлі «Як встановити.txt»</span><input name="code" required autocomplete="off" value="<?= $e($p['code']) ?>"></label></section>
<div><button class="b p" <?= $bad ? 'disabled' : '' ?>>Встановити</button></div></form>
<?php endif ?></div></body></html>
