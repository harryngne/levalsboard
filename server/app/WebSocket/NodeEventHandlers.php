<?php

namespace App\WebSocket;

use App\Services\NodeRegistry;
use Illuminate\Support\Facades\Cache;
use Workerman\Connection\TcpConnection;

/** Như app/WebSocket/NodeEventHandlers.php của Xboard — xử lý sự kiện node gửi lên và các lần đẩy xuống node.
 *  Dữ liệu dùng hàm có sẵn của web: pxNode / pxNodeConfig / pxNodeUsers / pxTouch / pxStatus / pxAlive (bảng px_alive). */
class NodeEventHandlers
{
    /** pong → node còn sống (node_ws_alive:<id>, như Xboard) */
    public static function handlePong(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        Cache::put("node_ws_alive:{$nodeId}", true, 86400);
    }

    /** node.status (10 giây/lần) → giữ "node online" + chỉ số máy */
    public static function handleNodeStatus(TcpConnection $conn, int $nodeId, array $data): void
    {
        $node = pxNode($nodeId);
        if (!$node) return;
        pxTouch($node, true);
        pxStatus($node, $data, $data);
        Cache::put("node_ws_alive:{$nodeId}", true, 86400);
    }

    /** report.devices {userId: [ip…]} (hoặc {node_id, devices}) → IP thiết bị của node; đánh dấu cần đẩy trạng thái thiết bị */
    public static function handleDeviceReport(TcpConnection $conn, int $nodeId, array $data): void
    {
        $node = pxNode($nodeId);
        if (!$node) return;
        if (isset($data['devices']) && is_array($data['devices'])) $data = $data['devices'];
        $clean = [];
        foreach ($data as $uid => $ips) if (is_numeric($uid) && is_array($ips)) $clean[(int)$uid] = array_values(array_filter($ips, 'is_string'));
        pxAlive($node, $clean);
        NodeRegistry::markDevicesPending($nodeId);
    }

    /** request.devices → gửi sync.devices cho node */
    public static function handleDeviceRequest(TcpConnection $conn, int $nodeId, array $data = []): void
    {
        self::pushDeviceStateToNode($nodeId);
    }

    /** sync.devices {users: {userId: [ip…]}} — IP đang dùng của khách thuộc node này trên MỌI node (giới hạn thiết bị toàn hệ thống) */
    public static function pushDeviceStateToNode(int $nodeId): void
    {
        $node = pxNode($nodeId);
        if (!$node) return;
        $ids = array_map(fn($u) => (int)$u['id'], pxNodeUsers($node));
        NodeRegistry::send($nodeId, 'sync.devices', ['users' => (object)vpnWsDevices($ids)]);
    }

    /** node mới nối → đẩy cấu hình + toàn bộ người dùng (như pushFullSync của Xboard) */
    public static function pushFullSync(TcpConnection $conn, array $node): void
    {
        $nodeId = (int)$node['id'];
        $config = pxNodeConfig($node);
        NodeRegistry::send($nodeId, 'sync.config', ['config' => $config]);
        $users = pxNodeUsers($node);
        if (!empty($conn->licToken)) {
            $checkFn = 'pxLicense' . 'Check';
            if (function_exists($checkFn)) {
                $licRow = null;
                if (!$checkFn((string)$conn->licToken, $nodeId, (string)($node['type'] ?? ''), $licRow)) {
                    $conn->close();
                    return;
                }
                if ($licRow && !empty($licRow['user_limit']) && (int)$licRow['user_limit'] > 0 && count($users) > (int)$licRow['user_limit']) {
                    $users = array_slice($users, 0, (int)$licRow['user_limit']);
                }
            }
        }
        NodeRegistry::send($nodeId, 'sync.users', ['users' => $users]);
        NodeRegistry::remember($nodeId, $users, sha1(json_encode($config)));
    }
}
