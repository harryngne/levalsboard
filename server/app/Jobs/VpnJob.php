<?php
namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Lớp chung cho job của Levals VPN: mỗi lần chạy là một "yêu cầu" mới với lõi cũ (xoá bộ nhớ đệm theo yêu cầu, MySQL kiểm tra kết nối) */
abstract class VpnJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [3, 10, 30];

    protected function fresh(): void
    {
        $GLOBALS['__rq'] = [];
        $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;   // db() sẽ ping lại MySQL (worker sống lâu, tránh "server has gone away")
    }
}
