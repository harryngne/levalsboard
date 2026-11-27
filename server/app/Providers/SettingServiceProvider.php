<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\LandingService;
use App\Services\PaymentService;
use App\Services\SettingService;
use App\Services\ThemeService;
use Illuminate\Support\ServiceProvider;

/**
 * Nhà cung cấp dịch vụ Cài đặt hệ thống, Trang giới thiệu (`LandingService`) và Giao diện Cổng khách hàng (`ThemeService`).
 */
class SettingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(LandingService::class, static fn() => new LandingService());
        $this->app->singleton(ThemeService::class, static fn() => new ThemeService());

        $this->app->singleton(SettingService::class, static function ($app) {
            return new SettingService(
                $app->make(LandingService::class),
                $app->make(ThemeService::class),
                $app->make(PaymentService::class),
            );
        });

        $this->app->alias(SettingService::class, 'vpn.settings');
    }

    public function boot(): void
    {
        //
    }
}
