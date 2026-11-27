<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Helpers\ApiResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Throwable;

/**
 * Ngoại lệ chuẩn cho tầng REST API, giữ mã trạng thái HTTP, mã lỗi chuỗi và chi tiết bổ sung.
 */
class ApiException extends RuntimeException
{
    /**
     * Khởi tạo ngoại lệ API với thông báo, mã trạng thái HTTP và mã lỗi định danh.
     *
     * @param string               $message   Thông báo lỗi hiển thị cho người dùng
     * @param int                  $status    Mã trạng thái HTTP (mặc định 400)
     * @param string               $errorCode Mã lỗi định danh máy đọc được
     * @param array<string, mixed> $details   Dữ liệu chi tiết đính kèm trong phản hồi lỗi
     * @param Throwable|null       $previous  Ngoại lệ gốc gây ra lỗi (nếu có)
     */
    public function __construct(
        string $message = 'Yêu cầu không hợp lệ.',
        public readonly int $status = 400,
        public readonly string $errorCode = 'bad_request',
        public readonly array $details = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $status, $previous);
    }

    /**
     * Lấy mã trạng thái HTTP của ngoại lệ.
     */
    public function getStatus(): int
    {
        return $this->status;
    }

    /**
     * Lấy mã lỗi chuỗi của ngoại lệ.
     */
    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * Lấy mảng thông tin chi tiết đính kèm ngoại lệ.
     *
     * @return array<string, mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }

    /**
     * Chuyển đổi ngoại lệ thành đối tượng JsonResponse chuẩn của hệ thống.
     */
    public function toResponse(): JsonResponse
    {
        return ApiResponse::error(
            $this->getMessage(),
            $this->status,
            $this->errorCode,
            $this->details
        );
    }
}
