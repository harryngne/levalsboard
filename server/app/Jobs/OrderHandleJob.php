<?php
namespace App\Jobs;

/** Như OrderHandleJob của Xboard: xử lý một đơn nạp tiền chờ thanh toán — quá hạn thì huỷ và báo khách — queue order_handle */
class OrderHandleJob extends VpnJob implements \Illuminate\Contracts\Queue\ShouldBeUnique
{
    public int $uniqueFor = 120;   // vpn:tick chạy 5 giây/lần → không xếp trùng 1 đơn
    public function uniqueId(): string { return (string)$this->topupId; }

    public int $tries = 3;
    public int $timeout = 10;

    public function __construct(public int $topupId)
    {
        $this->onQueue('order_handle');
    }

    public function handle(): void
    {
        $this->fresh();
        ptTopupExpireOne($this->topupId);
    }
}
