<?php
namespace App\Jobs;

/** Như StatUserJob của Xboard: thống kê lưu lượng theo ngày của từng người dùng trên node (px_stat) — queue stat */
class StatUserJob extends VpnJob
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
        $this->once(fn() => pxStatUsers($this->server, $this->data, $this->day));   // thử lại không cộng trùng
    }
}
