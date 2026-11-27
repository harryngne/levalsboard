<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\ProtocolInterface;
use App\Xb\Subscriber;
use Illuminate\Support\ServiceProvider;
use ReflectionClass;
use Throwable;

/**
 * Nhà cung cấp dịch vụ quản lý danh sách các giao thức định dạng đăng ký (Clash, ClashMeta, SingBox, Shadowrocket, Surge, Loon, Stash…).
 */
class ProtocolServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('vpn.protocols', static function (): array {
            $protocols = [];
            $dir = app_path('Protocols');
            if (is_dir($dir)) {
                foreach (glob($dir . '/*.php') ?: [] as $file) {
                    $class = 'App\\Protocols\\' . basename($file, '.php');
                    if (!class_exists($class)) {
                        continue;
                    }
                    $ref = new ReflectionClass($class);
                    if (!$ref->isAbstract() && (!interface_exists(ProtocolInterface::class) || $ref->implementsInterface(ProtocolInterface::class))) {
                        $protocols[] = $class;
                    }
                }
            }

            if (empty($protocols) && class_exists(Subscriber::class)) {
                $protocols = Subscriber::classes();
            }

            return $protocols;
        });
    }

    public function boot(): void
    {
        // Làm nóng danh sách lớp giao thức một lần khi khởi động worker để giảm độ trễ cho yêu cầu /s/{token}
        try {
            if (class_exists(Subscriber::class)) {
                Subscriber::classes();
            }
        } catch (Throwable) {
        }
    }
}
