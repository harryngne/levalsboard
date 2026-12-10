<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Lệnh chuyển đổi toàn bộ dữ liệu từ cơ sở dữ liệu SQLite sang MySQL/MariaDB.
 */
class VpnToMysqlCommand extends Command
{
    protected $signature = 'vpn:to-mysql
        {--src= : Đường dẫn tệp SQLite nguồn (mặc định đọc từ cấu hình sqlite)}
        {--force : Ghi đè dữ liệu đang có trong MySQL}';

    protected $description = 'Chuyển đổi cơ sở dữ liệu từ SQLite sang MySQL';

    public function handle(): int
    {
        $src = (string)($this->option('src') ?: config('database.connections.sqlite.database'));
        if (!is_file($src)) {
            $this->error("Không tìm thấy tệp SQLite nguồn: {$src}");
            return self::FAILURE;
        }

        config(['database.default' => 'mysql']);
        DB::purge('mysql');

        try {
            $pdo = DB::connection('mysql')->getPdo();
        } catch (Throwable $e) {
            $this->error('Không kết nối được MySQL: ' . $e->getMessage());
            return self::FAILURE;
        }

        $this->info('1) Khởi tạo cấu trúc bảng trên MySQL (migrate)…');
        $code = Artisan::call('migrate', ['--force' => true, '--database' => 'mysql']);
        $out = trim(Artisan::output());
        if ($out !== '') {
            $this->line($out);
        }
        if ($code !== 0) {
            $this->error('Thực thi migrate trên MySQL thất bại.');
            return self::FAILURE;
        }

        $this->info("2) Sao chép dữ liệu từ {$src} sang MySQL…");
        try {
            require_once app_path('Core/vpn_to_mysql.php');
            $res = vpnToMysql($src, $pdo, (bool)$this->option('force'), fn(string $msg) => $this->line($msg));
        } catch (Throwable $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $tables = (array)($res['tables'] ?? []);
        $skipped = (array)($res['skipped'] ?? []);
        $this->info(
            'Hoàn tất: ' . count($tables) . ' bảng, ' . array_sum($tables) . ' dòng.'
            . (!empty($skipped) ? ' Bỏ qua: ' . implode(', ', $skipped) : '')
        );
        $this->line('Bước tiếp theo: đặt VPN_DB=mysql trong tệp .env rồi khởi động lại dịch vụ.');

        return self::SUCCESS;
    }
}
