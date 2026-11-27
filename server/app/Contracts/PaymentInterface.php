<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Hợp đồng cổng thanh toán chuẩn tương thích ngược hoàn toàn với hệ sinh thái plugin Xboard.
 */
interface PaymentInterface
{
    /**
     * Khai báo biểu mẫu cấu hình hiển thị trên giao diện quản trị.
     *
     * @return array<string, mixed>
     */
    public function form(): array;

    /**
     * Khởi tạo phiên thanh toán cho đơn nạp tiền hoặc đơn mua gói.
     *
     * @param mixed $order Thông tin đơn hàng / lệnh nạp tiền
     * @return array<string, mixed>
     */
    public function pay($order): array;

    /**
     * Xác thực và xử lý dữ liệu thông báo callback / webhook từ cổng thanh toán.
     *
     * @param mixed $params Tham số gửi về từ cổng thanh toán
     * @return mixed
     */
    public function notify($params);
}
