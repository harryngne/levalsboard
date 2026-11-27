<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Job kiểm tra sức khoẻ hàng đợi: ghi thời điểm thực thi vào cài đặt `last_test_job_at`
 * để quản trị viên xác minh tức thì tiến trình worker đang hoạt động.
 */
class SystemHealthJob extends VpnJob
{
    public int $timeout = 30;

    public function __construct(string $queue = 'default')
    {
        $this->onQueue($queue);
    }

    /**
     * Thực thi ghi dấu mốc thời gian xử lý thành công vào CSDL và bộ nhớ đệm.
     */
    public function handle(): void
    {
        $this->fresh();
        $now = function_exists('lnow') ? lnow() : gmdate('Y-m-d H:i:s');

        if (function_exists('setSetting')) {
            setSetting('last_test_job_at', $now);
        }

        try {
            Cache::put('vpn:last_test_job_at', $now, 3600);
        } catch (Throwable) {
        }
    }
}
