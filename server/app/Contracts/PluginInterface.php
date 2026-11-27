<?php

declare(strict_types=1);

namespace App\Contracts;

use Illuminate\Console\Scheduling\Schedule;

/**
 * Hợp đồng vòng đời cho mọi plugin mở rộng trong hệ thống Levals VPN.
 */
interface PluginInterface
{
    /**
     * Khởi chạy plugin khi ứng dụng nạp danh sách plugin đang bật.
     */
    public function boot(): void;

    /**
     * Chạy tác vụ khởi tạo dữ liệu / cấu hình khi cài đặt plugin lần đầu.
     */
    public function install(): void;

    /**
     * Dọn dẹp tài nguyên khi gỡ bỏ plugin khỏi hệ thống.
     */
    public function cleanup(): void;

    /**
     * Nâng cấp dữ liệu hoặc cấu hình khi cập nhật phiên bản plugin.
     *
     * @param string $oldVersion Phiên bản cũ trước khi nâng cấp
     * @param string $newVersion Phiên bản mới vừa được nạp
     */
    public function update(string $oldVersion, string $newVersion): void;

    /**
     * Đăng ký các tác vụ chạy định kỳ của plugin vào bộ lập lịch Laravel.
     *
     * @param Schedule $schedule Bộ lập lịch trung tâm của Laravel
     */
    public function schedule(Schedule $schedule): void;
}
