<?php
/* Levals VPN · chép dữ liệu VPN (bảng pt_*, px_*, cài đặt pt_/px_/admin_path, ảnh cổng khách) từ CSDL SQLite của Sweetgram */
declare(strict_types=1);

function vpnImport(string $src, string $uploads = '', bool $force = false): array {
    $dst = db();
    $s = new PDO('sqlite:' . $src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $srcTables = $s->query("SELECT name FROM sqlite_master WHERE type = 'table' AND (name LIKE 'pt\\_%' ESCAPE '\\' OR name LIKE 'px\\_%' ESCAPE '\\')")->fetchAll(PDO::FETCH_COLUMN);
    $cols = function (PDO $p, string $t): array {
        if ($p->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') return $p->query("SHOW COLUMNS FROM `$t`")->fetchAll(PDO::FETCH_COLUMN);
        return array_column($p->query("PRAGMA table_info(\"$t\")")->fetchAll(PDO::FETCH_ASSOC), 'name');
    };
    if (function_exists('pxTombEnsure')) pxTombEnsure();
    $mysql = $dst->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $dstTables = $mysql ? $dst->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) : $dst->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    // CSDL mới chỉ có dữ liệu mẫu (vd pt_clients) → ghi đè luôn; đã có khách / node thì phải --force
    if (!$force) foreach (['pt_accounts', 'px_nodes', 'pt_orders'] as $t) if (in_array($t, $dstTables, true) && (int)$dst->query("SELECT COUNT(*) FROM $t")->fetchColumn() > 0)
        throw new RuntimeException("Bảng $t ở CSDL mới đã có dữ liệu — thêm --force để ghi đè.");
    $mysql ? $dst->exec('SET FOREIGN_KEY_CHECKS = 0') : $dst->exec('PRAGMA foreign_keys = OFF');
    $done = [];
    $dst->beginTransaction();
    try {
        foreach ($srcTables as $t) {
            if (!in_array($t, $dstTables, true)) continue;
            $c = array_values(array_intersect($cols($s, $t), $cols($dst, $t)));
            if (!$c) continue;
            $dst->exec("DELETE FROM $t");
            $q = fn($x) => $mysql ? "`$x`" : "\"$x\"";
            $ins = $dst->prepare("INSERT INTO $t (" . implode(',', array_map($q, $c)) . ') VALUES (' . implode(',', array_fill(0, count($c), '?')) . ')');
            $n = 0;
            foreach ($s->query('SELECT ' . implode(',', array_map(fn($x) => "\"$x\"", $c)) . " FROM $t") as $row) { $ins->execute(array_values($row)); $n++; }
            $done[$t] = $n;
        }
        $ns = 0;
        $st = $s->query("SELECT k, v FROM settings WHERE k LIKE 'pt\\_%' ESCAPE '\\' OR k LIKE 'px\\_%' ESCAPE '\\' OR k = 'admin_path'");
        foreach ($st as $r) {
            $u = $dst->prepare('UPDATE settings SET v = ? WHERE k = ?'); $u->execute([$r['v'], $r['k']]);
            if ($u->rowCount() === 0 && !$dst->query('SELECT 1 FROM settings WHERE k = ' . $dst->quote($r['k']))->fetchColumn())
                $dst->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$r['k'], $r['v']]);
            cacheDel('set:' . $r['k']); $ns++;
        }
        $dst->commit();
    } catch (\Throwable $e) { $dst->rollBack(); throw $e; }
    finally { $mysql ? $dst->exec('SET FOREIGN_KEY_CHECKS = 1') : $dst->exec('PRAGMA foreign_keys = ON'); }
    // ảnh cổng khách (logo, nền, ảnh cửa hàng…)
    $files = 0;
    if ($uploads !== '' && is_dir("$uploads/portal")) {
        $to = ptBgDir(); @mkdir($to, 0775, true);
        foreach (scandir("$uploads/portal") ?: [] as $f) if ($f[0] !== '.' && is_file("$uploads/portal/$f") && @copy("$uploads/portal/$f", "$to/$f")) $files++;
    }
    return ['tables' => $done, 'settings' => $ns, 'files' => $files];
}

/** 2.0 · Chuyển TOÀN BỘ CSDL SQLite hiện tại sang MySQL (artisan vpn:to-mysql). Bảng đích phải đã tạo bằng migrate.
 *  Chép theo lô 500 dòng, chỉ các cột có ở cả hai bên; kiểm tra số dòng từng bảng. Không sửa file SQLite nguồn. */
function vpnToMysql(string $src, PDO $dst, bool $force = false, ?callable $log = null): array {
    $log ??= fn($m) => null;
    $s = new PDO('sqlite:' . $src, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $s->exec('PRAGMA busy_timeout = 8000');
    $tables = $s->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite\\_%' ESCAPE '\\' AND name <> 'migrations' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $dstTables = $dst->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    if (!$force) foreach (['pt_accounts', 'px_nodes', 'pt_orders'] as $t) if (in_array($t, $dstTables, true) && (int)$dst->query("SELECT COUNT(*) FROM `$t`")->fetchColumn() > 0)
        throw new RuntimeException("Bảng $t trong MySQL đã có dữ liệu — thêm --force để ghi đè.");
    $dst->exec('SET FOREIGN_KEY_CHECKS = 0');
    $dst->exec("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");   // chép nguyên id (kể cả 0), không bắt lỗi ngày/giờ rỗng như SQLite
    $done = []; $skip = [];
    try {
        foreach ($tables as $t) {
            if (!in_array($t, $dstTables, true)) { $skip[] = $t; continue; }
            $sc = array_column($s->query("PRAGMA table_info(\"$t\")")->fetchAll(), 'name');
            $dcInfo = $dst->query("SHOW COLUMNS FROM `$t`")->fetchAll();
            $dc = array_column($dcInfo, 'Field');
            $c = array_values(array_intersect($sc, $dc));
            if (!$c) { $skip[] = $t; continue; }
            $nullable = []; foreach ($dcInfo as $ci) $nullable[$ci['Field']] = $ci['Null'] === 'YES';
            $dst->exec("DELETE FROM `$t`");
            $cols = implode(',', array_map(fn($x) => "`$x`", $c));
            $one = '(' . implode(',', array_fill(0, count($c), '?')) . ')';
            $buf = []; $n = 0;
            $flush = function () use (&$buf, $dst, $t, $cols, $one) {
                if (!$buf) return;
                $st = $dst->prepare("INSERT INTO `$t` ($cols) VALUES " . implode(',', array_fill(0, count($buf), $one)));
                $st->execute(array_merge(...$buf)); $buf = [];
            };
            $dst->beginTransaction();
            foreach ($s->query('SELECT ' . implode(',', array_map(fn($x) => "\"$x\"", $c)) . " FROM \"$t\"") as $row) {
                $vals = [];
                foreach ($c as $k) { $v = $row[$k]; if ($v === null && !$nullable[$k]) $v = ''; $vals[] = $v; }   // SQLite lỏng hơn: NULL ở cột NOT NULL → chuỗi rỗng
                $buf[] = $vals; $n++;
                if (count($buf) >= 500) $flush();
            }
            $flush(); $dst->commit();
            $m = (int)$dst->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
            if ($m !== $n) throw new RuntimeException("Bảng $t: chép $n dòng nhưng MySQL có $m dòng.");
            $done[$t] = $n; $log("  $t: $n");
        }
    } catch (\Throwable $e) { if ($dst->inTransaction()) $dst->rollBack(); throw $e; }
    finally { $dst->exec('SET FOREIGN_KEY_CHECKS = 1'); }
    return ['tables' => $done, 'skipped' => $skip];
}
