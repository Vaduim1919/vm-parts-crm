<?php
// Оплата клієнтом. GET ?k=… відкриває сторінку NovaPay; POST приймає її сповіщення. Вхід у CRM не потрібен.
try { require __DIR__ . '/app/boot.php'; } catch (Throwable $x) { if (function_exists('logErr')) logErr((string)$x); http_response_code(503); exit; }
header('Cache-Control: no-store'); header('X-Robots-Tag: noindex, nofollow'); Sec::headers(); header('Referrer-Policy: no-referrer');
if ($_SERVER['REQUEST_METHOD'] === 'POST') { // сповіщення лише підказує, яку оплату перевірити: суму й статус CRM питає в NovaPay сама
    $d = json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true); $sid = is_array($d) && is_string($d['id'] ?? null) ? $d['id'] : '';
    $r = preg_match('/^[\w-]{8,64}$/', $sid) ? Db::one('SELECT * FROM nvpay WHERE sid=?', [$sid]) : null; if (!$r) { http_response_code(404); exit; }
    try { if (!($r['status'] === ($d['status'] ?? '') && in_array($r['status'], NvPay::END, true))) NvPay::check($r); } catch (Throwable $e) { logErr('novapay callback ' . $e->getMessage()); http_response_code(503); } exit;
}
$k = $_GET['k'] ?? ''; $o = is_string($k) && preg_match('/^[a-f0-9]{32}$/', $k) ? Db::one('SELECT o.*,c.name client,c.phone FROM orders o LEFT JOIN contacts c ON c.id=o.client_id WHERE o.pub=?', [$k]) : null;
if (!$o) { http_response_code(404); header('Location: p.php'); exit; }
if (isset($_GET['c'])) { // фіскальний чек цього ж замовлення
    $f = (int)Db::val("SELECT id FROM fiscal WHERE id=? AND order_id=? AND status='DONE'", [(int)$_GET['c'], $o['id']]); try { if (!$f || !Fisc::on()) throw new UserError('Чек не знайдено'); Fisc::pdf($f); } catch (Throwable $e) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Чек тимчасово недоступний, спробуйте пізніше.'; } exit;
}
try { header('Location: ' . NvPay::start($o), true, 303); } catch (Throwable $e) { if (!$e instanceof UserError) logErr('novapay ' . $e); header("Location: p.php?k=$k&paid=e", true, 303); }
