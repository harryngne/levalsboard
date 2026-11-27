<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Hợp đồng giám sát hàng đợi nền (Horizon / Redis / Database queue).
 */
interface QueueMonitorInterface
{
    /**
     * Lấy thông tin tổng quan trạng thái hoạt động của hệ thống hàng đợi.
     *
     * @return array<string, mixed>
     */
    public function getOverview(): array;

    /**
     * Lấy số liệu thống kê tốc độ xử lý, số tác vụ chờ và số tác vụ lỗi.
     *
     * @return array<string, mixed>
     */
    public function getStats(): array;

    /**
     * Lấy tải công việc hiện tại phân bổ theo từng tên hàng đợi.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getWorkload(): array;

    /**
     * Lấy danh sách tiến trình giám sát (supervisors) đang chạy.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getSupervisors(): array;

    /**
     * Lấy danh sách tác vụ có phân trang theo phân mục (pending, completed, failed...).
     *
     * @param string $tab     Phân mục trạng thái tác vụ
     * @param int    $page    Trang hiện tại (tính từ 1)
     * @param int    $perPage Số bản ghi mỗi trang
     * @param string $queue   Lọc theo tên hàng đợi (chuỗi rỗng = tất cả)
     * @return array<string, mixed>
     */
    public function getJobs(string $tab, int $page = 1, int $perPage = 20, string $queue = ''): array;
}
