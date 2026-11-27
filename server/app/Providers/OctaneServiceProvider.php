<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Nhà cung cấp dịch vụ đảm bảo tính cô lập trạng thái giữa các yêu cầu trên tiến trình dài hạn Laravel Octane:
 *  - Xoá sạch biến toàn cục theo yêu cầu (`$GLOBALS['__rq']`, `ADMIN_ACTOR`) mỗi khi bắt đầu hoặc kết thúc yêu cầu
 *  - Khởi tạo lại danh sách hook của các plugin đang bật mà không gây rò rỉ bộ nhớ.
 */
class OctaneServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if (!class_exists(\Laravel\Octane\Events\RequestReceived::class)) {
            return;
        }

        Event::listen(\Laravel\Octane\Events\RequestReceived::class, function ($event): void {
            $GLOBALS['CFG'] = config('vpn');
            $GLOBALS['__rq'] = [];
            $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;
            $GLOBALS['__cache_off'] = false;
            unset($GLOBALS['ADMIN_ACTOR'], $GLOBALS['__xb_uid']);

            try {
                if ($event->sandbox->bound(PluginManager::class)) {
                    $event->sandbox->make(PluginManager::class)->initializeEnabledPlugins();
                }
            } catch (Throwable) {
            }
        });

        if (class_exists(\Laravel\Octane\Events\RequestTerminated::class)) {
            Event::listen(\Laravel\Octane\Events\RequestTerminated::class, static function (): void {
                $GLOBALS['__rq'] = [];
                unset($GLOBALS['ADMIN_ACTOR'], $GLOBALS['__xb_uid']);
                HookManager::reset();
            });
        }
    }
}
