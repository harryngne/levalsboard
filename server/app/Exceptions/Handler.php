<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Core\ApiResponse as CoreApiResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Bộ xử lý ngoại lệ tập trung chuyển đổi các ngoại lệ đặc thù của hệ thống sang phản hồi HTTP.
 */
class Handler
{
    /**
     * Chuyển đổi ngoại lệ đã nhận diện thành Response; trả về null nếu nhường cho bộ xử lý mặc định của Laravel.
     */
    public static function render(Throwable $e, ?Request $request = null): ?Response
    {
        // Ngoại lệ API chuẩn (bao gồm BusinessException, PluginException)
        if ($e instanceof ApiException) {
            return $e->toResponse();
        }

        // Ngoại lệ chặn và ghi đè phản hồi từ hệ thống Hook của Plugin
        if (is_a($e, 'App\\Services\\Plugin\\InterceptResponseException')) {
            if (method_exists($e, 'getResponse')) {
                $res = $e->getResponse();
                if ($res instanceof Response) {
                    return $res;
                }
            }
            if (method_exists($e, 'toResponse')) {
                $res = $e->toResponse($request);
                if ($res instanceof Response) {
                    return $res;
                }
            }
            if (property_exists($e, 'response') && $e->response instanceof Response) {
                return $e->response;
            }
        }

        // Ngoại lệ trả kết quả sớm của lõi API (tương thích Octane, thay thế lệnh exit)
        if ($e instanceof CoreApiResponse || $e instanceof ApiResponseException) {
            return $e->response;
        }

        return null;
    }
}
