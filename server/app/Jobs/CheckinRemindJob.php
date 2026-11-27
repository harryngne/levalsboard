<?php

declare(strict_types=1);

namespace App\Jobs;

/**
 * Job gửi nhắc nhở điểm danh hằng ngày cho khách hàng chưa nhận thưởng lưu lượng (`ptCheckinRemind`).
 */
class CheckinRemindJob extends VpnJob
{
    public int $timeout = 120;

    public function __construct()
    {
        $this->onQueue('default');
    }

    /**
     * Thực thi kiểm tra và gửi thông báo nhắc điểm danh.
     */
    public function handle(): void
    {
        $this->fresh();

        if (function_exists('ptCheckinRemind')) {
            ptCheckinRemind();
        }
    }
}
