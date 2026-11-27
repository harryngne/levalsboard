<?php

declare(strict_types=1);

namespace App\Exceptions;

use Throwable;

/**
 * Ngoại lệ phát sinh trong quá trình cài đặt, cấu hình, gỡ bỏ hoặc thực thi plugin.
 */
class PluginException extends ApiException
{
    /**
     * Khởi tạo ngoại lệ plugin với mã mặc định 400 ('plugin_error').
     *
     * @param string               $message   Thông báo lỗi plugin
     * @param int                  $status    Mã trạng thái HTTP (mặc định 400)
     * @param string               $errorCode Mã lỗi định danh (mặc định 'plugin_error')
     * @param array<string, mixed> $details   Dữ liệu ngữ cảnh lỗi của plugin
     * @param Throwable|null       $previous  Ngoại lệ gốc (nếu có)
     */
    public function __construct(
        string $message = 'Lỗi xử lý plugin.',
        int $status = 400,
        string $errorCode = 'plugin_error',
        array $details = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $status, $errorCode, $details, $previous);
    }
}
