<?php
try { require __DIR__ . '/app/boot.php'; } catch (Throwable $e) { if (function_exists('logErr')) logErr((string)$e); http_response_code(503); header('Content-Type: text/html; charset=utf-8'); exit('CRM зараз не відкривається: немає зв’язку з базою даних або триває оновлення. Оновіть сторінку за хвилину. Подробиці в error.log.'); }
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; script-src 'self'; object-src 'none'; frame-ancestors 'self'; base-uri 'none'; form-action 'self'");
Sec::headers(); header('Cache-Control: no-cache'); header('X-Robots-Tag: noindex, nofollow'); header('X-Content-Type-Options: nosniff');
$v = fn($f) => "assets/$f?v=" . filemtime(__DIR__ . "/assets/$f");
?><!DOCTYPE html>
<html lang="uk">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<meta name="theme-color" content="#ffffff">
<title>VM Parts CRM</title>
<link rel="icon" href="assets/icon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="assets/icon-192.png">
<link rel="manifest" href="assets/manifest.json">
<link rel="stylesheet" href="<?= $v('app.css') ?>">
<script src="<?= $v('theme.js') ?>"></script>
</head>
<body><div id="app"></div>
<?php foreach (['vendor/preact-htm.js', 'vendor/sortable.js', 'vendor/qrcode.js', 'ui.js', 'order.js', 'ship.js', 'pages.js', 'settings.js', 'app.js'] as $f) echo '<script src="' . $v($f) . "\"></script>\n"; ?>
</body></html>
