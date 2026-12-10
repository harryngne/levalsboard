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

    /**
     * Chạy đúng MỘT lần cho mỗi job (theo UUID ổn định qua các lần thử lại): job cộng dồn số liệu (lưu lượng, thống kê)
     * được phép thử lại khi worker bị giết giữa chừng (deploy, OOM, khởi động lại) mà không cộng trùng.
     * Cửa sổ trùng duy nhất là vài micro-giây giữa COMMIT và ghi dấu "đã xong" — thay cho việc MẤT TRẮNG như trước.
     */
    protected function once(callable $fn): void
    {
        $id = null;
        try { $id = $this->job?->uuid(); } catch (\Throwable $e) {}
        if (!$id) { $fn(); return; }   // driver sync / không có UUID → chạy thẳng
        $key = 'vpn:jobdone:' . $id;
        try { if (cache()->get($key)) return; } catch (\Throwable $e) {}
        $fn();
        try { cache()->put($key, 1, 172800); } catch (\Throwable $e) {}
    }

    protected function fresh(): void
    {
        $GLOBALS['__rq'] = [];
        $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;   // db() sẽ ping lại MySQL (worker sống lâu, tránh "server has gone away")
    }
}
