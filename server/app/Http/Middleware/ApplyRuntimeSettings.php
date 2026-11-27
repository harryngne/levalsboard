<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\SessionBag;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Middleware khởi tạo môi trường thời gian chạy cho mỗi yêu cầu HTTP (an toàn trên tiến trình dài hạn Laravel Octane):
 *  - Làm mới bộ nhớ đệm theo yêu cầu `$GLOBALS['__rq']` và tăng `$GLOBALS['__rqid']`
 *  - Đồng bộ `$_SERVER` / `$_SESSION` cho các hàm lõi dùng chung
 *  - Áp dụng tên ứng dụng động từ bảng `settings`.
 */
class ApplyRuntimeSettings
{
    public function handle(Request $request, Closure $next): Response
    {
        $GLOBALS['CFG'] = config('vpn');
        $GLOBALS['__rq'] = [];
        $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;
        $GLOBALS['__cache_off'] = false;

        $server = $request->server->all();
        foreach ($request->headers->all() as $headerName => $values) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', (string)$headerName))] = $values[0] ?? '';
        }
        $server['REMOTE_ADDR'] = $server['REMOTE_ADDR'] ?? $request->server('REMOTE_ADDR', '0.0.0.0');
        if ($request->isSecure()) {
            $server['HTTPS'] = 'on';
        }
        $_SERVER = $server;

        if ($request->hasSession()) {
            $_SESSION = new SessionBag($request->session());
        }

        try {
            if (function_exists('ptTitle')) {
                $siteTitle = trim(ptTitle());
                if ($siteTitle !== '') {
                    config(['app.name' => $siteTitle]);
                }
            }
        } catch (Throwable) {
        }

        return $next($request);
    }
}
