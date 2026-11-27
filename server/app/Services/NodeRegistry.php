<?php

namespace App\Services;

use Workerman\Connection\TcpConnection;

/** Như App\Services\NodeRegistry của Xboard: danh sách kết nối WebSocket trong tiến trình ws-server (node_id → kết nối, machine_id → kết nối)
 *  + trạng thái đã gửi cho từng node (danh sách người dùng, băm cấu hình) để chỉ đẩy phần thay đổi. */
class NodeRegistry
{
    /** @var array<int, TcpConnection> */
    private static array $nodes = [];
    /** @var array<int, TcpConnection> */
    private static array $machines = [];
    /** @var array<int, array{users: array<int, array>, cfg: string}> */
    private static array $sent = [];
    private static array $devicePending = [];

    public static function add(int $nodeId, TcpConnection $conn): void { self::$nodes[$nodeId] = $conn; }
    public static function remove(int $nodeId, TcpConnection $conn): void
    {
        if ((self::$nodes[$nodeId] ?? null) === $conn) { unset(self::$nodes[$nodeId], self::$sent[$nodeId]); }
    }
    public static function get(int $nodeId): ?TcpConnection { return self::$nodes[$nodeId] ?? null; }
    public static function getConnectedNodeIds(): array { return array_keys(self::$nodes); }
    public static function count(): int { return count(self::$nodes); }

    public static function addMachine(int $machineId, TcpConnection $conn): void { self::$machines[$machineId] = $conn; }
    public static function removeMachine(int $machineId, TcpConnection $conn): void { if ((self::$machines[$machineId] ?? null) === $conn) unset(self::$machines[$machineId]); }
    public static function getMachine(int $machineId): ?TcpConnection { return self::$machines[$machineId] ?? null; }
    public static function getConnectedMachineIds(): array { return array_keys(self::$machines); }
    public static function machineCount(): int { return count(self::$machines); }

    /** gửi {event, data{…, node_id, timestamp}, timestamp} như NodeRegistry::send của Xboard */
    public static function send(int $nodeId, string $event, array $data = []): bool
    {
        $conn = self::$nodes[$nodeId] ?? null;
        if (!$conn) return false;
        $data['node_id'] = $nodeId; $data['timestamp'] = time();
        $conn->send(json_encode(['event' => $event, 'data' => $data, 'timestamp' => time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return true;
    }

    /** ghi nhớ thứ đã đẩy cho node (người dùng theo id, băm cấu hình) */
    public static function remember(int $nodeId, ?array $users = null, ?string $cfg = null): void
    {
        $s = self::$sent[$nodeId] ?? ['users' => [], 'cfg' => ''];
        if ($users !== null) { $m = []; foreach ($users as $u) $m[(int)$u['id']] = $u; $s['users'] = $m; }
        if ($cfg !== null) $s['cfg'] = $cfg;
        self::$sent[$nodeId] = $s;
    }
    public static function sent(int $nodeId): array { return self::$sent[$nodeId] ?? ['users' => [], 'cfg' => '']; }

    public static function markDevicesPending(int $nodeId): void { self::$devicePending[$nodeId] = true; }
    public static function popDevicesPending(): array { $p = array_keys(self::$devicePending); self::$devicePending = []; return $p; }
}
