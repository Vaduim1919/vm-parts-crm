<?php
// Накладна та гарантійний талон для друку або збереження в PDF.
require __DIR__ . '/app/boot.php';
Auth::start();
if (!Auth::user()) { header('Location: index.php'); exit; }
session_write_close();
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; object-src 'none'; base-uri 'none'"); Sec::headers(); header('X-Robots-Tag: noindex'); header('Cache-Control: no-store');
if (($_GET['t'] ?? '') === 'labels') { require __DIR__ . '/app/print-labels.php'; exit; }
if (($_GET['t'] ?? '') === 'receipt') { require __DIR__ . '/app/print-receipt.php'; exit; }
try { $o = Orders::get((int)($_GET['id'] ?? 0)); } catch (UserError $x) { http_response_code(404); exit('Замовлення не знайдено'); }
foreach ($o['items'] as &$i0) $i0['qty'] -= $i0['ret']; unset($i0); $o['items'] = array_values(array_filter($o['items'], fn($i) => $i['qty'] > 0)); // повернуте не друкуємо
$e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES); $w = ($_GET['t'] ?? '') === 'warranty'; $S = fn($k) => (string)Set::get($k, '');
function words(int $n): string {
    if ($n === 0) return 'нуль';
    $h = ['', 'сто', 'двісті', 'триста', 'чотириста', 'п’ятсот', 'шістсот', 'сімсот', 'вісімсот', 'дев’ятсот']; $t = ['', '', 'двадцять', 'тридцять', 'сорок', 'п’ятдесят', 'шістдесят', 'сімдесят', 'вісімдесят', 'дев’яносто'];
    $u = ['', 'одна', 'дві', 'три', 'чотири', 'п’ять', 'шість', 'сім', 'вісім', 'дев’ять', 'десять', 'одинадцять', 'дванадцять', 'тринадцять', 'чотирнадцять', 'п’ятнадцять', 'шістнадцять', 'сімнадцять', 'вісімнадцять', 'дев’ятнадцять'];
    $g = function (int $x, bool $m = false) use ($h, $t, $u) { $r = [$h[intdiv($x, 100)]]; $x %= 100; if ($x >= 20) { $r[] = $t[intdiv($x, 10)]; $x %= 10; } $r[] = $m && $x < 3 ? ['', 'один', 'два'][$x] : $u[$x]; return implode(' ', array_filter($r)); };
    $f = fn(int $x, array $w) => $x % 100 > 10 && $x % 100 < 20 ? $w[2] : ($x % 10 === 1 ? $w[0] : ($x % 10 > 1 && $x % 10 < 5 ? $w[1] : $w[2]));
    $o = []; if ($m = intdiv($n, 1000000)) $o[] = $g($m, true) . ' ' . $f($m, ['мільйон', 'мільйони', 'мільйонів']); if ($k = intdiv($n, 1000) % 1000) $o[] = $g($k) . ' ' . $f($k, ['тисяча', 'тисячі', 'тисяч']); if ($n % 1000) $o[] = $g($n % 1000);
    return implode(' ', $o);
}
$tot = (float)$o['total']; $hr = (int)floor($tot + 0.001); $kop = (int)round(($tot - $hr) * 100); $x = $hr % 100; $grn = $x > 10 && $x < 20 ? 'гривень' : ($hr % 10 === 1 ? 'гривня' : ($hr % 10 > 1 && $hr % 10 < 5 ? 'гривні' : 'гривень'));
$sub = array_sum(array_map(fn($i) => $i['qty'] * $i['price'], $o['items']));
$title = ($w ? 'Гарантійний талон' : 'Видаткова накладна') . ' №' . $S('num_prefix') . $o['num'];
?><!DOCTYPE html><html lang="uk"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= $e($title) ?></title>
<style>@page{size:A4;margin:14mm}body{font:14px/1.45 "Segoe UI",Arial,sans-serif;color:#000;background:#fff;max-width:760px;margin:0 auto;padding:24px 16px}h1{font-size:22px;margin:18px 0 4px}p{margin:4px 0}table{border-collapse:collapse;width:100%;margin:14px 0}th,td{border:1px solid #555;padding:6px 8px;text-align:left;vertical-align:top}.r{text-align:right;white-space:nowrap}.sg{display:flex;gap:40px;margin-top:44px}.sg div{flex:1;border-top:1px solid #000;padding-top:5px}.pre{white-space:pre-line}button{font:inherit;padding:10px 18px;cursor:pointer}@media print{button{display:none}body{padding:0}}</style><script src="assets/print.js" defer></script></head><body>
<button id="pr">Друкувати або зберегти в PDF</button>
<?php if ($S('logo') !== ''): ?><img src="p.php?logo=<?= $e(substr(md5($S('logo')), 0, 8)) ?>" alt="" style="max-width:150px;max-height:80px;display:block;margin-top:14px"><?php endif ?><p style="margin-top:16px"><b style="font-size:17px"><?= $e($S('company') ?: 'VM Parts') ?></b><br><?= $e(implode(', ', array_filter([$S('company_phone'), $S('company_email'), $S('company_address')]))) ?></p><?php if ($S('company_req')): ?><p class="pre"><?= $e($S('company_req')) ?></p><?php endif ?>
<h1><?= $e($title) ?></h1><p>від <?= $e(date('d.m.Y', strtotime($w && $o['closed_at'] ? $o['closed_at'] : $o['created_at']))) ?></p>
<p><b>Покупець:</b> <?= $e($o['client']['name'] ?? '') ?><?= !empty($o['client']['phone']) ? ', ' . $e($o['client']['phone']) : '' ?></p><?php if ($o['car']): ?><p><b>Авто:</b> <?= $e($o['car']) ?></p><?php endif ?>
<table><thead><tr><th>№</th><th>Товар</th><th>Артикул</th><th class="r">К-сть</th><?php if (!$w): ?><th class="r">Ціна, ₴</th><th class="r">Сума, ₴</th><?php endif ?></tr></thead><tbody>
<?php $f = fn($v) => number_format((float)$v, 2, ',', ' '); foreach ($o['items'] as $k => $i): ?><tr><td><?= $k + 1 ?></td><td><?= $e($i['name']) ?></td><td><?= $e($i['sku']) ?></td><td class="r"><?= $e(rtrim(rtrim(number_format($i['qty'], 2, ',', ' '), '0'), ',')) ?> шт</td><?php if (!$w): ?><td class="r"><?= $f($i['price']) ?></td><td class="r"><?= $f($i['qty'] * $i['price']) ?></td><?php endif ?></tr><?php endforeach ?></tbody></table>
<?php if ($w): ?><p class="pre"><?= $e($S('warranty') ?: 'Умови гарантії можна вписати в Налаштуваннях → Магазин.') ?></p><?php else: ?>
<?php if ($o['discount'] > 0): ?><p class="r">Разом: <?= $f($sub) ?> ₴<br>Знижка: <?= $f($o['discount']) ?> ₴</p><?php endif ?><p class="r" style="font-size:17px"><b>До сплати: <?= $f($tot) ?> ₴</b></p><p>Всього на суму: <?= $e(words($hr) . ' ' . $grn . ' ' . sprintf('%02d', $kop) . ' коп.') ?></p><?php endif ?>
<div class="sg"><div>Продавець</div><div>Покупець</div></div></body></html>
