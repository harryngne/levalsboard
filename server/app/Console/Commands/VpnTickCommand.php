<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Utils\CacheKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Lệnh chạy vòng lặp tác vụ định kỳ của Levals VPN (mỗi 5 giây gọi Octane hoặc tự thực thi `vpnTick()`),
 * đồng thời cập nhật khoá `SCHEDULE_LAST_CHECK_AT` trong bộ nhớ đệm để theo dõi sức khoẻ bộ lập lịch.
 */
class VpnTickCommand extends Command
{
    protected $signature = 'vpn:tick
        {--once : Chạy một lần duy nhất rồi thoát}
        {--url=http://127.0.0.1:8110 : Địa chỉ máy chủ Octane nội bộ}
        {--parent=0 : PID tiến trình cha — tự động thoát khi tiến trình cha dừng}';

    protected $description = 'Chạy chu kỳ công việc định kỳ của Levals VPN (kiểm tra node, đơn hàng, email, DDNS, hoa hồng)';

    public function handle(): int
    {
        $this->info('[vpn:tick] bắt đầu ' . gmdate('c'));
        $root = rtrim((string)$this->option('url'), '/');

        do {
            $GLOBALS['__rq'] = [];
            $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1;

            try {
                // Ghi nhận thời điểm kiểm tra gần nhất của bộ lập lịch vào CacheKey
                $cacheKey = class_exists(CacheKey::class)
                    ? CacheKey::get('SCHEDULE_LAST_CHECK_AT')
                    : 'SCHEDULE_LAST_CHECK_AT';
                Cache::put($cacheKey, time(), 300);
            } catch (Throwable) {
            }

            // Levals PanelOTA™: tiến trình web bị tắt exec thì yêu cầu cập nhật được giao lại cho vòng CLI này
            try {
                app(\App\Services\PanelOtaService::class)->dispatchPending();
            } catch (Throwable) {
            }

            try {
                $url = $root . restUrl('vpn_tick', ['t' => vpnTickToken()]);
                $ctx = stream_context_create([
                    'http' => [
                        'method' => 'POST',
                        'timeout' => 600,
                        'ignore_errors' => true,
                        'header' => "Content-Type: application/json\r\nContent-Length: 2\r\n",
                        'content' => '{}',
                    ],
                ]);
                $raw = @file_get_contents($url, false, $ctx);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;

                // Nếu Octane chưa phản hồi thì tự thực thi trực tiếp trong tiến trình CLI
                if (!is_array($decoded)) {
                    $decoded = ['done' => vpnTick()];
                }

                if (!empty($decoded['done'])) {
                    $this->line(gmdate('c') . ' ' . implode(', ', (array)$decoded['done']));
                }
            } catch (Throwable $e) {
                $this->error(gmdate('c') . ' ' . $e->getMessage());
            }

            if ((bool)$this->option('once')) {
                break;
            }

            $parentPid = (int)$this->option('parent');
            if ($parentPid > 0 && !file_exists('/proc/' . $parentPid)) {
                $this->line('Tiến trình cha đã dừng, kết thúc vpn:tick.');
                break;
            }

            sleep(5);
        } while (true);

        return self::SUCCESS;
    }
}
