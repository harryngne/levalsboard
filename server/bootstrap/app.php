<?php

use App\Exceptions\Handler as VpnExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Sau Cloudflare / nginx: tin header X-Forwarded-* để biết HTTPS và IP thật
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '127.0.0.1'));
        // Cookie do trang vỏ (JS) đặt — không mã hoá; riêng cookie phiên bắt buộc mã hoá nếu SESSION_DRIVER=cookie
        $cookieExcept = ['sg_shell', 'll_lang'];
        if (strtolower((string)env('SESSION_DRIVER', 'file')) !== 'cookie') {
            $cookieExcept[] = env('SESSION_COOKIE', 'vpn_session');
        }
        $middleware->encryptCookies(except: $cookieExcept);
        // 2.2.1: cookie phiên dạng thường (đọc được cookie mã hoá cũ), bỏ cookie XSRF-TOKEN + header nhận diện
        $middleware->web(replace: [\Illuminate\Cookie\Middleware\EncryptCookies::class => \App\Http\Middleware\EncryptCookies::class]);
        $middleware->web(append: [\App\Http\Middleware\InitializePlugins::class]);
        $middleware->prepend(\App\Http\Middleware\HideStack::class);
        // 11.19: tên miền link đăng ký / panel cho node chỉ phục vụ /s/… và API node — còn lại trang lỗi trung tính
        $middleware->prepend(\App\Http\Middleware\ServiceHostGuard::class);
        // Mở thẳng địa chỉ API trên trình duyệt mà bị từ chối → trang lỗi đẹp thay cho JSON thô
        $middleware->append(\App\Http\Middleware\BrowserApiPage::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->report(function (\Throwable $e): bool {
            try {
                \Illuminate\Support\Facades\Log::error($e->getMessage(), ['exception' => $e]);
            } catch (\Throwable $_) {
                error_log('[vpn] ' . get_class($e) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            }
            if (function_exists('vpnAlertException')) vpnAlertException($e);   // báo lỗi 500 về Telegram admin (chống spam)
            return false;
        });
        $exceptions->render(function (\Throwable $e, Request $request) {
            return VpnExceptionHandler::render($e, $request);
        });
    })->create();
