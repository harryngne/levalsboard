<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Plugin\PluginConfigService;
use App\Services\Plugin\PluginManager;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Nhà cung cấp dịch vụ Plugin:
 *  - Đăng ký SPL PSR-4 Autoloader cho không gian tên `Plugin\*`
 *  - Đăng ký singleton `PluginConfigService` và `PluginManager`
 *  - Khởi chạy các plugin đang bật và đồng bộ lịch định kỳ `schedule()` của plugin.
 */
class PluginServiceProvider extends ServiceProvider
{
    /**
     * Đăng ký autoloader và các dịch vụ lõi của hệ thống Plugin vào container.
     */
    public function register(): void
    {
        PluginManager::registerAutoloader();

        $this->app->singleton(PluginConfigService::class, static fn() => new PluginConfigService());

        $this->app->singleton(PluginManager::class, static function ($app) {
            return new PluginManager($app->make(PluginConfigService::class));
        });

        $this->app->alias(PluginManager::class, 'plugin.manager');
        $this->app->alias(PluginConfigService::class, 'plugin.config');
    }

    /**
     * Khởi tạo danh sách plugin đang bật khi ứng dụng sẵn sàng và gắn tác vụ định kỳ của từng plugin.
     */
    public function boot(): void
    {
        try {
            /** @var PluginManager $manager */
            $manager = $this->app->make(PluginManager::class);
            $manager->initializeEnabledPlugins();

            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) use ($manager): void {
                foreach ($manager->getBootedPlugins() as $plugin) {
                    try {
                        $plugin->schedule($schedule);
                    } catch (Throwable $e) {
                        error_log('[plugin:schedule] ' . $plugin->getPluginCode() . ': ' . $e->getMessage());
                    }
                }
            });
        } catch (Throwable $e) {
            // Không chặn quá trình khởi động ứng dụng hoặc lệnh artisan migrate khi CSDL chưa khởi tạo
            error_log('[PluginServiceProvider] ' . $e->getMessage());
        }
    }
}
