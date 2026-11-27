<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use Illuminate\Console\Command;

/**
 * Lệnh kiểm tra và liệt kê toàn bộ các Action Hook và Filter Hook đang được các plugin đăng ký.
 */
class HookListCommand extends Command
{
    protected $signature = 'hook:list
        {--type= : Lọc theo loại hook (action hoặc filter)}
        {--search= : Tìm kiếm theo tên hook}';

    protected $description = 'Hiển thị danh sách tất cả các hook & filter đang hoạt động từ hệ thống plugin';

    public function handle(PluginManager $pluginManager): int
    {
        $pluginManager->initializeEnabledPlugins();
        $all = HookManager::listHooks();

        $typeFilter = strtolower(trim((string)$this->option('type')));
        $keyword = strtolower(trim((string)$this->option('search')));

        $rows = array_merge($all['actions'] ?? [], $all['filters'] ?? []);
        if ($typeFilter !== '') {
            $rows = array_values(array_filter($rows, static fn(array $r) => $r['type'] === $typeFilter));
        }
        if ($keyword !== '') {
            $rows = array_values(array_filter(
                $rows,
                static fn(array $r) => str_contains(strtolower((string)$r['hook']), $keyword)
                    || str_contains(strtolower((string)$r['listener']), $keyword)
            ));
        }

        if (empty($rows)) {
            $this->info('Hiện chưa có hook nào được đăng ký khớp điều kiện lọc.');
            return self::SUCCESS;
        }

        $tableRows = array_map(static fn(array $r) => [
            $r['hook'],
            strtoupper((string)$r['type']),
            (string)$r['priority'],
            $r['listener'],
        ], $rows);

        $this->table(['Tên Hook', 'Loại', 'Độ ưu tiên', 'Hàm xử lý (Listener)'], $tableRows);
        $this->info('Tổng cộng: ' . count($tableRows) . ' listener đang hoạt động.');

        return self::SUCCESS;
    }
}
