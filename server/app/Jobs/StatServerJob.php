<?php
namespace App\Jobs;

/** Như StatServerJob của Xboard: cộng tổng lưu lượng + số người đang dùng của node (px_nodes) — queue stat */
class StatServerJob extends VpnJob
{
    public int $tries = 3;
    public int $timeout = 60;
    public int $maxExceptions = 3;
    public array $backoff = [1, 5, 10];

    public function __construct(public array $server, public array $data, public string $day)
    {
        $this->onQueue('stat');
    }

    public function handle(): void
    {
        $this->fresh();
        $this->once(fn() => pxStatServer($this->server, $this->data));   // thử lại không cộng trùng
    }
}
