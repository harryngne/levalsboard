<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\QueueMonitorService;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Nhà cung cấp dịch vụ Laravel Horizon & Giám sát hàng đợi:
 *  - Cấu hình đường dẫn động `<admin_path>/horizon`, quyền truy cập chỉ dành cho quản trị viên cổng khách
 *  - Tương thích thực thi tiến trình con khi chạy dưới máy chủ FrankenPHP.
 */
class HorizonServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(QueueMonitorService::class, static fn() => new QueueMonitorService());

        if (class_exists(\Laravel\Horizon\Horizon::class) && !env('HORIZON_PATH')) {
            try {
                $adm = function_exists('adminPath') ? adminPath() : 'admin';
            } catch (Throwable) {
                $adm = 'admin';
            }
            config(['horizon.path' => trim($adm, '/') . '/horizon']);
        }
    }

    public function boot(): void
    {
        if (!class_exists(\Laravel\Horizon\Horizon::class)) {
            return;
        }

        if (str_contains(basename(PHP_BINARY), 'frankenphp')) {
            \Laravel\Horizon\SupervisorCommandString::$command = 'exec @php php-cli artisan horizon:supervisor';
            \Laravel\Horizon\WorkerCommandString::$command = 'exec @php php-cli artisan horizon:work';
        }

        \Laravel\Horizon\Horizon::auth(static function ($request): bool {
            try {
                return function_exists('ptAdminSession') && ptAdminSession($request);
            } catch (Throwable) {
                return false;
            }
        });
    }
}
