<?php
/* 2.0.7 · Hỗ trợ cho máy chủ WebSocket của node (bố cục giống Xboard):
 *   app/Console/Commands/NodeWebSocketServer.php  — php artisan ws-server start (vpn.php tự chạy khi VPN_WS khác "off")
 *   app/WebSocket/NodeWorker.php                  — quản lý kết nối, xác thực node / machine, hẹn giờ ping · nhịp tim · đẩy thay đổi
 *   app/WebSocket/NodeEventHandlers.php           — pong · node.status · report.devices · request.devices; pushFullSync / sync.devices
 *   app/Services/NodeRegistry.php                 — node_id/machine_id → kết nối + thứ đã gửi
 *   app/Services/NodeSyncService.php              — phía web: node có đang nối WS không, yêu cầu đồng bộ lại
 * Giao thức: internal/panel/ws.go của Xboard-Node. Nghe 127.0.0.1:VPN_WS_PORT (8112), nginx chuyển /ws vào. */

// FrankenPHP php-cli không phải SAPI "cli" → thiếu cli_set_process_title (Workerman gọi để đặt tên tiến trình)
if (!function_exists('cli_set_process_title')) { function cli_set_process_title(string $title): bool { return true; } }

/** IP thiết bị đang dùng của các khách trên MỌI node (px_alive còn mới) → {userId: [ip…]} cho sync.devices */
function vpnWsDevices(array $userIds): array {
    $userIds = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (!$userIds) return [];
    $since = gmdate('Y-m-d H:i:s', time() - (3 * pxIntervals()['push_interval'] + 60));
    $out = [];
    foreach (array_chunk($userIds, 500) as $chunk) {
        $s = db()->prepare('SELECT user_id, ips FROM px_alive WHERE at >= ? AND user_id IN (' . implode(',', $chunk) . ')');
        $s->execute([$since]);
        foreach ($s->fetchAll() as $r) foreach ((array)json_decode((string)$r['ips'], true) as $ip) if (is_string($ip)) $out[(int)$r['user_id']][$ip] = true;
    }
    return array_map('array_keys', $out);
}
