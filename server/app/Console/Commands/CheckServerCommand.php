<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Throwable;

/**
 * Lệnh kiểm tra trạng thái trực tuyến của các máy chủ proxy, ghi nhận uptime, đồng bộ DDNS và đặt lại lưu lượng đến kỳ.
 */
class CheckServerCommand extends Command
{
    protected $signature = 'check:server';

    protected $description = 'Kiểm tra sức khoẻ máy chủ node, cảnh báo mất kết nối và đồng bộ DDNS';

    public function handle(): int
    {
        $GLOBALS['__rq'] = [];
        $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;

        try {
            $done = [];
            if (function_exists('pxOfflineCheck')) {
                $done = array_merge($done, pxOfflineCheck());
            }
            if (function_exists('pxUptimeRecord')) {
                pxUptimeRecord();
            }
            if (function_exists('pxDdnsTick')) {
                $done = array_merge($done, pxDdnsTick());
            }
            if (function_exists('pxTick')) {
                $done = array_merge($done, pxTick());
            }

            $this->info('[check:server] ' . (!empty($done) ? implode(', ', $done) : 'Tất cả máy chủ ổn định.'));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('[check:server] Lỗi: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
