<?php
namespace App\Jobs;

/** Như TrafficFetchJob của Xboard: cộng lưu lượng (đã nhân hệ số node) vào người dùng — queue traffic_fetch.
 *  2.25.3: trước đây $tries = 1 để khỏi cộng trùng → worker bị giết giữa chừng (deploy/khởi động lại) thì job hiện lại sau
 *  retry_after và hỏng với MaxAttemptsExceededException, lưu lượng của cả lô bị MẤT. Giờ thử lại tối đa 3 lần, chống cộng
 *  trùng bằng VpnJob::once() theo UUID của job. */
class TrafficFetchJob extends VpnJob
{
    public int $tries = 3;
    public int $maxExceptions = 3;
    public array $backoff = [2, 10, 30];
    public int $timeout = 20;

    public function __construct(public array $server, public array $data, public int $timestamp)
    {
        $this->onQueue('traffic_fetch');
    }

    public function handle(): void
    {
        $this->fresh();
        $this->once(fn() => pxTrafficUsers($this->server, $this->data, $this->timestamp));
    }
}
