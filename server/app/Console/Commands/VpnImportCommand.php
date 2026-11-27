<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Throwable;

/**
 * Lệnh nhập dữ liệu VPN từ tệp cơ sở dữ liệu SQLite cũ sang cơ sở dữ liệu hiện tại.
 */
class VpnImportCommand extends Command
{
    protected $signature = 'vpn:import
        {src : Đường dẫn tệp SQLite nguồn cần nhập}
        {--uploads= : Thư mục chứa tệp tải lên của cổng khách cần sao chép}
        {--force : Xoá sạch dữ liệu VPN hiện có trước khi nhập}';

    protected $description = 'Nhập dữ liệu tài khoản, gói cước, node và cài đặt từ tệp SQLite cũ';

    public function handle(): int
    {
        $src = (string)$this->argument('src');
        if (!is_file($src)) {
            $this->error("Không tìm thấy tệp nguồn: {$src}");
            return self::FAILURE;
        }

        try {
            $res = vpnImport($src, (string)$this->option('uploads'), (bool)$this->option('force'));
            foreach (($res['tables'] ?? []) as $table => $rows) {
                $this->line(sprintf('  %-24s %d dòng', (string)$table, (int)$rows));
            }
            $this->info(sprintf(
                'Hoàn tất nhập dữ liệu · Cài đặt: %d khoá · Tệp ảnh: %d tệp',
                (int)($res['settings'] ?? 0),
                (int)($res['files'] ?? 0)
            ));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Lỗi khi nhập dữ liệu: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
