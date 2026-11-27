<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Nhà cung cấp dịch vụ tự động gắn các lớp Model Observer (`App\Observers\*`) vào các Eloquent Model tương ứng (`App\Models\*`).
 */
class ObserverServiceProvider extends ServiceProvider
{
    /**
     * Danh sách ánh xạ Model => Observer chuẩn trong hệ thống.
     *
     * @var array<string, string>
     */
    private const MODEL_OBSERVERS = [
        'App\\Models\\PxUser' => 'App\\Observers\\PxUserObserver',
        'App\\Models\\User' => 'App\\Observers\\UserObserver',
        'App\\Models\\PtAccount' => 'App\\Observers\\PtAccountObserver',
        'App\\Models\\PxNode' => 'App\\Observers\\PxNodeObserver',
        'App\\Models\\Server' => 'App\\Observers\\ServerObserver',
        'App\\Models\\PtOrder' => 'App\\Observers\\PtOrderObserver',
        'App\\Models\\Order' => 'App\\Observers\\OrderObserver',
        'App\\Models\\PtPlan' => 'App\\Observers\\PtPlanObserver',
        'App\\Models\\Plan' => 'App\\Observers\\PlanObserver',
        'App\\Models\\PtTicket' => 'App\\Observers\\PtTicketObserver',
        'App\\Models\\Ticket' => 'App\\Observers\\TicketObserver',
        'App\\Models\\Plugin' => 'App\\Observers\\PluginObserver',
    ];

    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        foreach (self::MODEL_OBSERVERS as $modelClass => $observerClass) {
            try {
                if (class_exists($modelClass) && class_exists($observerClass) && method_exists($modelClass, 'observe')) {
                    $modelClass::observe($observerClass);
                }
            } catch (Throwable $e) {
                error_log("[ObserverServiceProvider] Không thể gắn {$observerClass}: " . $e->getMessage());
            }
        }
    }
}
