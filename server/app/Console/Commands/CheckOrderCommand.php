<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Throwable;

/**
 * Lệnh kiểm tra và tự động huỷ các đơn nạp tiền / đơn hàng đang chờ quá thời hạn thanh toán (tương thích Xboard check:order).
 */
class CheckOrderCommand extends Command
{
    protected $signature = 'check:order';

    protected $description = 'Kiểm tra và huỷ các đơn thanh toán đang chờ đã quá thời hạn';

    public function handle(): int
    {
        $GLOBALS['__rq'] = [];
        $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;

        try {
            $done = function_exists('ptOrderExpire') ? ptOrderExpire() : [];
            $this->info('[check:order] ' . (!empty($done) ? implode(', ', $done) : 'Không có đơn quá hạn.'));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('[check:order] Lỗi: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
