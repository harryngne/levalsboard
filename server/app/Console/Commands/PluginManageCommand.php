<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Plugin\PluginManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Lệnh quản lý vòng đời plugin qua giao diện dòng lệnh CLI:
 * hỗ trợ liệt kê, cài đặt, gỡ cài đặt, bật, tắt, nâng cấp và xoá gói plugin.
 */
class PluginManageCommand extends Command
{
    protected $signature = 'plugin:manage
        {action=list : Thao tác thực hiện (list | install | uninstall | enable | disable | update | delete)}
        {code? : Mã định danh plugin (vd: telegram, epay, welcome_gift)}';

    protected $description = 'Quản lý danh sách và vòng đời các plugin của hệ thống Levals VPN';

    public function handle(PluginManager $pluginManager): int
    {
        $action = strtolower(trim((string)$this->argument('action')));
        $code = trim((string)($this->argument('code') ?? ''));

        if ($action === 'list') {
            $plugins = $pluginManager->listAll();
            if (empty($plugins)) {
                $this->info('Không tìm thấy plugin nào trong plugins-core/ hoặc plugins/.');
                return self::SUCCESS;
            }

            $rows = array_map(static fn(array $p) => [
                $p['code'],
                $p['name'],
                $p['type'],
                $p['version'] . ($p['need_upgrade'] ? ' -> ' . $p['local_version'] : ''),
                $p['is_core'] ? 'Lõi (core)' : 'Mở rộng',
                $p['is_installed'] ? 'Đã cài' : 'Chưa cài',
                $p['is_enabled'] ? 'Đang bật' : 'Đang tắt',
            ], $plugins);

            $this->table(['Mã (Code)', 'Tên Plugin', 'Nhóm', 'Phiên bản', 'Nguồn', 'Cài đặt', 'Trạng thái'], $rows);
            return self::SUCCESS;
        }

        if ($code === '') {
            $this->error("Thao tác '{$action}' yêu cầu cung cấp mã plugin (code).");
            return self::FAILURE;
        }

        try {
            switch ($action) {
                case 'install':
                    $pluginManager->install($code);
                    $this->info("Đã cài đặt thành công plugin '{$code}'.");
                    break;
                case 'uninstall':
                    $pluginManager->uninstall($code);
                    $this->info("Đã gỡ cài đặt plugin '{$code}'.");
                    break;
                case 'enable':
                    $pluginManager->enable($code);
                    $this->info("Đã bật kích hoạt plugin '{$code}'.");
                    break;
                case 'disable':
                    $pluginManager->disable($code);
                    $this->info("Đã tắt plugin '{$code}'.");
                    break;
                case 'update':
                case 'upgrade':
                    $pluginManager->update($code);
                    $this->info("Đã cập nhật plugin '{$code}' lên phiên bản mới nhất.");
                    break;
                case 'delete':
                    $pluginManager->delete($code);
                    $this->info("Đã xoá gói plugin '{$code}' khỏi thư mục plugins/.");
                    break;
                default:
                    $this->error("Thao tác '{$action}' không hợp lệ. Hỗ trợ: list, install, uninstall, enable, disable, update, delete.");
                    return self::FAILURE;
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Lỗi: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
