<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Throwable;

/**
 * Lệnh đối soát và giải ngân các khoản hoa hồng giới thiệu đã đủ thời gian chờ vào số dư hoa hồng của người mời.
 */
class CheckCommissionCommand extends Command
{
    protected $signature = 'check:commission';

    protected $description = 'Xử lý cộng các khoản hoa hồng giới thiệu đã đến hạn khả dụng';

    public function handle(): int
    {
        $GLOBALS['__rq'] = [];
        $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;

        try {
            $done = function_exists('ptCommRelease') ? ptCommRelease() : [];
            $this->info('[check:commission] ' . (!empty($done) ? 'Đã cộng ' . count($done) . ' khoản hoa hồng.' : 'Không có hoa hồng chờ đến hạn.'));
            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('[check:commission] Lỗi: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
