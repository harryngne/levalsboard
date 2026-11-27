<?php

declare(strict_types=1);

namespace App\Http\Controllers\V1\Guest;

use App\Http\Controllers\ApiController;
use App\Http\Controllers\Controller;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\InterceptResponseException;
use App\Services\SettingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bộ điều khiển V1 dành cho Khách chưa đăng nhập (tương thích `V1\Guest\CommController` của Xboard):
 * trả cấu hình công khai của hệ thống, thông tin đăng ký và gửi mã xác minh email.
 */
class CommController extends Controller
{
    public function __construct(
        protected SettingService $settingService,
    ) {
    }

    /**
     * Lấy cấu hình công khai của cổng khách hàng (đã đi qua bộ lọc `portal.public_config` và `guest_comm_config`).
     */
    public function config(Request $request): Response
    {
        try {
            $config = $this->settingService->getPublicConfig();
            $config = HookManager::filter('guest_comm_config', $config);

            return new JsonResponse([
                'data' => $config,
            ] + (is_array($config) ? $config : []), 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (InterceptResponseException $e) {
            return $e->getResponse();
        }
    }

    /**
     * Gửi mã OTP xác minh địa chỉ email trước khi đăng ký hoặc đặt lại mật khẩu.
     */
    public function sendEmailVerify(Request $request): Response
    {
        try {
            HookManager::call('email.verify.before', $request->all(), $request->ip());
            return app(ApiController::class)->op($request, 'pt_otp', [], true);
        } catch (InterceptResponseException $e) {
            return $e->getResponse();
        }
    }
}
