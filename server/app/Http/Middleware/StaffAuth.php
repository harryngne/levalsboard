<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\SessionBag;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware xác thực quyền Nhân viên hỗ trợ (`role = 'staff'` hoặc `role = 'admin'`).
 */
class StaffAuth
{
    public function handle(Request $request, Closure $next): Response
    {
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

        $role = (string)($account['role'] ?? 'user');
        if (!in_array($role, ['staff', 'admin'], true)) {
            $msg = function_exists('srvT') ? srvT('Chỉ nhân viên hỗ trợ mới dùng được.') : 'Chỉ nhân viên hỗ trợ mới dùng được.';
            return new JsonResponse([
                'error' => ['code' => 'forbidden', 'message' => $msg],
            ], 403, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $request->attributes->set('pt_account', $account);

        return $next($request);
    }
}
