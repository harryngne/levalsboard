<?php

declare(strict_types=1);

namespace App\Interfaces;

/**
 * Giao diện chuẩn mô tả thông tin định danh và trạng thái cấu hình của một cổng thanh toán.
 */
interface GatewayAdapterInterface
{
    /**
     * Mã định danh duy nhất của cổng thanh toán (ví dụ: vietqr, payos, stripe).
     */
    public function code(): string;

    /**
     * Tên hiển thị thân thiện của cổng thanh toán trên giao diện.
     */
    public function name(): string;

    /**
     * Kiểm tra cổng thanh toán đã được điền đầy đủ thông tin khoá kết nối bắt buộc hay chưa.
     */
    public function isConfigured(): bool;

    /**
     * Kiểm tra quản trị viên có đang bật cổng thanh toán này hay không.
     */
    public function isEnabled(): bool;
}
