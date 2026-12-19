<?php
// Запускати щохвилини: php cron.php
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'cgi-fcgi' || isset($_SERVER['REQUEST_METHOD'])) { http_response_code(404); exit; }
require __DIR__ . '/app/boot.php';
@set_time_limit(280);
if (!Db::val("SELECT GET_LOCK('vmcrm_cron',0)")) exit;
Set::put('cron_last', now());
$job = function (string $k, int $every, callable $f) {
    if (time() - (int)Set::get("job_$k", 0) < $every) return;
    Set::put("job_$k", time());
    try { $f(); } catch (Throwable $e) { if ($every > 3600) Set::put("job_$k", time() - $every + 1800); logErr("cron $k: " . ($e instanceof UserError ? $e->getMessage() : $e)); }
};
if (Prom::cabs()) $job('prom', 180, function () { if (Db::val("SELECT GET_LOCK('vmcrm_prom',0)")) { Prom::sync(); Db::val("SELECT RELEASE_LOCK('vmcrm_prom')"); } });
if (Set::get('np_key')) { $job('ttn', 3600, fn() => NP::auto()); $job('track', 1800, fn() => NP::track()); }
if (!empty((Set::get('ro_state') ?: [])['on'])) RoApi::step(45);
$job('update', 43200, function () { try { Update::check(); } catch (UserError $e) {} });
$job('remind', 50, function () { TG::reminders(); Tasks::remind(); });
if ((int)date('G') >= 3) $job('backup_' . date('j'), 86400 * 2, function () { Set::sealAll(); foreach (['install.php', 'app/install-code.php'] as $f) @unlink(__DIR__ . "/$f"); Backup::make(); Db::run('DELETE FROM sec_log WHERE at<?', [date('Y-m-d H:i:s', time() - 365 * 86400)]); Db::run('DELETE FROM logins WHERE seen_at<?', [date('Y-m-d H:i:s', time() - 31 * 86400)]); if (Set::get('bk_on') === '1') Backup::send(); });
if (NvPay::on()) $job('nvpay', 240, fn() => NvPay::poll());
if (Fisc::on()) $job('fiscal', 240, fn() => Fisc::poll());
$job('prices', 21600, fn() => Prices::auto());
$job('once', 3600, fn() => Db::run('DELETE FROM once WHERE at<?', [date('Y-m-d H:i:s', time() - 86400)]));
if ((int)date('G') >= 9 && Set::get('tg_daily', '1') === '1') $job('daily_' . date('j'), 86400 * 2, fn() => TG::daily());
