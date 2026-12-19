<?php
// Оновлення CRM із GitHub: перевірка версії, копія бази й коду, заміна файлів.
final class Update {
    const REPO = 'Vaduim1919/vm-parts-crm';
    private static function get(string $path): string {
        $c = curl_init((cfg('gh_url') ?: 'https://raw.githubusercontent.com') . '/' . (Set::get('gh_repo') ?: self::REPO) . '/main/' . $path . '?t=' . time());
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 8, CURLOPT_HTTPHEADER => ['Cache-Control: no-cache'], CURLOPT_USERAGENT => 'VMPartsCRM']);
        $r = curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        if ($code === 404) throw new UserError('На GitHub ще немає оновлень у репозиторії ' . (Set::get('gh_repo') ?: self::REPO));
        if ($r === false || $code !== 200) throw new UserError('GitHub не відповів, спробуйте пізніше');
        return (string)$r;
    }
    static function check(): array {
        $v = json_decode(self::get('version.json'), true);
        if (!is_array($v) || !preg_match('/^\d+\.\d+\.\d+$/', $v['version'] ?? '') || !preg_match('~^release/[\w.\-]+\.zip$~', $v['zip'] ?? '') || !preg_match('/^[a-f0-9]{64}$/', $v['sha256'] ?? '')) throw new UserError('Файл версії на GitHub пошкоджений');
        $r = ['version' => $v['version'], 'notes' => array_map(fn($x) => s($x, 300), array_slice((array)($v['notes'] ?? []), 0, 30)), 'new' => version_compare($v['version'], CRM_VERSION, '>'), 'zip' => $v['zip'], 'sha256' => $v['sha256'], 'at' => now()];
        Set::put('update', $r);
        return $r;
    }
    static function info(): array { $u = Set::get('update') ?: []; $p = self::olds(); return ['current' => CRM_VERSION, 'version' => $u['version'] ?? '', 'new' => isset($u['version']) && version_compare($u['version'], CRM_VERSION, '>'), 'notes' => $u['notes'] ?? [], 'at' => $u['at'] ?? '', 'repo' => Set::get('gh_repo') ?: self::REPO, 'back' => $p ? substr(basename($p[0]), 5, -4) : '']; }
    /** Збережені версії, найновіша перша. За часом, бо за абеткою 1.10 стоїть перед 1.9. */
    private static function olds(): array { $p = glob(dataDir('backups') . '/code-*.zip') ?: []; usort($p, fn($a, $b) => filemtime($b) <=> filemtime($a)); return $p; }
    private static function owner(): void { if ((Auth::$u['role'] ?? '') !== 'owner') throw new UserError('Оновлювати CRM може лише власник'); }
    private static function files(ZipArchive $z): array {
        $o = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $n = $z->getNameIndex($i);
            if (str_ends_with($n, '/')) continue;
            if (str_contains($n, '..') || $n[0] === '/' || !preg_match('~^[\w.\-]+(/[\w.\-]+)*$~', $n)) throw new UserError('Архів оновлення пошкоджений');
            if (in_array($n, ['install.php', 'app/config.php', 'app/install-code.php'], true)) continue;
            $o[] = $n;
        }
        if (!in_array('app/core.php', $o, true) || !in_array('index.php', $o, true)) throw new UserError('Це не архів CRM');
        return $o;
    }
    private static function unpack(string $zip): int {
        $z = new ZipArchive(); if ($z->open($zip) !== true) throw new UserError('Не вдалося відкрити архів');
        $root = dirname(__DIR__); $fs = self::files($z);
        foreach ($fs as $n) { $d = dirname("$root/$n"); if (!is_dir($d) && !@mkdir($d, 0755, true) || !is_writable($d) || is_file("$root/$n") && !is_writable("$root/$n")) throw new UserError("Немає права змінити файл $n. Перевірте права на папку сайту."); }
        foreach ($fs as $n) { if (file_put_contents("$root/$n.new", $z->getFromName($n)) === false) throw new UserError("Не вдалося записати $n"); }
        foreach ($fs as $n) rename("$root/$n.new", "$root/$n"); // підміна вже готових файлів, щоб сайт не лишився наполовину старим
        $z->close(); foreach ($fs as $n) if (function_exists('opcache_invalidate') && str_ends_with($n, '.php')) @opcache_invalidate("$root/$n", true); if (function_exists('opcache_reset')) @opcache_reset();
        return count($fs);
    }
    static function apply(): array {
        self::owner(); @set_time_limit(300);
        $v = self::check(); if (!$v['new']) throw new UserError('У вас уже остання версія ' . CRM_VERSION);
        $bin = self::get($v['zip']); if (!hash_equals($v['sha256'], hash('sha256', $bin))) throw new UserError('Архів завантажився з помилкою. Спробуйте за кілька хвилин.');
        $tmp = dataDir('tmp') . '/update.zip'; file_put_contents($tmp, $bin);
        $z = new ZipArchive(); if ($z->open($tmp) !== true) throw new UserError('Архів пошкоджений'); $fs = self::files($z); $z->close();
        Backup::make();
        $b = new ZipArchive(); $bk = dataDir('backups') . '/code-' . CRM_VERSION . '.zip'; @unlink($bk); if ($b->open($bk, ZipArchive::CREATE) !== true) throw new UserError('Не вдалося зберегти копію поточної версії');
        foreach ($fs as $n) if (is_file($p = dirname(__DIR__) . "/$n")) $b->addFile($p, $n); $b->close();
        foreach (array_slice(self::olds(), 5) as $o) @unlink($o);
        $n = self::unpack($tmp); @unlink($tmp);
        return ['version' => $v['version'], 'files' => $n];
    }
    static function back(): array { self::owner(); $p = self::olds(); if (!$p) throw new UserError('Немає збереженої попередньої версії'); Set::unseal(); self::unpack($p[0]); @unlink($p[0]); return ['ok' => true]; }
}
