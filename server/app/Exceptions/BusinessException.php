<?php

declare(strict_types=1);

namespace App\Exceptions;

use Throwable;

/**
 * Ngoại lệ nghiệp vụ (ví dụ: không đủ số dư, hết lượt mã giảm giá, dữ liệu vi phạm quy tắc).
 */
class BusinessException extends ApiException
{
    /**
     * Khởi tạo ngoại lệ nghiệp vụ với mã mặc định 422 ('unprocessable').
     *
     * @param string               $message   Thông báo vi phạm quy tắc nghiệp vụ
     * @param int                  $status    Mã trạng thái HTTP (mặc định 422)
     * @param string               $errorCode Mã lỗi định danh (mặc định 'unprocessable')
     * @param array<string, mixed> $details   Dữ liệu chi tiết bổ sung
     * @param Throwable|null       $previous  Ngoại lệ gốc (nếu có)
     */
    public function __construct(
        string $message = 'Không thể xử lý yêu cầu.',
        int $status = 422,
        string $errorCode = 'unprocessable',
        array $details = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $status, $errorCode, $details, $previous);
    }
}
