<?php
const SCHEMA = 12;
/** Приводить базу до версії коду. Пам'ятає кожен виконаний крок, тому обірване оновлення продовжиться з того ж місця. */
function migrate(): int {
    $has = Db::val("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='settings'");
    if ($has && (int)Set::get('schema', 0) >= SCHEMA) return SCHEMA;
    if (!Db::val("SELECT GET_LOCK('vmcrm_migrate',60)")) throw new UserError('CRM саме оновлюється, зачекайте хвилину');
    try {
        $rd = fn(string $k) => $has ? json_decode((string)Db::val('SELECT v FROM settings WHERE k=?', [$k]), true) : null; // повз кеш: міг оновити сусідній запит
        $v = (int)$rd('schema'); $part = (string)$rd('schema_part');
        foreach (require __DIR__ . '/schema.php' as $n => $sqls) {
            if ($n <= $v) continue;
            foreach ($sqls as $i => $q) {
                if (preg_match("/^$n:(\d+)$/", $part, $m) && $i <= (int)$m[1]) continue;
                Db::pdo()->exec(str_starts_with($q, 'CREATE TABLE') ? $q . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : $q);
                Set::put('schema_part', "$n:$i");
            }
            Set::put('schema', $n); $v = $n;
        }
        if (cfg()) Set::sealAll();
        return $v;
    } finally { Db::val("SELECT RELEASE_LOCK('vmcrm_migrate')"); }
}
