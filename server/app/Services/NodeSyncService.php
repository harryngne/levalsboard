<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/** Như App\Services\NodeSyncService của Xboard: phía web báo cho ws-server cần đẩy gì cho node.
 *  Xboard dùng Redis pub/sub (kênh node:push); web này chạy được cả khi chưa có Redis nên dùng bộ nhớ đệm chung:
 *  ws-server đọc mỗi giây (users: phiên bản `vpn:px_users_v` do NodeUserSyncJob đổi; cấu hình: so băm; đồng bộ lại: cờ ws:full:<id>). */
class NodeSyncService
{
    public static function isNodeOnline(int $nodeId): bool { return (bool)Cache::get("node_ws_alive:{$nodeId}"); }

    /** người dùng thay đổi (thêm / sửa / xoá / đổi gói / khoá) → mọi node nhận phần chênh lệch */
    public static function notifyUsersChanged(): void { if (function_exists('pxUsersBump')) pxUsersBump(); }

    /** cấu hình node đổi → ws-server tự so băm trong ≤ 5 giây; gọi hàm này để đẩy ngay */
    public static function notifyConfigUpdated(int $nodeId): void { self::notifyFullSync($nodeId); }

    /** đẩy lại cấu hình + toàn bộ người dùng cho node */
    public static function notifyFullSync(int $nodeId): void { if (self::isNodeOnline($nodeId)) Cache::put("ws:full:{$nodeId}", 1, 120); }
}
