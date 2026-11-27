<?php

declare(strict_types=1);

namespace App\Traits;

use App\Helpers\ApiResponse;
use App\Helpers\ResponseEnum;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/**
 * Trait cung cấp các phương thức phản hồi JSON ngắn gọn cho Controller.
 */
trait ApiResponseTrait
{
    /**
     * Trả về phản hồi JSON thành công.
     */
    protected function ok(mixed $data = ['ok' => true], int $status = ResponseEnum::HTTP_OK): JsonResponse
    {
        return ApiResponse::success($data, $status);
    }

    /**
     * Trả về phản hồi JSON báo lỗi theo định dạng chuẩn.
     *
     * @param array<string, mixed> $details
     */
    protected function fail(
        string $message,
        int $status = ResponseEnum::HTTP_BAD_REQUEST,
        string $code = ResponseEnum::CODE_BAD_REQUEST,
        array $details = []
    ): JsonResponse {
        return ApiResponse::error($message, $status, $code, $details);
    }

    /**
     * Trả về phản hồi JSON phân trang từ mảng dữ liệu hoặc đối tượng LengthAwarePaginator của Laravel.
     *
     * @param array<int, mixed>|LengthAwarePaginator $items
     */
    protected function paginated(
        array|LengthAwarePaginator $items,
        int $total = 0,
        int $page = 1,
        int $perPage = 20
    ): JsonResponse {
        if ($items instanceof LengthAwarePaginator) {
            return ApiResponse::paginate(
                $items->items(),
                $items->total(),
                $items->currentPage(),
                $items->perPage()
            );
        }

        return ApiResponse::paginate($items, $total, $page, $perPage);
    }
}
