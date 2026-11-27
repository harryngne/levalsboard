<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Throwable;

/**
 * Lệnh kiểm tra gói sắp hết hạn / sắp hết lưu lượng, gửi thư nhắc điểm danh và đẩy hàng đợi email đi.
 */
class SendRemindMailCommand extends Command
{
    protected $signature = 'send:remind-mail';

    protected $description = 'Gửi thông báo nhắc sắp hết hạn gói, cảnh báo lưu lượng, nhắc điểm danh và xử lý hàng đợi thư';

    public function handle(): int
    {
        $GLOBALS['__rq'] = [];
        $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;

        try {
            $done = [];
            if (function_exists('ptTick')) {
                $done = array_merge($done, ptTick());
            }
            if (function_exists('ptCheckinRemind')) {
                $done = array_merge($done, ptCheckinRemind());
            }
            if (function_exists('ptMailQueueTick')) {
                $done = array_merge($done, ptMailQueueTick());
            }

            $this->info('[send:remind-mail] ' . (!empty($done) ? implode(', ', $done) : 'Hoàn tất kiểm tra, không phát sinh thư nhắc mới.'));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('[send:remind-mail] Lỗi: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
