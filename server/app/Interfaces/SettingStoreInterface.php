<?php

declare(strict_types=1);

namespace App\Interfaces;

/**
 * Giao diện kho lưu trữ cài đặt hệ thống (hỗ trợ đọc/ghi đơn lẻ và đọc hàng loạt).
 */
interface SettingStoreInterface
{
    /**
     * Đọc giá trị một khoá cài đặt; trả về giá trị mặc định nếu khoá chưa tồn tại.
     */
    public function get(string $key, ?string $default = null): ?string;

    /**
     * Ghi hoặc cập nhật giá trị cho một khoá cài đặt.
     */
    public function set(string $key, string $value): void;

    /**
     * Đọc nhiều khoá cài đặt cùng lúc và trả về mảng kết hợp [key => value].
     *
     * @param array<int, string> $keys Danh sách khoá cần đọc
     * @return array<string, ?string>
     */
    public function many(array $keys): array;
}
