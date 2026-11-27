<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\SessionBag;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Middleware xác thực quyền Quản trị viên (tài khoản cổng khách đang hoạt động có `role = 'admin'`).
 */
class AdminAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $GLOBALS['__rq'] ??= [];
        if ($request->hasSession() && !(($_SESSION ?? null) instanceof SessionBag)) {
            $_SESSION = new SessionBag($request->session());
        }

        $isAdmin = false;
        if (function_exists('ptAdminActor') && ptAdminActor() !== null) {
            $isAdmin = true;
        } elseif (function_exists('ptAdminSession') && ptAdminSession($request)) {
            $isAdmin = true;
        }

        if (!$isAdmin) {
            $msg = function_exists('srvT')
                ? srvT('Chỉ quản trị viên mới dùng được chức năng này.')
                : 'Chỉ quản trị viên mới dùng được chức năng này.';

            return new JsonResponse([
                'error' => [
                    'code' => 'forbidden',
                    'message' => $msg,
                ],
            ], 403, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if (function_exists('ptMe')) {
            $me = ptMe();
            if (is_array($me)) {
                $request->attributes->set('pt_account', $me);
            }
        }

        return $next($request);
    }
}
