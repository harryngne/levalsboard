<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Người dùng mở thẳng một địa chỉ API trên trình duyệt (webhook thanh toán, API node, /api/v1/…) mà bị từ chối
 * → trả trang lỗi đẹp (resources/views/errors/page.blade.php) thay cho JSON thô. Máy gọi API (node, cổng thanh toán, app) không bị ảnh hưởng:
 * chỉ áp dụng cho yêu cầu điều hướng của trình duyệt (Sec-Fetch-Mode: navigate, hoặc Accept: text/html khi không có Sec-Fetch).
 */
class BrowserApiPage
{
    public function handle(Request $request, Closure $next): Response
    {
        $res = $next($request);
        if ($res->getStatusCode() < 400 || !self::isNavigation($request) || !preg_match('#^(api/|api\.php|v1/)#', ltrim($request->path(), '/'))) return $res;
        $ct = (string)$res->headers->get('Content-Type', '');
        if (stripos($ct, 'json') === false && stripos($ct, 'text/plain') === false) return $res;
        $code = in_array($res->getStatusCode(), [401, 403, 404, 405, 410, 429, 500, 502, 503], true) ? $res->getStatusCode() : 400;
        if ($code === 429 || $code >= 500) return ServiceHostGuard::page($code)->setStatusCode($code);
        $page = response()->view('errors.page', ['code' => $code, 'api' => true], $code, [
            'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY',
        ]);
        foreach (['Allow', 'Retry-After'] as $h) if ($res->headers->has($h)) $page->headers->set($h, (string)$res->headers->get($h));
        return $page;
    }

    public static function isNavigation(Request $r): bool
    {
        $mode = strtolower((string)$r->headers->get('Sec-Fetch-Mode', ''));
        if ($mode !== '') return $mode === 'navigate' && strtolower((string)$r->headers->get('Sec-Fetch-Dest', 'document')) === 'document';
        return $r->headers->get('X-Sg-App') !== '1' && str_starts_with(strtolower((string)$r->headers->get('Accept', '')), 'text/html');
    }
}
