<?php

namespace App\WebSocket;

use App\Services\NodeRegistry;
use Illuminate\Support\Facades\Cache;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

/** Như app/WebSocket/NodeWorker.php của Xboard — máy chủ WebSocket (Workerman, 1 tiến trình) cho Xboard-Node.
 *  Giống Xboard: hết hạn xác thực 10 s, ping 55 s, nhịp tim ws_server:heartbeat 10 s (handshake chỉ bật WS khi nhịp tim còn),
 *  xác thực node (token chung) hoặc machine (token máy), đẩy đồng bộ đầy đủ khi nối, xoá thiết bị của node khi nối / ngắt,
 *  đẩy sync.devices 10 s cho node có thay đổi thiết bị.
 *  Khác Xboard: không bắt buộc Redis — thay cho kênh pub/sub node:push, mỗi giây đối chiếu phiên bản người dùng (vpn:px_users_v)
 *  và gửi đúng phần chênh lệch (sync.user.delta add/remove; thay đổi lớn thì sync.users), mỗi 5 s so băm cấu hình (sync.config). */
class NodeWorker
{
    private const AUTH_TIMEOUT = 10;
    private const PING_INTERVAL = 55;
    public const HEARTBEAT_CACHE_KEY = 'ws_server:heartbeat';
    private const HEARTBEAT_INTERVAL = 10;
    private const HEARTBEAT_TTL = 30;
    private const DELTA_MAX = 200;   // quá số người đổi này thì gửi cả danh sách
    private const MAX_PACKAGE_BYTES = 262144; // giới hạn 256 KB cho mỗi bản tin WS từ node (chống bơm tràn RAM)
    private const AUTH_FAIL_LIMIT = 10;       // tối đa 10 lần sai xác thực / 60 giây trên mỗi IP
    private const AUTH_BAN_SECS = 600;        // khoá tạm IP 10 phút khi vượt ngưỡng dò token

    private Worker $worker;
    /** @var array<string, array{cnt:int, window:int, ban_until:int}> */
    private array $authFails = [];

    private array $handlers = [
        'pong' => [NodeEventHandlers::class, 'handlePong'],
        'node.status' => [NodeEventHandlers::class, 'handleNodeStatus'],
        'report.devices' => [NodeEventHandlers::class, 'handleDeviceReport'],
        'request.devices' => [NodeEventHandlers::class, 'handleDeviceRequest'],
    ];

    public function __construct(string $host, int $port)
    {
        TcpConnection::$defaultMaxPackageSize = self::MAX_PACKAGE_BYTES;
        $this->worker = new Worker("websocket://{$host}:{$port}");
        $this->worker->count = 1;
        $this->worker->name = 'levals-vpn-ws';
    }

    public function run(): void
    {
        $this->setupLogging();
        $this->setupCallbacks();
        Worker::runAll();
    }

    private function setupLogging(): void
    {
        $logPath = storage_path('logs');
        if (!is_dir($logPath)) mkdir($logPath, 0775, true);
        Worker::$logFile = $logPath . '/vpn-ws-server.log';
        Worker::$pidFile = $logPath . '/vpn-ws-server.pid';
        Worker::$stdoutFile = '/dev/null';
    }

    private function setupCallbacks(): void
    {
        $this->worker->onWorkerStart = [$this, 'onWorkerStart'];
        $this->worker->onConnect = [$this, 'onConnect'];
        $this->worker->onWebSocketConnect = [$this, 'onWebSocketConnect'];
        $this->worker->onMessage = [$this, 'onMessage'];
        $this->worker->onClose = [$this, 'onClose'];
    }

    /** mỗi lần xử lý là một "yêu cầu" mới với lõi cũ: xoá bộ nhớ đệm theo yêu cầu, MySQL ping lại kết nối */
    private static function fresh(): void { $GLOBALS['__rq'] = []; $GLOBALS['__rqid'] = ($GLOBALS['__rqid'] ?? 0) + 1; }
    private static function log(string $m): void { Worker::log('[WS] ' . $m); }

    public function onWorkerStart(Worker $worker): void
    {
        self::log('Worker started');
        $this->setupTimers();
    }

    private function setupTimers(): void
    {
        Cache::put(self::HEARTBEAT_CACHE_KEY, time(), self::HEARTBEAT_TTL);
        Timer::add(self::HEARTBEAT_INTERVAL, function () {
            Cache::put(self::HEARTBEAT_CACHE_KEY, time(), self::HEARTBEAT_TTL);
            Cache::put('vpn:ws:nodes', NodeRegistry::getConnectedNodeIds(), 120);
        });

        Timer::add(60, function () {
            $now = time();
            foreach ($this->authFails as $ip => $rec) {
                if ($rec['ban_until'] < $now && $now - $rec['window'] > 120) unset($this->authFails[$ip]);
            }
        });

        Timer::add(self::PING_INTERVAL, function () {
            $seen = [];
            foreach (NodeRegistry::getConnectedNodeIds() as $id) if ($c = NodeRegistry::get($id)) { $o = spl_object_id($c); if (!isset($seen[$o])) { $seen[$o] = 1; $c->send(json_encode(['event' => 'ping'])); } }
            foreach (NodeRegistry::getConnectedMachineIds() as $id) if ($c = NodeRegistry::getMachine($id)) { $o = spl_object_id($c); if (!isset($seen[$o])) { $seen[$o] = 1; $c->send(json_encode(['event' => 'ping'])); } }
        });

        // thiết bị: node có báo cáo mới → đẩy trạng thái thiết bị toàn hệ thống cho các node đang nối (như device:push_pending_nodes)
        Timer::add(10, function () {
            if (!NodeRegistry::popDevicesPending()) return;
            self::fresh();
            foreach (NodeRegistry::getConnectedNodeIds() as $id) { try { NodeEventHandlers::pushDeviceStateToNode($id); } catch (\Throwable $e) { self::log("sync.devices #$id lỗi: " . $e->getMessage()); } }
        });

        // người dùng: thay cho kênh Redis node:push của Xboard
        $ver = null;
        Timer::add(1, function () use (&$ver) {
            if (!NodeRegistry::count()) return;
            self::fresh();
            $v = pxUsersVersion();
            $full = [];
            foreach (NodeRegistry::getConnectedNodeIds() as $id) {
                if (Cache::pull("ws:full:{$id}")) $full[] = $id;
                if (Cache::pull("ws:probe:{$id}")) NodeRegistry::send($id, 'node.probe', ['ts' => time()]);
                if ($uv = Cache::pull("ws:update:{$id}")) NodeRegistry::send($id, 'node.update', ['version' => (string)$uv, 'ts' => time()]);
            }
            foreach ($full as $id) {
                $n = pxNode($id);
                if ($n && ($c = NodeRegistry::get($id))) {
                    if (!empty($c->isNative)) $n['__is_native'] = true;
                    NodeEventHandlers::pushFullSync($c, $n);
                }
            }
            if ($v === $ver) return;
            $ver = $v;
            foreach (NodeRegistry::getConnectedNodeIds() as $id) { try { $this->syncUsers($id); } catch (\Throwable $e) { self::log("sync users #$id lỗi: " . $e->getMessage()); } }
        });

        // cấu hình: so băm 5 s; 60 s đối chiếu lại người dùng (phòng sót); tắt WS trong admin → đóng để node về REST
        $tick = 0;
        Timer::add(5, function () use (&$tick) {
            if (!NodeRegistry::count()) return;
            $tick++; self::fresh();
            if (setting('px_ws_on', '1') === '0') { foreach (NodeRegistry::getConnectedNodeIds() as $id) NodeRegistry::get($id)?->close(); return; }
            foreach (NodeRegistry::getConnectedNodeIds() as $id) {
                try {
                    $conn = NodeRegistry::get($id);
                    $n = pxNode($id);
                    if (!$n) { $conn?->close(); continue; }
                    if ($conn && !empty($conn->isNative)) $n['__is_native'] = true;
                    $cfg = pxNodeConfig($n); $h = sha1(json_encode($cfg));
                    if ($h !== NodeRegistry::sent($id)['cfg']) { NodeRegistry::send($id, 'sync.config', ['config' => $cfg]); NodeRegistry::remember($id, null, $h); }
                    if ($tick % 12 === 0) $this->syncUsers($id);
                } catch (\Throwable $e) { self::log("sync config #$id lỗi: " . $e->getMessage()); }
            }
        });
    }

    /** gửi phần chênh lệch người dùng như NodeSyncService::notifyUserChanged của Xboard */
    private function syncUsers(int $nodeId): void
    {
        $n = pxNode($nodeId); if (!$n) return;
        $users = pxNodeUsers($n);
        $new = []; foreach ($users as $u) $new[(int)$u['id']] = $u;
        $old = NodeRegistry::sent($nodeId)['users'];
        $add = []; foreach ($new as $id => $u) if (!isset($old[$id]) || $old[$id] != $u) $add[] = $u;
        $rem = []; foreach ($old as $id => $u) if (!isset($new[$id])) $rem[] = ['id' => $id];
        if (!$add && !$rem) return;
        if ($new && count($add) + count($rem) > self::DELTA_MAX) NodeRegistry::send($nodeId, 'sync.users', ['users' => array_values($new)]);
        else {
            if ($rem) NodeRegistry::send($nodeId, 'sync.user.delta', ['action' => 'remove', 'users' => $rem]);
            if ($add) NodeRegistry::send($nodeId, 'sync.user.delta', ['action' => 'add', 'users' => $add]);
        }
        NodeRegistry::remember($nodeId, array_values($new));
    }

    public function onConnect(TcpConnection $conn): void
    {
        // giới hạn tổng kết nối (chống mở hàng loạt kết nối chưa xác thực để vắt kiệt tài nguyên)
        if (count($this->worker->connections) > 2000) { $conn->close(); return; }
        $conn->authTimer = Timer::add(self::AUTH_TIMEOUT, function () use ($conn) {
            if (empty($conn->nodeId) && empty($conn->machineNodeIds)) $conn->close(json_encode(['event' => 'error', 'data' => ['message' => 'auth timeout']]));
        }, [], false);
    }

    private function isIpBanned(string $ip): bool
    {
        if ($ip === '') return false;
        $rec = $this->authFails[$ip] ?? null;
        return $rec !== null && $rec['ban_until'] > time();
    }

    private function recordAuthFail(string $ip): void
    {
        if ($ip === '') return;
        $now = time();
        $rec = $this->authFails[$ip] ?? ['cnt' => 0, 'window' => $now, 'ban_until' => 0];
        if ($now - $rec['window'] > 60) {
            $rec = ['cnt' => 1, 'window' => $now, 'ban_until' => 0];
        } else {
            $rec['cnt']++;
        }
        if ($rec['cnt'] >= self::AUTH_FAIL_LIMIT) {
            $rec['ban_until'] = $now + self::AUTH_BAN_SECS;
            self::log("Rate-limited IP {$ip} for " . self::AUTH_BAN_SECS . "s after {$rec['cnt']} failed WS auth attempts");
        }
        $this->authFails[$ip] = $rec;
    }

    private static function extractHeader($httpMessage, string $name): string
    {
        if ($httpMessage instanceof \Workerman\Protocols\Http\Request) {
            return trim((string)($httpMessage->header($name) ?? ''));
        }
        if (is_string($httpMessage) && preg_match('/^' . preg_quote($name, '/') . ':\s*([^\r\n]+)/im', $httpMessage, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    /** SEC-008: Chỉ tin cậy X-Real-IP / X-Forwarded-For từ loopback/trusted proxy và CF-Connecting-IP từ dải Cloudflare hợp lệ */
    private static function resolveClientIp(TcpConnection $conn, $httpMessage): string
    {
        $remote = (string)$conn->getRemoteIp();
        if ($remote === '') return '';
        $isTrustedLocal = isLoopback($remote);
        if (!$isTrustedLocal) {
            foreach (array_filter(array_map('trim', explode(',', (string)env('TRUSTED_PROXIES', '127.0.0.1')))) as $tp) {
                if ($tp === '*') break;
                if (str_contains($tp, '/') ? ipInNet($remote, $tp) : $remote === $tp) {
                    $isTrustedLocal = true;
                    break;
                }
            }
        }
        $candidate = $remote;
        if ($isTrustedLocal) {
            $realIp = self::extractHeader($httpMessage, 'x-real-ip');
            $xff = trim(explode(',', self::extractHeader($httpMessage, 'x-forwarded-for'))[0] ?? '');
            if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP)) {
                $candidate = $realIp;
            } elseif ($xff !== '' && filter_var($xff, FILTER_VALIDATE_IP)) {
                $candidate = $xff;
            }
        }
        $cfIp = self::extractHeader($httpMessage, 'cf-connecting-ip');
        if ($cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) && ($isTrustedLocal || defined('CF_NETS'))) {
            $fromCf = false;
            if (defined('CF_NETS')) {
                foreach (CF_NETS as $net) {
                    if (ipInNet($candidate, $net) || ipInNet($remote, $net)) { $fromCf = true; break; }
                }
            }
            if ($fromCf) return $cfIp;
        }
        return $candidate;
    }

    public function onWebSocketConnect(TcpConnection $conn, $httpMessage): void
    {
        $conn->maxPackageSize = self::MAX_PACKAGE_BYTES;
        $qs = '';
        if (is_string($httpMessage)) $qs = (string)(parse_url($httpMessage, PHP_URL_QUERY) ?? '');
        elseif ($httpMessage instanceof \Workerman\Protocols\Http\Request) $qs = (string)$httpMessage->queryString();
        parse_str($qs, $params);

        $clientIp = self::resolveClientIp($conn, $httpMessage);
        if ($this->isIpBanned($clientIp)) {
            if (isset($conn->authTimer)) Timer::del($conn->authTimer);
            $conn->close("HTTP/1.1 429 Too Many Requests\r\nConnection: close\r\n\r\n", true);
            return;
        }

        // Ưu tiên nhận token từ HTTP Header (không lộ trên URL / log WAF / CDN), vẫn tương thích ngược query string
        $hdrToken = self::extractHeader($httpMessage, 'x-node-token');
        if ($hdrToken === '') {
            $authHdr = self::extractHeader($httpMessage, 'authorization');
            if (stripos($authHdr, 'bearer ') === 0) $hdrToken = trim(substr($authHdr, 7));
        }
        if ($hdrToken !== '') $params['token'] = $hdrToken;


        $hdrNodeId = self::extractHeader($httpMessage, 'x-node-id');
        if ($hdrNodeId !== '' && empty($params['node_id'])) $params['node_id'] = $hdrNodeId;

        $params['__ip'] = $clientIp;
        $params['__ua'] = self::extractHeader($httpMessage, 'user-agent');

        if (isset($conn->authTimer)) Timer::del($conn->authTimer);
        // xác thực sau khi bắt tay xong (Workerman gửi 101 sau callback này) → node đọc được lý do lỗi thay vì "handshake hỏng"
        Timer::add(0.001, fn() => $this->authenticate($conn, $params), [], false);
    }

    private function authenticate(TcpConnection $conn, array $params): void
    {
        self::fresh();
        try {
            if (setting('px_ws_on', '1') === '0') { $conn->close(json_encode(['event' => 'error', 'data' => ['message' => 'websocket disabled']])); return; }
            if (!empty($params['machine_id'])) $this->authenticateMachine($conn, $params); else $this->authenticateNode($conn, $params);
        } catch (\Throwable $e) { self::log('auth lỗi: ' . $e->getMessage()); $conn->close(json_encode(['event' => 'error', 'data' => ['message' => 'server error']])); }
    }

    private function authenticateNode(TcpConnection $conn, array $params): void
    {
        $clientIp = (string)($params['__ip'] ?? '');
        $ua = (string)($params['__ua'] ?? '');
        $token = (string)($params['token'] ?? ''); $nodeId = (int)($params['node_id'] ?? 0);
        $serverToken = pxToken();
        $node = $nodeId ? pxNode($nodeId) : null;
        if (!$node || !empty($node['parent_id'])) {
            $this->recordAuthFail($clientIp);
            $conn->close(json_encode(['event' => 'error', 'data' => ['message' => 'node not found']]));
            return;
        }
        $nodeTok = (string)($node['node_token'] ?? '');
        $isMaster = ($token !== '' && (($serverToken !== '' && hash_equals($serverToken, $token)) || ($nodeTok !== '' && hash_equals($nodeTok, $token))));
        if (!$isMaster) {
            $this->recordAuthFail($clientIp);
            $conn->close(json_encode(['event' => 'error', 'data' => ['message' => 'invalid token']]));
            return;
        }
        unset($this->authFails[$clientIp]);
        $conn->nodeId = $nodeId;
        $conn->isNative = (stripos($ua, 'levals-node') !== false);
        if ($conn->isNative) $node['__is_native'] = true;
        NodeRegistry::add($nodeId, $conn);
        Cache::put("node_ws_alive:{$nodeId}", true, 86400);
        // 2.0.9: KHÔNG xoá px_alive khi nối (Xboard có clearAllNodeDevices) — Xboard-Node chỉ báo IP khi danh sách đổi,
        // xoá đi thì thiết bị đang dùng biến mất cho tới khi khách đổi IP. Bản ghi cũ tự hết hạn qua "online" trong /report.
        pxTouch($node, true);
        Cache::put('vpn:ws:nodes', NodeRegistry::getConnectedNodeIds(), 120);
        $conn->send(json_encode(['event' => 'auth.success', 'data' => ['node_id' => $nodeId]]));
        NodeEventHandlers::pushFullSync($conn, $node);
        self::log("Node#{$nodeId} connected from {$clientIp} (" . NodeRegistry::count() . ')');
    }

    private function authenticateMachine(TcpConnection $conn, array $params): void
    {
        $clientIp = (string)($params['__ip'] ?? '');
        $machineId = (int)($params['machine_id'] ?? 0); $token = (string)($params['token'] ?? '');
        $m = function_exists('pxMachine') ? pxMachine($machineId) : null;
        if (!$m || $token === '' || !hash_equals((string)$m['token'], $token)) {
            $this->recordAuthFail($clientIp);
            $conn->close(json_encode(['event' => 'error', 'data' => ['message' => 'invalid machine credentials']]));
            return;
        }
        unset($this->authFails[$clientIp]);
        db()->prepare('UPDATE px_machines SET last_seen = ? WHERE id = ?')->execute([lnow(), $machineId]);
        $s = db()->prepare('SELECT id FROM px_nodes WHERE machine_id = ? AND parent_id IS NULL ORDER BY sort, id'); $s->execute([$machineId]);
        $nodeIds = array_map('intval', $s->fetchAll(\PDO::FETCH_COLUMN));
        NodeRegistry::addMachine($machineId, $conn);
        foreach ($nodeIds as $id) { NodeRegistry::add($id, $conn); Cache::put("node_ws_alive:{$id}", true, 86400); }
        $conn->machineId = $machineId; $conn->machineNodeIds = $nodeIds;
        $conn->send(json_encode(['event' => 'auth.success', 'data' => ['machine_id' => $machineId, 'node_ids' => $nodeIds]]));
        foreach ($nodeIds as $id) if ($n = pxNode($id)) NodeEventHandlers::pushFullSync($conn, $n);
        self::log("Machine#{$machineId} connected, nodes: " . implode(',', $nodeIds));
    }

    public function onMessage(TcpConnection $conn, $data): void
    {
        $msg = json_decode((string)$data, true);
        if (!is_array($msg)) return;
        $event = (string)($msg['event'] ?? '');
        $payload = $msg['data'] ?? [];
        if (is_string($payload)) $payload = json_decode($payload, true) ?: [];
        if (!is_array($payload)) $payload = [];
        self::fresh();
        try {
            if (!empty($conn->machineNodeIds)) {   // máy: node_id nằm trong data
                if ($event === 'pong') { foreach ($conn->machineNodeIds as $nid) Cache::put("node_ws_alive:{$nid}", true, 86400); return; }
                $nodeId = (int)($payload['node_id'] ?? 0);
                if ($nodeId <= 0 || !in_array($nodeId, $conn->machineNodeIds, true)) return;
                if (isset($this->handlers[$event])) ($this->handlers[$event])($conn, $nodeId, $payload);
                return;
            }
            $nodeId = (int)($conn->nodeId ?? 0);
            if ($nodeId && isset($this->handlers[$event])) ($this->handlers[$event])($conn, $nodeId, $payload);
        } catch (\Throwable $e) { self::log("$event lỗi: " . $e->getMessage()); }
    }

    public function onClose(TcpConnection $conn): void
    {
        $ids = !empty($conn->machineNodeIds) ? $conn->machineNodeIds : (!empty($conn->nodeId) ? [(int)$conn->nodeId] : []);
        if (!$ids) return;
        self::fresh();
        foreach ($ids as $nodeId) {
            NodeRegistry::remove($nodeId, $conn);
            Cache::forget("node_ws_alive:{$nodeId}");
            NodeRegistry::markDevicesPending($nodeId);   // 2.0.9: giữ px_alive (node vẫn gửi /report với "online" qua REST)
        }
        if (!empty($conn->machineId)) NodeRegistry::removeMachine((int)$conn->machineId, $conn);
        self::log((!empty($conn->machineId) ? "Machine#{$conn->machineId}" : "Node#{$ids[0]}") . ' disconnected (' . NodeRegistry::count() . ')');
    }
}
