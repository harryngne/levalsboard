<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\SessionBag;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware xác thực người dùng Cổng khách hàng đã đăng nhập và tài khoản đang ở trạng thái hoạt động.
 */
class PortalAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (function_exists('ptOn') && !ptOn()) {
            $msg = function_exists('srvT') ? srvT('Cổng khách hàng đang tắt.') : 'Cổng khách hàng đang tắt.';
            return new JsonResponse([
                'error' => ['code' => 'not_found', 'message' => $msg],
            ], 404, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $GLOBALS['__rq'] ??= [];
        if ($request->hasSession() && !(($_SESSION ?? null) instanceof SessionBag)) {
            $_SESSION = new SessionBag($request->session());
        }

        $account = function_exists('ptMe') ? ptMe() : null;
        if (!is_array($account) || empty($account['id'])) {
            $msg = function_exists('srvT') ? srvT('Bạn cần đăng nhập.') : 'Bạn cần đăng nhập.';
            return new JsonResponse([
                'error' => ['code' => 'pt_auth', 'message' => $msg],
            ], 401, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if (($account['status'] ?? 'active') !== 'active') {
            $reason = !empty($account['ban_reason']) ? ': ' . $account['ban_reason'] : '.';
            $msg = (function_exists('srvT') ? srvT('Tài khoản đã bị khoá') : 'Tài khoản đã bị khoá') . $reason;
            return new JsonResponse([
                'error' => ['code' => 'banned', 'message' => $msg],
            ], 403, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $request->attributes->set('pt_account', $account);

        return $next($request);
    }
}
