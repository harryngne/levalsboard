<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 11.19 · Tên miền dịch vụ (link đăng ký px_sub_url, địa chỉ panel cho node px_panel_url) chỉ phục vụ đúng việc của nó:
 * /s/<mã>, API của Xboard-Node (/api/v1|v2/server/…) và webhook cổng khách. Mọi đường dẫn khác → trang lỗi trung tính
 * (không lộ app Sweetgram, không có nút về trang chủ Sweetgram), đúng mã HTTP.
 * Không bao giờ khoá: tên miền chính (APP_URL), tên miền cổng khách (pt_host), tên miền API (VPN_API_HOST)
 * và tên miền admin đang dùng (settings.admin_host — ghi lại mỗi khi mở trang quản trị / lưu cài đặt proxy).
 */
class ServiceHostGuard
{
    private const ALLOW = '#^([a-z0-9][a-z0-9_-]{0,31}/[a-f0-9]{32}|api/v1/client/subscribe|api/v[12]/server/[A-Za-z]+(/[a-z]+)?|api/pt/hook/[a-z0-9]+|api/(?:pt/)?lic/(?:tg/[a-f0-9]{32}|paypal/return|hook/[a-z0-9]+)|api/pt/tg/[a-f0-9]{32}|up)$#';
    private static array $cache = [0, []];

    public static function hosts(): array
    {
        [$at, $hosts] = self::$cache;
        if (time() - $at < 30) return $hosts;   // Octane: process sống lâu → làm mới mỗi 30 giây
        $hosts = [];
        try {
            $keep = array_filter([
                strtolower((string)parse_url((string)env('APP_URL', ''), PHP_URL_HOST)),
                strtolower(trim((string)setting('pt_host', ''))),
                strtolower(trim((string)env('VPN_API_HOST', env('LOCKET_API_HOST', '')))),
                strtolower(trim((string)setting('admin_host', ''))),
            ]);
            foreach (['px_sub_url', 'px_panel_url'] as $k) foreach (explode(',', (string)setting($k, '')) as $u) {   // 1.9.10: nhiều tên miền sub, có mẫu [1-9] / [uuid]
                // mẫu [số-số] / [uuid] → chỗ giữ chỗ để parse_url đọc được, rồi đổi thành biểu thức chính quy
                $u2 = preg_replace_callback('/\[(\d+-\d+|uuid)\]/i', fn($m) => strtolower($m[1]) === 'uuid' ? 'qquuidqq' : 'qqnumqq', trim($u));
                $h = strtolower((string)parse_url($u2, PHP_URL_HOST));
                if ($h === '' || in_array($h, $keep, true)) continue;
                $hosts[] = str_contains($h, 'qq') ? '#^' . str_replace(['qquuidqq', 'qqnumqq'], ['[a-f0-9]{32}', '\d+'], preg_quote($h, '#')) . '$#' : $h;
            }
        } catch (\Throwable $e) { $hosts = []; }
        self::$cache = [time(), $hosts];
        return $hosts;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $host = strtolower($request->getHost());
        $hit = false; foreach (self::hosts() as $h) if ($h === $host || ($h[0] === '#' && @preg_match($h, $host))) { $hit = true; break; }
        if (!$hit) return $next($request);
        if (preg_match(self::ALLOW, trim($request->path(), '/'))) return $next($request);
        return self::page(404);
    }

    /** Trang lỗi trung tính cho tên miền dịch vụ (tên hiển thị = tên hồ sơ sub / cổng khách) */
    public static function page(int $code): Response
    {
        $brand = 'Service';
        try { $brand = function_exists('pxSubName') ? pxSubName() : $brand; } catch (\Throwable $e) {}
        return response()->view('errors.page', ['code' => $code, 'brand' => $brand, 'home' => ''], $code, [
            'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
