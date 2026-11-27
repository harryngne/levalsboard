<?php
namespace App\Jobs;

/** Như TrafficFetchJob của Xboard: cộng lưu lượng (đã nhân hệ số node) vào người dùng — queue traffic_fetch, chạy 1 lần (không thử lại để khỏi cộng trùng) */
class TrafficFetchJob extends VpnJob
{
    public int $tries = 1;
    public int $timeout = 20;

    public function __construct(public array $server, public array $data, public int $timestamp)
    {
        $this->onQueue('traffic_fetch');
    }

    public function handle(): void
    {
        $this->fresh();
        pxTrafficUsers($this->server, $this->data, $this->timestamp);
    }
}
