<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $GLOBALS['CFG'] = config('vpn');
        // 2.0 · Bảng điều khiển Horizon nằm dưới đường dẫn quản trị (như Xboard: <secure_path>/horizon) — đổi đường dẫn quản trị thì khởi động lại
        if (class_exists(\Laravel\Horizon\Horizon::class) && !env('HORIZON_PATH')) {
            try { $p = function_exists('adminPath') ? adminPath() : 'admin'; } catch (\Throwable $e) { $p = 'admin'; }
            config(['horizon.path' => trim($p, '/') . '/horizon']);
        }
    }

    public function boot(): void
    {
        // Cấu hình cho phần logic chung (đọc qua "global $CFG"). Chạy 1 lần cho mỗi tiến trình Octane.
        $GLOBALS['CFG'] = config('vpn');
        $GLOBALS['__rq'] = $GLOBALS['__rq'] ?? [];
        // Chỉ tài khoản admin cổng khách (đã đăng nhập) xem được Horizon
        if (class_exists(\Laravel\Horizon\Horizon::class)) {
            // Chạy bằng FrankenPHP: PHP_BINARY là file frankenphp → tiến trình con của Horizon phải gọi "frankenphp php-cli artisan …"
            if (str_contains(basename(PHP_BINARY), 'frankenphp')) {
                \Laravel\Horizon\SupervisorCommandString::$command = 'exec @php php-cli artisan horizon:supervisor';
                \Laravel\Horizon\WorkerCommandString::$command = 'exec @php php-cli artisan horizon:work';
            }
            \Laravel\Horizon\Horizon::auth(function ($request) {
                try { return function_exists('ptAdminSession') && ptAdminSession($request); } catch (\Throwable $e) { return false; }
            });
        }
    }
}
