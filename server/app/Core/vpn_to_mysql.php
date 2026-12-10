<?php
/* Levals VPN · chép toàn bộ dữ liệu từ SQLite sang MySQL/MariaDB (lệnh `artisan vpn:to-mysql`, dùng bởi deploy/to-mysql.sh).
 * Khôi phục từ vpn_import.php: commit db0d3c7 xoá nhầm hàm này cùng công cụ import Sweetgram → lệnh chuyển MySQL lỗi "undefined function". */
declare(strict_types=1);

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
