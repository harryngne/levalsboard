<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\PaymentService;
use App\Services\Plugin\PluginManager;
use Illuminate\Support\ServiceProvider;

/**
 * Nhà cung cấp dịch vụ Cổng thanh toán (`PaymentService`), tích hợp các cổng mặc định và cổng từ hệ thống Plugin.
 */
class PaymentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PaymentService::class, static function ($app) {
            return new PaymentService($app->make(PluginManager::class));
        });

        $this->app->alias(PaymentService::class, 'vpn.payment');
    }

    public function boot(): void
    {
        //
    }
}
