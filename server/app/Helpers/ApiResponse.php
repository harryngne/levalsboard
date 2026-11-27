<?php

declare(strict_types=1);

namespace App\Helpers;

use Illuminate\Http\JsonResponse;

/**
 * Tiện ích tạo phản hồi JSON thống nhất kèm các tiêu đề bảo mật chống thực thi mã độc.
 */
final class ApiResponse
{
    /**
     * Cờ mã hoá JSON an toàn cho tiếng Việt (UTF-8) và ngăn chèn thẻ HTML.
     */
    private const JSON_OPTIONS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * Không cho phép khởi tạo trực tiếp.
     */
    private function __construct()
    {
    }

    /**
     * Tạo phản hồi JSON thành công.
     */
    public static function success(mixed $data = [], int $status = ResponseEnum::HTTP_OK): JsonResponse
    {
        return self::guard(new JsonResponse($data, $status, [], self::JSON_OPTIONS));
    }

    /**
     * Tạo phản hồi JSON báo lỗi theo cấu trúc chuẩn {error: {code, message, details?}}.
     *
     * @param array<string, mixed> $details
     */
    public static function error(
        string $message,
        int $status = ResponseEnum::HTTP_BAD_REQUEST,
        string $code = ResponseEnum::CODE_BAD_REQUEST,
        array $details = []
    ): JsonResponse {
        $translated = function_exists('srvT') ? srvT($message) : $message;
        $resolvedCode = $code !== '' ? $code : ResponseEnum::codeForStatus($status);

        $errorPayload = [
            'code' => $resolvedCode,
            'message' => $translated,
        ];
        if ($details !== []) {
            $errorPayload['details'] = $details;
        }

        return self::guard(new JsonResponse(['error' => $errorPayload], $status, [], self::JSON_OPTIONS));
    }

    /**
     * Tạo phản hồi JSON cho danh sách phân trang (hỗ trợ đồng thời khoá items và data).
     *
     * @param array<int, mixed> $items
     */
    public static function paginate(array $items, int $total, int $page, int $perPage): JsonResponse
    {
        $safePerPage = max(1, $perPage);
        $safePage = max(1, $page);
        $safeTotal = max(0, $total);
        $list = array_values($items);

        return self::success([
            'items' => $list,
            'data' => $list,
            'total' => $safeTotal,
            'page' => $safePage,
            'current_page' => $safePage,
            'per_page' => $safePerPage,
            'last_page' => max(1, (int) ceil($safeTotal / $safePerPage)),
        ]);
    }

    /**
     * Gắn các tiêu đề bảo mật bắt buộc cho phản hồi JSON.
     */
    private static function guard(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store');
        if (function_exists('jsonGuard')) {
            jsonGuard($response);
        } else {
            $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; sandbox");
            $response->headers->set('Cross-Origin-Resource-Policy', 'same-origin');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
        }

        return $response;
    }
}
