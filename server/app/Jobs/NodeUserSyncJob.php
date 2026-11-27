<?php
namespace App\Jobs;

/** Như NodeUserSyncJob của Xboard: người dùng thay đổi (thêm / sửa / xoá / đổi gói / khoá) → làm mới danh sách người dùng của node
 *  (đổi phiên bản bộ nhớ đệm — node nhận danh sách mới ở lần kéo kế tiếp) — queue node_sync */
class NodeUserSyncJob extends VpnJob
{
    public int $tries = 2;
    public int $timeout = 10;

    public function __construct(public string $action = 'changed', public ?int $userId = null)
    {
        $this->onQueue('node_sync');
    }

    public function handle(): void
    {
        $this->fresh();
        pxUsersBump();
    }
}
