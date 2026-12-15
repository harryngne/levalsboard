<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\ApiController;
use App\Http\Controllers\Controller;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\InterceptResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ điều khiển V1 xuất cấu hình đăng ký (Subscription) cho ứng dụng khách VPN (`Clash`, `SingBox`, `Shadowrocket`, `Surge`, `Stash`, `Loon`…).
 */
class SubscribeController extends Controller
{
    /**
     * Xử lý yêu cầu tải cấu hình đăng ký qua `/api/v1/client/subscribe?token=...` hoặc `/s/{token}`.
     */
    public function subscribe(Request $request, ?string $token = null): Response
    {
        $resolvedToken = strtolower(trim((string)($token ?: $request->query('token', ''))));
        if (!preg_match('/^[a-f0-9]{32}$/D', $resolvedToken)) {
            return new Response('Not found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        try {
            HookManager::call('subscribe.before', $request, $resolvedToken);
            $response = app(ApiController::class)->op($request, 'px_sub', ['token' => $resolvedToken], false);
            return HookManager::filter('subscribe.response', $response, $request, $resolvedToken);
        } catch (InterceptResponseException $e) {
            return $e->getResponse();
        }
    }
}
