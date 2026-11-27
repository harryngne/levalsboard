<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Lệnh tạo bản sao lưu an toàn cho cơ sở dữ liệu hiện tại (hỗ trợ cả SQLite lẫn MySQL),
 * tự động nén Gzip và dọn các bản sao lưu cũ vượt quá giới hạn lưu trữ.
 */
class BackupDatabaseCommand extends Command
{
    protected $signature = 'backup:database
        {--path= : Thư mục lưu tệp sao lưu (mặc định storage/app/backups)}
        {--keep=7 : Số lượng bản sao lưu gần nhất được giữ lại}';

    protected $description = 'Tạo bản sao lưu nén cho cơ sở dữ liệu (SQLite hoặc MySQL) và xoá bản cũ quá hạn';

    public function handle(): int
    {
        $backupDir = trim((string)$this->option('path')) ?: storage_path('app/backups');
        $keep = max(1, (int)$this->option('keep'));

        try {
            File::ensureDirectoryExists($backupDir, 0750, true);
            $stamp = gmdate('Ymd_His');
            $isMysql = function_exists('isMysql') ? isMysql() : ((string)config('database.default') === 'mysql');

            if ($isMysql) {
                $outputFile = $this->backupMysql($backupDir, $stamp);
            } else {
                $outputFile = $this->backupSqlite($backupDir, $stamp);
            }

            $this->pruneOldBackups($backupDir, $keep);

            $bytes = is_file($outputFile) ? (int)filesize($outputFile) : 0;
            $sizeKb = number_format($bytes / 1024, 1);
            if (function_exists('adminLog')) {
                adminLog('backup_database', basename($outputFile) . " ({$sizeKb} KB)");
            }

            $this->info("Đã sao lưu CSDL thành công: {$outputFile} ({$sizeKb} KB)");
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Sao lưu cơ sở dữ liệu thất bại: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    /**
     * Sao lưu nóng tệp SQLite bằng lệnh `VACUUM INTO` (an toàn ngay cả khi WAL đang ghi) rồi nén `.gz`.
     */
    protected function backupSqlite(string $backupDir, string $stamp): string
    {
        global $CFG;
        $sqlitePath = (string)($CFG['sqlite_path'] ?? config('database.connections.sqlite.database'));
        if ($sqlitePath === '' || !is_file($sqlitePath)) {
            throw new RuntimeException("Không tìm thấy tệp CSDL SQLite tại: {$sqlitePath}");
        }

        $rawDest = $backupDir . "/vpn_sqlite_{$stamp}.sqlite";
        try {
            $pdo = function_exists('db') ? db() : DB::connection('sqlite')->getPdo();
            $quoted = $pdo->quote($rawDest);
            $pdo->exec("VACUUM INTO {$quoted}");
        } catch (Throwable) {
            if (!@copy($sqlitePath, $rawDest)) {
                throw new RuntimeException('Không thể tạo bản sao tệp SQLite.');
            }
        }

        return $this->compressFileIfPossible($rawDest);
    }

    /**
     * Sao lưu toàn bộ cấu trúc bảng và dữ liệu MySQL bằng PDO thuần (không phụ thuộc nhị phân mysqldump bên ngoài).
     */
    protected function backupMysql(string $backupDir, string $stamp): string
    {
        $sqlDest = $backupDir . "/vpn_mysql_{$stamp}.sql";
        $pdo = function_exists('db') ? db() : DB::connection('mysql')->getPdo();

        $fh = fopen($sqlDest, 'wb');
        if (!is_resource($fh)) {
            throw new RuntimeException("Không thể mở tệp ghi sao lưu tại: {$sqlDest}");
        }

        try {
            fwrite($fh, "-- Levals VPN Database Backup (UTC: " . gmdate('c') . ")\n");
            fwrite($fh, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");

            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($tables as $table) {
                $tName = '`' . str_replace('`', '``', (string)$table) . '`';
                $createRow = $pdo->query("SHOW CREATE TABLE {$tName}")->fetch(PDO::FETCH_NUM);
                $createSql = $createRow[1] ?? '';

                fwrite($fh, "DROP TABLE IF EXISTS {$tName};\n{$createSql};\n\n");

                $stmt = $pdo->query("SELECT * FROM {$tName}");
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $vals = [];
                    foreach ($row as $val) {
                        $vals[] = $val === null ? 'NULL' : $pdo->quote((string)$val);
                    }
                    fwrite($fh, "INSERT INTO {$tName} VALUES (" . implode(',', $vals) . ");\n");
                }
                fwrite($fh, "\n");
            }

            fwrite($fh, "SET FOREIGN_KEY_CHECKS = 1;\n");
        } finally {
            fclose($fh);
        }

        return $this->compressFileIfPossible($sqlDest);
    }

    /**
     * Nén tệp sao lưu bằng Gzip theo luồng để tiết kiệm dung lượng đĩa.
     */
    protected function compressFileIfPossible(string $filePath): string
    {
        if (!function_exists('gzopen')) {
            return $filePath;
        }

        $gzPath = $filePath . '.gz';
        $in = @fopen($filePath, 'rb');
        $out = @gzopen($gzPath, 'wb6');
        if (!is_resource($in) || $out === false) {
            if (is_resource($in)) {
                fclose($in);
            }
            return $filePath;
        }

        while (!feof($in)) {
            $buf = fread($in, 65536);
            if ($buf === false) {
                break;
            }
            gzwrite($out, $buf);
        }

        fclose($in);
        gzclose($out);
        @unlink($filePath);

        return $gzPath;
    }

    /**
     * Giữ lại `$keep` tệp sao lưu mới nhất và xoá các tệp cũ hơn.
     */
    protected function pruneOldBackups(string $backupDir, int $keep): void
    {
        $files = glob($backupDir . '/vpn_*') ?: [];
        if (count($files) <= $keep) {
            return;
        }

        usort($files, static fn(string $a, string $b) => ((int)@filemtime($b)) <=> ((int)@filemtime($a)));
        foreach (array_slice($files, $keep) as $oldFile) {
            if (is_file($oldFile)) {
                @unlink($oldFile);
            }
        }
    }
}
