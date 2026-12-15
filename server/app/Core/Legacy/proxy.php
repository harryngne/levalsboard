<?php
/*
 * Bản 11.9 · Quản lý node proxy (tương thích Xboard-Node: github.com/cedar2025/Xboard-Node)
 *
 * Web đóng vai "panel Xboard" cho node:
 *   POST /api/v2/server/handshake                 → websocket tắt, node tự hỏi định kỳ (REST)
 *   GET  /api/v1|v2/server/UniProxy/config        → cấu hình node (có ETag / 304)
 *   GET  /api/v1|v2/server/UniProxy/user          → người dùng được phép (id, uuid, speed_limit, device_limit)
 *   POST /api/v2/server/report                    → lưu lượng + IP online + tình trạng máy (gộp)
 *   POST …/push · …/alive · …/status · GET …/alivelist (giao thức cũ v1)
 * Xác thực: token chung (settings.px_token) + node_id (+ node_type tuỳ chọn) — giống Xboard.
 *
 * Cấu hình giao thức (protocol_settings) giữ đúng cấu trúc của Xboard (app/Models/Server.php), cách sinh link /
 * Clash Meta / sing-box chuyển từ app/Protocols của Xboard (MIT License, © Tokumeikoi / cedar2025).
 */
declare(strict_types=1);

const PX_TYPES = ['vless', 'vmess', 'trojan', 'shadowsocks', 'hysteria', 'tuic', 'anytls', 'socks', 'naive', 'http', 'mieru', 'snell', 'mixed', 'wireguard'];
const PX_TYPE_ALIAS = ['v2ray' => 'vmess', 'hysteria2' => 'hysteria', 'v2node' => null];
const PX_TPL_NAMES = ['clashmeta', 'clash', 'stash', 'singbox', 'surge', 'surfboard'];
const PX_SS2022 = ['2022-blake3-aes-128-gcm' => [16, 16], '2022-blake3-aes-256-gcm' => [32, 32], '2022-blake3-chacha20-poly1305' => [32, 32]];
const PX_NODE_LATEST_FLOOR = '0.41.0';

/* ======================= Tiện ích ======================= */
/** 2.26.0 · Levals FleetOTA™ v2 (Levals tự phát triển): tự động lấy bản phát hành mới nhất từ GitHub Releases (lưu đệm 10 phút)
 *  và chọn phiên bản cao nhất giữa bản sàn tích hợp, bản trên GitHub và bản admin nhập tay — khắc phục triệt để lỗi kẹt phiên bản cũ trong CSDL. */
function pxNodeLatestVersion(bool $forceRefresh = false): string {
    $best = PX_NODE_LATEST_FLOOR;
    $manual = preg_replace('/^v/i', '', trim((string)setting('px_node_latest', '')));
    if (preg_match('/^\d+\.\d+\.\d+$/D', $manual) && version_compare($manual, $best, '>')) {
        $best = $manual;
    }
    $cacheKey = 'px:gh_node_latest';
    $ghVer = '';
    if (!$forceRefresh) {
        try {
            $cached = \Illuminate\Support\Facades\Cache::get($cacheKey);
            if (is_string($cached)) $ghVer = $cached;
        } catch (\Throwable $e) {}
    }
    if ($forceRefresh || $ghVer === '') {
        if ($forceRefresh || $ghVer !== 'none') {
            $fetched = 'none';
            try {
                [$st, , $j] = ptHttp(
                    'https://api.github.com/repos/harryngne/levals-node-dist/releases/latest',
                    'GET',
                    null,
                    ['Accept: application/vnd.github+json', 'User-Agent: LevalsBoard-FleetOTA'],
                    3
                );
                if ($st === 200 && is_array($j) && !empty($j['tag_name'])) {
                    $cand = preg_replace('/^v/i', '', trim((string)$j['tag_name']));
                    if (preg_match('/^\d+\.\d+\.\d+$/D', $cand)) $fetched = $cand;
                }
            } catch (\Throwable $e) {}
            try {
                \Illuminate\Support\Facades\Cache::put($cacheKey, $fetched, $fetched !== 'none' ? 600 : 60);
            } catch (\Throwable $e) {}
            $ghVer = $fetched;
        }
    }
    if (preg_match('/^\d+\.\d+\.\d+$/D', $ghVer) && version_compare($ghVer, $best, '>')) {
        $best = $ghVer;
    }
    return $best;
}

/** Ghi trạng thái FleetOTA trực tiếp vào cột `metrics.ota` của node mà không làm mất các số liệu khác. */
function pxNodeSetOtaMetric(int $nid, ?array $ota): void {
    $s = db()->prepare('SELECT metrics FROM px_nodes WHERE id = ?');
    $s->execute([$nid]);
    $raw = $s->fetchColumn();
    if ($raw === false) return;
    $m = pxJ(is_string($raw) ? $raw : null, []);
    if (!is_array($m)) $m = [];
    if ($ota === null) unset($m['ota']);
    else $m['ota'] = $ota;
    db()->prepare('UPDATE px_nodes SET metrics = ? WHERE id = ?')
        ->execute([$m ? json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, $nid]);
}

/** Kiểm tra lệnh cập nhật OTA đang chờ qua kênh HTTPS REST cho node `#$n['id']`. */
const PX_UNLOCK_LABELS = ['chatgpt' => 'ChatGPT', 'netflix' => 'Netflix', 'youtube' => 'YouTube', 'tiktok' => 'TikTok', 'claude' => 'Claude', 'gemini' => 'Gemini', 'prime' => 'Prime Video', 'disney' => 'Disney+'];
function pxPendingRestOta(array $n): ?string {
    $nid = (int)($n['id'] ?? 0);
    if ($nid <= 0) return null;
    try {
        $target = trim((string)\Illuminate\Support\Facades\Cache::get("ota:rest:{$nid}", ''));
    } catch (\Throwable $e) {
        return null;
    }
    if (!preg_match('/^(\d+\.\d+\.\d+)(@quiet|@rollback)?$/D', $target, $tm)) return null;   // 2.50: "@quiet" = QuietUpdate (node ≥ 0.60); 2.59: "@rollback" = quay về bản cũ (node ≥ 0.65)
    $cur = (string)($n['node_ver'] ?? '');
    if (preg_match('#levals-node/(\d+\.\d+\.\d+)#i', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''), $uam)) {
        $cur = $uam[1];
    }
    $rb = ($tm[2] ?? '') === '@rollback';
    if ($cur !== '' && ($rb ? version_compare($cur, $tm[1], '==') : version_compare($cur, $tm[1], '>='))) {
        try { \Illuminate\Support\Facades\Cache::forget("ota:rest:{$nid}"); } catch (\Throwable $e) {}
        return null;
    }
    return $target;
}

/** Kiểm tra một IP có thuộc dải Anycast CDN của Cloudflare hay không (tránh gom nhầm 2 VPS khác nhau dùng chung proxy CDN). */
function pxIsCloudflareIp(string $ip): bool {
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP)) return false;
    if (str_contains($ip, ':')) {
        foreach (['2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32'] as $n6) {
            if (ipInNet($ip, $n6)) return true;
        }
        return false;
    }
    if (defined('CF_NETS')) {
        foreach (CF_NETS as $n4) {
            if (ipInNet($ip, $n4)) return true;
        }
    }
    return false;
}

/**
 * Xác định định danh máy chủ vật lý (VPS IP / Machine) thực tế của một node gốc:
 *  1) Ưu tiên IP kết nối thực tế mà chính tiến trình levals-node gọi về Panel (`node_ip4` / `node_ip6`) — chính xác 100%
 *     ngay cả khi từng instance đặt tên miền con khác nhau hoặc bọc sau Cloudflare / Relay.
 *  2) Kế đến kiểm tra trường `host` nếu là địa chỉ IP trực tiếp (không phải IP Anycast Cloudflare) hoặc phân giải DNS có cache.
 *  3) Kế đến `machine_id` (nếu cấu hình chế độ Máy), cuối cùng dự phòng `node:<id>`.
 *
 * @return array{key:string, ip:string}
 */
function pxNodeVpsIdentity(array $node, bool $allowDnsResolve = false): array {
    if (!empty($node['parent_id'])) {
        return ['key' => 'parent:' . (int)$node['parent_id'], 'ip' => ''];
    }
    $ip4 = trim((string)($node['node_ip4'] ?? ''));
    if ($ip4 !== '' && filter_var($ip4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && !pxIsCloudflareIp($ip4)) {
        return ['key' => 'ip:' . $ip4, 'ip' => $ip4];
    }
    $ip6 = strtolower(trim((string)($node['node_ip6'] ?? '')));
    if ($ip6 !== '' && filter_var($ip6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && !pxIsCloudflareIp($ip6)) {
        $norm6 = @inet_ntop((string)@inet_pton($ip6)) ?: $ip6;
        return ['key' => 'ip:' . $norm6, 'ip' => $norm6];
    }
    $h = strtolower(trim((string)($node['host'] ?? ''), '[] '));
    if ($h !== '' && filter_var($h, FILTER_VALIDATE_IP)) {
        if (!pxIsCloudflareIp($h)) {
            $norm = str_contains($h, ':') ? (@inet_ntop((string)@inet_pton($h)) ?: $h) : $h;
            return ['key' => 'ip:' . $norm, 'ip' => $norm];
        }
    } elseif ($h !== '' && preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $h)) {
        $ck = 'px:host_dns:' . md5($h);
        $cachedIp = null;
        try {
            $cachedIp = \Illuminate\Support\Facades\Cache::get($ck);
            if ($cachedIp === null && $allowDnsResolve) {
                $res = @gethostbyname($h);
                $cachedIp = ($res && $res !== $h && filter_var($res, FILTER_VALIDATE_IP)) ? $res : '';
                \Illuminate\Support\Facades\Cache::put($ck, $cachedIp, 1800);
            }
        } catch (\Throwable $e) {}
        if (is_string($cachedIp) && $cachedIp !== '' && filter_var($cachedIp, FILTER_VALIDATE_IP) && !pxIsCloudflareIp($cachedIp)) {
            return ['key' => 'ip:' . $cachedIp, 'ip' => $cachedIp];
        }
    }
    if (!empty($node['machine_id'])) {
        return ['key' => 'machine:' . (int)$node['machine_id'], 'ip' => ''];
    }
    return ['key' => 'node:' . (int)($node['id'] ?? 0), 'ip' => ''];
}

/**
 * Gom nhóm toàn bộ các instance node gốc chạy trên cùng 1 máy chủ vật lý (cùng 1 IP VPS hoặc cùng `machine_id`).
 *
 * @param array<int, array> $allNodes
 * @return array{clusters: array<string, array{key:string, ip:string, nodes:array<int,array>}>, node_key: array<int, string>}
 */
function pxGroupNodesByVps(array $allNodes, bool $allowDnsResolve = false): array {
    $roots = array_values(array_filter($allNodes, static fn($r) => empty($r['parent_id'])));
    $identities = [];
    $machineToIp = [];
    $hostToIp = [];

    foreach ($roots as $r) {
        $nid = (int)$r['id'];
        $idInfo = pxNodeVpsIdentity($r, $allowDnsResolve);
        $identities[$nid] = $idInfo;
        if (str_starts_with($idInfo['key'], 'ip:')) {
            if (!empty($r['machine_id']) && !isset($machineToIp[(int)$r['machine_id']])) {
                $machineToIp[(int)$r['machine_id']] = $idInfo;
            }
            $h = strtolower(trim((string)($r['host'] ?? ''), '[] '));
            if ($h !== '' && !filter_var($h, FILTER_VALIDATE_IP) && !isset($hostToIp[$h])) {
                $hostToIp[$h] = $idInfo;
            }
        }
    }

    $clusters = [];
    $nodeKey = [];
    foreach ($roots as $r) {
        $nid = (int)$r['id'];
        $idInfo = $identities[$nid];
        if (!str_starts_with($idInfo['key'], 'ip:')) {
            $mid = (int)($r['machine_id'] ?? 0);
            $h = strtolower(trim((string)($r['host'] ?? ''), '[] '));
            if ($mid > 0 && isset($machineToIp[$mid])) {
                $idInfo = $machineToIp[$mid];
            } elseif ($h !== '' && isset($hostToIp[$h])) {
                $idInfo = $hostToIp[$h];
            }
        }
        $k = $idInfo['key'];
        if (!isset($clusters[$k])) {
            $clusters[$k] = ['key' => $k, 'ip' => $idInfo['ip'], 'nodes' => []];
        } elseif ($clusters[$k]['ip'] === '' && $idInfo['ip'] !== '') {
            $clusters[$k]['ip'] = $idInfo['ip'];
        }
        $clusters[$k]['nodes'][] = $r;
        $nodeKey[$nid] = $k;
    }

    return ['clusters' => $clusters, 'node_key' => $nodeKey];
}

/**
 * Đính kèm thông tin cụm đa instance cùng IP (`vps_key`, `vps_ip`, `vps_instances`, `vps_primary_id`, `vps_sibling_ids`)
 * và đồng bộ trực tiếp thanh tiến trình OTA (0% → 100%) từ instance đại diện sang mọi instance anh em trên cùng VPS.
 */
function pxEnrichSameVpsOut(array $nodesOut, array $rawNodes): array {
    $grouped = pxGroupNodesByVps($rawNodes, false);
    $outById = [];
    foreach ($nodesOut as $idx => $no) {
        $outById[(int)$no['id']] = $idx;
    }

    foreach ($grouped['clusters'] as $k => $cl) {
        $cNodes = $cl['nodes'];
        $count = count($cNodes);
        $ids = array_map(static fn($r) => (int)$r['id'], $cNodes);
        $primaryId = $ids[0] ?? 0;
        foreach ($ids as $cid) {
            if (isset($outById[$cid]) && ($nodesOut[$outById[$cid]]['state'] ?? '') === 'online') {
                $primaryId = $cid;
                break;
            }
        }

        // Tìm instance đại diện đang kéo gói OTA thực tế trên VPS này (nếu có nhiều instance cùng IP)
        $leaderId = 0;
        $leaderOta = null;
        $bestRank = -1;
        if ($count > 1) {
            foreach ($ids as $cid) {
                if (!isset($outById[$cid])) continue;
                $no = $nodesOut[$outById[$cid]];
                $o = $no['metrics']['ota'] ?? null;
                if (!is_array($o) || empty($o['target']) || !empty($o['leader_id'])) continue;
                $curVer = (string)($no['node_ver'] ?? '');
                if ($curVer !== '' && version_compare($curVer, (string)$o['target'], '>=')) continue;
                $age = time() - (int)($o['at'] ?? 0);
                if (($o['state'] ?? '') !== 'error' && $age > 240) continue;
                $stateRank = match ((string)($o['state'] ?? '')) {
                    'restarting' => 400,
                    'verifying' => 300,
                    'downloading' => 200,
                    'error' => 150,
                    'queued' => 50,
                    default => 10,
                } + (int)($o['progress'] ?? 0);
                if ($stateRank > $bestRank) {
                    $bestRank = $stateRank;
                    $leaderId = $cid;
                    $leaderOta = $o;
                }
            }
        }

        foreach ($ids as $cid) {
            if (!isset($outById[$cid])) continue;
            $idx = $outById[$cid];
            $nodesOut[$idx]['vps_key'] = $k;
            $nodesOut[$idx]['vps_ip'] = $cl['ip'] !== '' ? $cl['ip'] : null;
            $nodesOut[$idx]['vps_instances'] = $count;
            $nodesOut[$idx]['vps_primary_id'] = $primaryId;
            $nodesOut[$idx]['vps_sibling_ids'] = array_values(array_filter($ids, static fn($x) => $x !== $cid));

            if ($leaderOta !== null && $cid !== $leaderId) {
                $curVer = (string)($nodesOut[$idx]['node_ver'] ?? '');
                $targetVer = (string)$leaderOta['target'];
                if ($curVer === '' || version_compare($curVer, $targetVer, '<')) {
                    $ownOta = $nodesOut[$idx]['metrics']['ota'] ?? null;
                    $isFollower = !is_array($ownOta) || !empty($ownOta['leader_id']) || (($ownOta['state'] ?? '') === 'queued' && (int)($ownOta['progress'] ?? 0) <= 5);
                    if ($isFollower) {
                        if (!is_array($nodesOut[$idx]['metrics'])) $nodesOut[$idx]['metrics'] = [];
                        $ipNote = $cl['ip'] !== '' ? " ({$cl['ip']})" : '';
                        $baseMsg = trim((string)($leaderOta['message'] ?? ''));
                        $nodesOut[$idx]['metrics']['ota'] = [
                            'state' => $leaderOta['state'],
                            'target' => $targetVer,
                            'progress' => (int)($leaderOta['progress'] ?? 0),
                            'downloaded_bytes' => (int)($leaderOta['downloaded_bytes'] ?? 0),
                            'total_bytes' => (int)($leaderOta['total_bytes'] ?? 0),
                            'leader_id' => $leaderId,
                            'message' => "Đồng bộ cùng IP{$ipNote} theo #{$leaderId}" . ($baseMsg !== '' ? " · {$baseMsg}" : ''),
                            'at' => (int)($leaderOta['at'] ?? time()),
                        ];
                    }
                }
            }
        }
    }

    return $nodesOut;
}

/** Tự động tìm thông tin đăng nhập SSH đã lưu cho một cụm VPS node (ưu tiên `machine_id`, sau đó đối chiếu cả IP thực `node_ip4`/`node_ip6` lẫn `host` của mọi instance cùng VPS trong `px_ssh_hosts`). */
function pxNodeFindSshCreds(array $node, array $siblings = []): ?array {
    $candidates = array_merge([$node], $siblings);
    if (function_exists('pxMachineSshCreds')) {
        foreach ($candidates as $cand) {
            if (!empty($cand['machine_id'])) {
                $mc = pxMachineSshCreds((int)$cand['machine_id']);
                if (is_array($mc) && $mc['host'] !== '' && (($mc['auth'] === 'key' && $mc['key'] !== '') || ($mc['auth'] !== 'key' && $mc['pass'] !== ''))) {
                    return $mc;
                }
            }
        }
    }
    if (!function_exists('pxSshHostCreds')) return null;

    $wantHosts = [];
    $wantIps = [];
    foreach ($candidates as $cand) {
        foreach (['node_ip4', 'node_ip6'] as $ik) {
            $rip = strtolower(trim((string)($cand[$ik] ?? ''), '[] '));
            if ($rip !== '' && filter_var($rip, FILTER_VALIDATE_IP) && !pxIsCloudflareIp($rip)) {
                $wantIps[$rip] = true;
            }
        }
        $nh = strtolower(trim((string)($cand['host'] ?? ''), '[] '));
        if ($nh !== '') {
            $wantHosts[$nh] = true;
            if (filter_var($nh, FILTER_VALIDATE_IP) && !pxIsCloudflareIp($nh)) {
                $wantIps[$nh] = true;
            }
        }
    }
    if (!$wantHosts && !$wantIps) return null;

    try {
        $rows = db()->query('SELECT * FROM px_ssh_hosts ORDER BY sort, id')->fetchAll();
    } catch (\Throwable $e) {
        return null;
    }

    foreach ($rows as $h) {
        $sh = strtolower(trim((string)($h['host'] ?? ''), '[] '));
        if ($sh === '') continue;
        $matched = isset($wantHosts[$sh]) || isset($wantIps[$sh]);
        if (!$matched) {
            $shIp = filter_var($sh, FILTER_VALIDATE_IP) ? $sh : (@gethostbyname($sh) ?: '');
            if ($shIp !== '' && filter_var($shIp, FILTER_VALIDATE_IP) && !pxIsCloudflareIp($shIp)) {
                if (isset($wantIps[strtolower($shIp)])) {
                    $matched = true;
                } else {
                    foreach (array_keys($wantHosts) as $wh) {
                        if (!filter_var($wh, FILTER_VALIDATE_IP)) {
                            $resolved = @gethostbyname($wh);
                            if ($resolved && $resolved !== $wh && !pxIsCloudflareIp($resolved) && strtolower($resolved) === strtolower($shIp)) {
                                $matched = true;
                                break;
                            }
                        }
                    }
                }
            }
        }
        if ($matched) {
            $c = pxSshHostCreds($h);
            if (($c['auth'] === 'key' && $c['key'] !== '') || ($c['auth'] !== 'key' && $c['pass'] !== '')) {
                return $c;
            }
        }
    }
    return null;
}

function pxJ(?string $s, $def = null) { if ($s === null || $s === '') return $def; $v = json_decode($s, true); return $v === null ? $def : $v; }
function pxGet($arr, string $path, $def = null) { foreach (explode('.', $path) as $k) { if (!is_array($arr) || !array_key_exists($k, $arr)) return $def; $arr = $arr[$k]; } return $arr ?? $def; }
function pxUuid(): string { $b = random_bytes(16); $b[6] = chr((ord($b[6]) & 0x0f) | 0x40); $b[8] = chr((ord($b[8]) & 0x3f) | 0x80); return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4)); }
function pxWrap6(string $h): string { return filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? "[$h]" : $h; }
function pxToken(): string {
    $t = (string)setting('px_token', '');
    if (strlen($t) < 16) { $t = bin2hex(random_bytes(16)); setSetting('px_token', $t); }
    return $t;
}
/** 2.0.7 · như Xboard: handshake chỉ bật WebSocket khi admin bật (mặc định BẬT, như server_ws_enable) VÀ máy chủ ws-server đang chạy
 *  (nhịp tim ws_server:heartbeat còn hạn) — ws-server không chạy thì node tiếp tục kéo REST, không bị treo chờ WS. */
function pxWsInfo(): array {
    if (setting('px_ws_on', '1') !== '1') return ['enabled' => false];
    try { if (!\Illuminate\Support\Facades\Cache::has(\App\WebSocket\NodeWorker::HEARTBEAT_CACHE_KEY)) return ['enabled' => false]; } catch (\Throwable $e) { return ['enabled' => false]; }
    $u = trim((string)setting('px_ws_url', ''));
    if ($u === '') {
        $orig = vpnSafeOrigin((string)setting('px_panel_host', ''));
        $u = preg_replace('#^http#i', 'ws', rtrim($orig, '/')) . '/ws';
    }
    return ['enabled' => true, 'ws_url' => $u];
}
/** 2.0.2 · Chặn QUIC (UDP 443) trên node có đường ra. 2.0.3 tạm tắt mặc định; 2.7.2 bật lại theo yêu cầu (migration 000590 đặt px_block_quic = 1, tắt được trong Cài đặt Proxy) */
function pxBlockQuic(): bool { return setting('px_block_quic', '1') === '1'; }
/** 2.13.1 · Nhận diện lưu lượng (Traffic Sniffing: TLS SNI / HTTP Host / QUIC SNI / BitTorrent DPI) trên levals-node — mặc định bật, tắt/bật trực tiếp trên giao diện web hoặc ghi đè riêng từng node */
function pxSniffing(): bool { return setting('px_sniffing', '1') === '1'; }
function pxSniffRouteOnly(): bool { return setting('px_sniff_route_only', '0') === '1'; }
/** 2.19.0 · Levals SmartEdge™ (Chống chặn SNI / DPI thông minh) & Levals Pulse™ (Kiểm toán đường ra & Mở khoá Streaming/AI) — Levals tự phát triển */
function pxDesyncMode(): string { $m = strtolower(trim((string)setting('px_desync_mode', 'off'))); return in_array($m, ['off', 'tls-record', 'tcp-sni', 'adaptive'], true) ? $m : 'off'; }
function pxDesyncDelay(): int { return max(0, min(50, (int)setting('px_desync_delay', '2'))); }
function pxUnlockProbe(): bool { return setting('px_unlock_probe', '1') === '1'; }
function pxIntervals(): array { return ['push_interval' => max(10, (int)setting('px_push', '60')), 'pull_interval' => max(10, (int)setting('px_pull', '60'))]; }
function pxNormType(?string $t): ?string { if ($t === null || $t === '') return null; $t = strtolower($t); if (array_key_exists($t, PX_TYPE_ALIAS)) return PX_TYPE_ALIAS[$t]; return in_array($t, PX_TYPES, true) ? $t : '__bad'; }
function pxUpsertStat(string $day, int $node, int $user, int $u, int $d): void {
    $sql = isMysql()
        ? 'INSERT INTO px_stat (day, node_id, user_id, u, d) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE u = u + VALUES(u), d = d + VALUES(d)'
        : 'INSERT INTO px_stat (day, node_id, user_id, u, d) VALUES (?,?,?,?,?) ON CONFLICT(day, node_id, user_id) DO UPDATE SET u = u + excluded.u, d = d + excluded.d';
    db()->prepare($sql)->execute([$day, $node, $user, $u, $d]);
    if ($u + $d <= 0) return;
    try {   // 2.37: lưu lượng theo giờ cho Báo cáo chuyên sâu (giờ nhận, UTC)
        $h = gmdate('Y-m-d H');
        db()->prepare(isMysql()
            ? 'INSERT INTO px_stat_hour (hour, node_id, user_id, u, d) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE u = u + VALUES(u), d = d + VALUES(d)'
            : 'INSERT INTO px_stat_hour (hour, node_id, user_id, u, d) VALUES (?,?,?,?,?) ON CONFLICT(hour, node_id, user_id) DO UPDATE SET u = u + excluded.u, d = d + excluded.d')->execute([$h, $node, $user, $u, $d]);
    } catch (\Throwable $e) { /* bảng chưa migrate */ }
}

/* ======================= Giá trị mặc định theo giao thức (như Xboard) ======================= */
function pxDefaults(string $type): array {
    $tlsS = ['server_name' => null, 'allow_insecure' => false, 'ech' => ['enabled' => false, 'config' => null, 'query_server_name' => null, 'key' => null, 'key_path' => null, 'config_path' => null]];
    $reality = ['server_name' => null, 'server_port' => '443', 'public_key' => null, 'private_key' => null, 'short_id' => null, 'allow_insecure' => false, 'auto_rotate' => false, 'server_name_pool' => []];
    $mux = ['enabled' => false, 'protocol' => 'h2mux', 'max_connections' => null, 'padding' => false, 'brutal' => ['enabled' => false, 'up_mbps' => null, 'down_mbps' => null]];
    $utls = ['enabled' => false, 'fingerprint' => 'chrome'];
    $adv = [
        'listen_ip'             => '',
        'accept_proxy_protocol' => false,
        'auto_out_ip'           => false,
        'send_through'          => '',
        'udp_fullcone'          => true,
        'sniffing_mode'         => 'auto',   // 'auto' (theo cài đặt chung) | 'on' | 'route_only' | 'off'
        'desync_mode'           => 'auto',   // 'auto' (theo cài đặt chung) | 'off' | 'tls-record' | 'tcp-sni' | 'adaptive'
        'desync_delay_ms'       => 2,
        'unlock_probe'          => 'auto',   // 'auto' (theo cài đặt chung) | 'on' | 'off'
        'user_tcp_limit'        => 0,
        'user_ip_limit'         => 0,
        'dynamic_speed'         => ['enable' => false, 'traffic_mb' => 500, 'periodic_sec' => 300, 'limit_mbps' => 10, 'expire_sec' => 1800],
        // Levals SudokuMask™ (2.34): lớp ngụy trang TCP Sudoku (Xray FinalMask) ngoài cùng — chỉ nhân native
        'sudoku_mask'           => ['enabled' => false, 'password' => '', 'ascii' => 'prefer_entropy', 'custom_table' => '', 'padding_min' => 0, 'padding_max' => 0],
        // Levals ShadowFront™ (2.36): ShadowTLS v3 trước VLESS / VMess / Trojan / AnyTLS — chỉ nhân native, hồ sơ sing-box
        'shadow_tls'            => ['enabled' => false, 'password' => '', 'handshake' => 'www.microsoft.com'],
    ];
    $proto = match ($type) {
        'trojan' => ['tls' => 1, 'network' => 'tcp', 'network_settings' => null, 'tls_settings' => $tlsS, 'reality_settings' => $reality, 'multiplex' => $mux, 'utls' => $utls],
        'vmess' => ['tls' => 0, 'network' => 'tcp', 'network_settings' => null, 'tls_settings' => $tlsS, 'multiplex' => $mux, 'utls' => $utls],
        'vless' => ['tls' => 2, 'flow' => 'xtls-rprx-vision', 'network' => 'tcp', 'network_settings' => null, 'tls_settings' => $tlsS, 'reality_settings' => $reality,
            'encryption' => ['enabled' => false, 'encryption' => null, 'decryption' => null], 'multiplex' => $mux, 'utls' => ['enabled' => true, 'fingerprint' => 'chrome']],
        'shadowsocks' => ['cipher' => '2022-blake3-aes-128-gcm', 'plugin' => null, 'plugin_opts' => null, 'server_psk' => '', 'multiplex' => $mux],
        'hysteria' => ['version' => 2, 'bandwidth' => ['up' => null, 'down' => null], 'obfs' => ['open' => false, 'type' => 'salamander', 'password' => null], 'tls' => $tlsS, 'hop_interval' => null],
        'tuic' => ['version' => 5, 'congestion_control' => 'bbr', 'alpn' => ['h3'], 'udp_relay_mode' => 'native', 'tls' => $tlsS],
        'anytls' => ['tls_mode' => 1, 'padding_scheme' => ['stop=8', '0=30-30', '1=100-400', '2=400-500,c,500-1000,c,500-1000,c,500-1000,c,500-1000', '3=9-9,500-1000', '4=500-1000', '5=500-1000', '6=500-1000', '7=500-1000'], 'tls' => $tlsS, 'network' => 'tcp', 'network_settings' => null, 'reality_settings' => $reality],
        'naive' => ['tls' => 1, 'network' => 'tcp', 'tls_settings' => $tlsS],
        'socks', 'http', 'mixed' => ['tls' => 0, 'tls_settings' => $tlsS],
        'mieru' => ['transport' => 'TCP', 'traffic_pattern' => '', 'mtu' => 1400, 'multiplex' => $mux],
        'snell' => ['cipher' => 'aes-128-gcm', 'version' => 3],
        'wireguard' => ['private_key' => null, 'mtu' => 1420, 'dns' => '1.1.1.1'],   // Levals WireGate™ (2.34): khoá node tự tạo khi lưu
        default => [],
    };
    return $proto ? ($proto + $adv) : [];
}
/** Trộn cài đặt người nhập vào mặc định, chỉ giữ khoá đã biết (như castSettingsWithConfig của Xboard) */
function pxMerge(array $def, $in): array {
    if (!is_array($in)) return $def;
    $out = [];
    foreach ($def as $k => $v) {
        $x = $in[$k] ?? null;
        if (is_array($v) && $v !== [] && !array_is_list($v)) $out[$k] = pxMerge($v, $x);
        elseif ($x === null || $x === '') $out[$k] = $v === [] ? null : $v;
        elseif (is_bool($v)) $out[$k] = (bool)$x;
        elseif (is_int($v)) $out[$k] = (int)$x;
        else $out[$k] = $x;
    }
    // network_settings là JSON tự do (Xboard cũng vậy)
    if (array_key_exists('network_settings', $def)) $out['network_settings'] = is_array($in['network_settings'] ?? null) && $in['network_settings'] ? $in['network_settings'] : null;
    return $out;
}
/** Làm sạch và kiểm tra các trường nâng cao cấp node trong protocol_settings trước khi lưu */
function pxCleanSettings(string $type, $in): array {
    $raw = is_array($in) ? $in : [];
    $ps = pxMerge(pxDefaults($type), $raw);
    if ($type === 'shadowsocks' && isset(PX_SS2022[$ps['cipher'] ?? ''])) {
        $needLen = PX_SS2022[$ps['cipher']][0];
        $decPsk = !empty($ps['server_psk']) ? base64_decode((string)$ps['server_psk'], true) : false;
        if (!is_string($decPsk) || strlen($decPsk) !== $needLen) {
            $ps['server_psk'] = base64_encode(random_bytes($needLen));
        }
    }
    $lip = trim((string)($raw['listen_ip'] ?? ''));
    if ($lip !== '' && !filter_var($lip, FILTER_VALIDATE_IP)) fail('IP lắng nghe (listen_ip) không hợp lệ.');
    $ps['listen_ip'] = $lip;
    $st = trim((string)($raw['send_through'] ?? ''));
    if ($st !== '' && !filter_var($st, FILTER_VALIDATE_IP)) fail('IP nguồn cố định (send_through) không hợp lệ.');
    $ps['send_through'] = $st;
    $ps['accept_proxy_protocol'] = !empty($raw['accept_proxy_protocol']);
    $ps['auto_out_ip'] = !empty($raw['auto_out_ip']);
    $ps['udp_fullcone'] = !array_key_exists('udp_fullcone', $raw) || !empty($raw['udp_fullcone']);
    $sm = strtolower(trim((string)($raw['sniffing_mode'] ?? '')));
    if (!in_array($sm, ['auto', 'on', 'route_only', 'off'], true)) {
        $sm = array_key_exists('sniffing', $raw) ? (!empty($raw['sniffing']) ? 'on' : 'off') : 'auto';
    }
    $ps['sniffing_mode'] = $sm;
    $dm = strtolower(trim((string)($raw['desync_mode'] ?? 'auto')));
    $ps['desync_mode'] = in_array($dm, ['auto', 'off', 'tls-record', 'tcp-sni', 'adaptive'], true) ? $dm : 'auto';
    $ps['desync_delay_ms'] = max(0, min(50, (int)($raw['desync_delay_ms'] ?? 2)));
    $up = strtolower(trim((string)($raw['unlock_probe'] ?? 'auto')));
    $ps['unlock_probe'] = in_array($up, ['auto', 'on', 'off'], true) ? $up : 'auto';
    $ps['user_tcp_limit'] = max(0, (int)($raw['user_tcp_limit'] ?? 0));
    $ps['user_ip_limit'] = max(0, (int)($raw['user_ip_limit'] ?? 0));
    $ds = is_array($raw['dynamic_speed'] ?? null) ? $raw['dynamic_speed'] : [];
    $ps['dynamic_speed'] = [
        'enable'       => !empty($ds['enable']),
        'traffic_mb'   => max(0, (int)($ds['traffic_mb'] ?? 500)),
        'periodic_sec' => max(10, (int)($ds['periodic_sec'] ?? 300)),
        'limit_mbps'   => max(0, (int)($ds['limit_mbps'] ?? 10)),
        'expire_sec'   => max(10, (int)($ds['expire_sec'] ?? 1800)),
    ];
    if (isset($ps['reality_settings']) && is_array($ps['reality_settings'])) {
        $pool = [];
        $srcPool = $raw['reality_settings']['server_name_pool'] ?? $ps['reality_settings']['server_name_pool'] ?? [];
        // Chấp nhận cả chuỗi (mỗi dòng / dấu phẩy một SNI) từ API/import, không chỉ mảng từ NodeForm
        if (is_string($srcPool)) $srcPool = preg_split('/[\s,;]+/', $srcPool, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach (array_slice((array)$srcPool, 0, 32) as $item) {
            $h = strtolower(trim((string)$item));
            $h = preg_replace('#^https?://#i', '', $h);
            $h = explode('/', $h, 2)[0];
            $h = explode(':', $h, 2)[0];
            if ($h !== '' && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $h) && !in_array($h, $pool, true)) {
                $pool[] = $h;
            }
        }
        $ps['reality_settings']['server_name_pool'] = $pool;
    }
    return $ps;
}

/* ======================= Node ======================= */
function pxHasVlessEnc(array $ps): bool {
    if (empty(pxGet($ps, 'encryption.enabled'))) return false;
    $e = trim((string)(pxGet($ps, 'encryption.encryption') ?: pxGet($ps, 'encryption.decryption') ?: ''));
    return $e !== '' && strtolower($e) !== 'none';
}
/** Flow Vision hợp lệ khi VLESS chạy trên tcp có TLS/Reality, hoặc khi bật mã hoá VLESS (mlkem768x25519plus) trên tcp/ws/httpupgrade/xhttp. */
function pxFlow(array $ps): string {
    $f = trim((string)($ps['flow'] ?? ''));
    if ($f === '' || $f === 'none') return '';
    $net = (string)($ps['network'] ?? 'tcp');
    $tls = (int)($ps['tls'] ?? 0);
    if ($net === 'tcp' && $tls > 0) return $f;
    if (pxHasVlessEnc($ps) && in_array($net, ['tcp', 'ws', 'httpupgrade', 'xhttp'], true)) return $f;
    return '';
}
/** Keccak-f[1600] XOF (SHAKE128: rate=168, SHAKE256: rate=136) phục vụ sinh khoá hậu lượng tử FIPS-203 ML-KEM-768 do Levals tự phát triển */
function pxKeccakXof(int $rate, string $in, int $outLen): string {
    static $rc = [
        0x0000000000000001, 0x0000000000008082, -9223372036854742902, -9223372034707259392,
        0x000000000000808b, 0x0000000080000001, -9223372034707259263, -9223372036854743031,
        0x000000000000008a, 0x0000000000000088, 0x0000000080008009, 0x000000008000000a,
        0x000000008000808b, -9223372036854775669, -9223372036854742903, -9223372036854743037,
        -9223372036854743038, -9223372036854775680, 0x000000000000800a, -9223372034707292150,
        -9223372034707259263, -9223372036854742912, 0x0000000080000001, -9223372034707259384,
    ];
    static $rot = [1,3,6,10,15,21,28,36,45,55,2,14,27,41,56,8,25,43,62,18,39,61,20,44];
    static $piln = [10,7,11,17,18,3,5,16,8,21,24,4,15,23,19,13,12,2,20,14,22,9,6,1];
    $rol = static fn(int $x, int $n): int => ($x << $n) | (($x >> (64 - $n)) & ((1 << $n) - 1));
    $perm = static function (array &$st) use ($rc, $rot, $piln, $rol): void {
        for ($r = 0; $r < 24; $r++) {
            $bc = [$st[0]^$st[5]^$st[10]^$st[15]^$st[20], $st[1]^$st[6]^$st[11]^$st[16]^$st[21],
                   $st[2]^$st[7]^$st[12]^$st[17]^$st[22], $st[3]^$st[8]^$st[13]^$st[18]^$st[23],
                   $st[4]^$st[9]^$st[14]^$st[19]^$st[24]];
            for ($i = 0; $i < 5; $i++) {
                $t = $bc[($i + 4) % 5] ^ $rol($bc[($i + 1) % 5], 1);
                for ($j = 0; $j < 25; $j += 5) $st[$j + $i] ^= $t;
            }
            $t = $st[1];
            for ($i = 0; $i < 24; $i++) { $j = $piln[$i]; $u = $st[$j]; $st[$j] = $rol($t, $rot[$i]); $t = $u; }
            for ($j = 0; $j < 25; $j += 5) {
                $b0=$st[$j]; $b1=$st[$j+1]; $b2=$st[$j+2]; $b3=$st[$j+3]; $b4=$st[$j+4];
                $st[$j]=$b0^(~$b1&$b2); $st[$j+1]=$b1^(~$b2&$b3); $st[$j+2]=$b2^(~$b3&$b4);
                $st[$j+3]=$b3^(~$b4&$b0); $st[$j+4]=$b4^(~$b0&$b1);
            }
            $st[0] ^= $rc[$r];
        }
    };
    $st = array_fill(0, 25, 0);
    $lanes = intdiv($rate, 8);
    $len = strlen($in); $off = 0;
    while ($len - $off >= $rate) {
        $blk = array_values(unpack('P' . $lanes, substr($in, $off, $rate)));
        for ($i = 0; $i < $lanes; $i++) $st[$i] ^= $blk[$i];
        $perm($st);
        $off += $rate;
    }
    $rem = substr($in, $off) . "\x1f" . str_repeat("\x00", $rate - ($len - $off) - 1);
    $rem[$rate - 1] = chr(ord($rem[$rate - 1]) | 0x80);
    $blk = array_values(unpack('P' . $lanes, $rem));
    for ($i = 0; $i < $lanes; $i++) $st[$i] ^= $blk[$i];
    $out = '';
    while (strlen($out) < $outLen) {
        $perm($st);
        for ($i = 0; $i < $lanes; $i++) $out .= pack('P', $st[$i]);
    }
    return substr($out, 0, $outLen);
}
function pxMlkem768PublicFromSeed(string $seed64): string {
    $q = 3329;
    static $zetas = null, $gammas = null;
    if ($zetas === null) {
        $zetas = $gammas = [];
        $pow = static function (int $b, int $e) use ($q): int {
            $a = 1; while ($e > 0) { if ($e & 1) $a = ($a * $b) % $q; $b = ($b * $b) % $q; $e >>= 1; } return $a;
        };
        for ($i = 0; $i < 128; $i++) {
            $br = 0; for ($b = 0; $b < 7; $b++) if ($i & (1 << $b)) $br |= 1 << (6 - $b);
            $zetas[$i] = $pow(17, $br);
            $gammas[$i] = $pow(17, 2 * $br + 1);
        }
    }
    $g = hash('sha3-512', substr($seed64, 0, 32) . "\x03", true);
    $rho = substr($g, 0, 32);
    $sigma = substr($g, 32, 32);
    $sampleNtt = static function (string $rho, int $j, int $i) use ($q): array {
        $buf = pxKeccakXof(168, $rho . chr($j) . chr($i), 840);
        $p = []; $off = 0; $n = strlen($buf);
        while (count($p) < 256 && $off + 2 < $n) {
            $b0 = ord($buf[$off]); $b1 = ord($buf[$off + 1]); $b2 = ord($buf[$off + 2]); $off += 3;
            $d1 = $b0 | (($b1 & 0x0f) << 8);
            $d2 = ($b1 >> 4) | ($b2 << 4);
            if ($d1 < $q) $p[] = $d1;
            if (count($p) < 256 && $d2 < $q) $p[] = $d2;
        }
        return $p;
    };
    $sampleCbd2 = static function (string $sigma, int $nonce) use ($q): array {
        $prf = pxKeccakXof(136, $sigma . chr($nonce), 128);
        $p = array_fill(0, 256, 0);
        for ($m = 0; $m < 128; $m++) {
            $b = ord($prf[$m]);
            $lo = $b & 0x0f; $x0 = ($lo & 1) + (($lo >> 1) & 1); $y0 = (($lo >> 2) & 1) + (($lo >> 3) & 1);
            $p[2 * $m] = ($x0 + $q - $y0) % $q;
            $hi = $b >> 4; $x1 = ($hi & 1) + (($hi >> 1) & 1); $y1 = (($hi >> 2) & 1) + (($hi >> 3) & 1);
            $p[2 * $m + 1] = ($x1 + $q - $y1) % $q;
        }
        return $p;
    };
    $ntt = static function (array &$f) use ($q, $zetas): void {
        $k = 1;
        for ($len = 128; $len >= 2; $len >>= 1) {
            for ($start = 0; $start < 256; $start += 2 * $len) {
                $z = $zetas[$k++];
                for ($j = $start; $j < $start + $len; $j++) {
                    $t = ($z * $f[$j + $len]) % $q;
                    $f[$j + $len] = ($f[$j] + $q - $t) % $q;
                    $f[$j] = ($f[$j] + $t) % $q;
                }
            }
        }
    };
    $s = [$sampleCbd2($sigma, 0), $sampleCbd2($sigma, 1), $sampleCbd2($sigma, 2)];
    $e = [$sampleCbd2($sigma, 3), $sampleCbd2($sigma, 4), $sampleCbd2($sigma, 5)];
    for ($i = 0; $i < 3; $i++) { $ntt($s[$i]); $ntt($e[$i]); }
    $ek = '';
    for ($i = 0; $i < 3; $i++) {
        $t = $e[$i];
        for ($j = 0; $j < 3; $j++) {
            $a = $sampleNtt($rho, $j, $i);
            for ($m = 0; $m < 128; $m++) {
                $a0 = $a[2 * $m]; $a1 = $a[2 * $m + 1]; $b0 = $s[$j][2 * $m]; $b1 = $s[$j][2 * $m + 1];
                $c0 = ($a0 * $b0 + (($a1 * $b1) % $q) * $gammas[$m]) % $q;
                $c1 = ($a0 * $b1 + $a1 * $b0) % $q;
                $t[2 * $m] = ($t[2 * $m] + $c0) % $q;
                $t[2 * $m + 1] = ($t[2 * $m + 1] + $c1) % $q;
            }
        }
        for ($m = 0; $m < 128; $m++) {
            $x = $t[2 * $m]; $y = $t[2 * $m + 1];
            $ek .= chr($x & 0xff) . chr((($x >> 8) & 0x0f) | (($y & 0x0f) << 4)) . chr(($y >> 4) & 0xff);
        }
    }
    return $ek . $rho;
}
/** Sinh cặp cấu hình encryption (client) / decryption (node) chuẩn mlkem768x25519plus do Levals tự phát triển */
function pxVlessEncGenerate(string $mode = 'native', string $rtt = '0rtt', string $auth = 'mlkem768', int $lifetime = 600): array {
    $mode = in_array($mode, ['native', 'xorpub', 'random'], true) ? $mode : 'native';
    $rtt = $rtt === '1rtt' ? '1rtt' : '0rtt';
    $life = $rtt === '1rtt' ? '0s' : (max(60, min(86400, $lifetime > 0 ? $lifetime : 600)) . 's');
    $authTypes = $auth === 'x25519' ? ['x25519'] : ($auth === 'both' ? ['mlkem768', 'x25519'] : ['mlkem768']);
    $b64 = static fn(string $b): string => rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
    $enc = ["mlkem768x25519plus.$mode.$rtt"];
    $dec = ["mlkem768x25519plus.$mode.$life"];
    foreach ($authTypes as $a) {
        if ($a === 'x25519') {
            $priv = random_bytes(32); $priv[0] = chr(ord($priv[0]) & 248); $priv[31] = chr((ord($priv[31]) & 127) | 64);
            $pub = sodium_crypto_scalarmult_base($priv);
            $enc[] = $b64($pub); $dec[] = $b64($priv);
        } else {
            $seed = random_bytes(64);
            $ek = pxMlkem768PublicFromSeed($seed);
            $enc[] = $b64($ek); $dec[] = $b64($seed);
        }
    }
    return ['encryption' => implode('.', $enc), 'decryption' => implode('.', $dec)];
}
function pxNodeRow(array $r): array {
    $r['id'] = (int)$r['id']; $r['server_port'] = (int)$r['server_port']; $r['rate'] = (float)$r['rate'];
    $r['tags'] = pxJ($r['tags'], []); $r['group_ids'] = array_map('intval', pxJ($r['group_ids'], [])); $r['route_ids'] = array_map('intval', pxJ($r['route_ids'], []));
    $r['protocol_settings'] = pxMerge(pxDefaults($r['type']), pxJ($r['protocol_settings'], []));
    $r['cert_config'] = pxJ($r['cert_config'], null); $r['custom_outbounds'] = pxJ($r['custom_outbounds'], null); $r['custom_routes'] = pxJ($r['custom_routes'], null);
    $r['show'] = (bool)$r['show_node']; unset($r['show_node']);
    $r['disabled'] = !empty($r['disabled']);   // 11.50: node bị tắt — không có trong link đăng ký, danh sách người dùng gửi node rỗng
    $r['status'] = pxJ($r['status'], null); $r['metrics'] = pxJ($r['metrics'], null);
    $r['u'] = (int)$r['u']; $r['d'] = (int)$r['d']; $r['online'] = (int)$r['online']; $r['sort'] = (int)$r['sort'];
    $r['created_ts'] = strtotime($r['created_at'] . ' UTC');
    $r['parent_id'] = isset($r['parent_id']) && $r['parent_id'] !== null ? (int)$r['parent_id'] : null;
    $rk = (string)($r['kernel'] ?? '');
    $r['kernel'] = in_array($rk, ['native', 'xray', 'singbox'], true) ? $rk : (!empty($r['node_ver']) ? 'native' : 'singbox');
    $r['default_out'] = (string)($r['default_out'] ?? '');
    $r['country'] = preg_match('/^[A-Z]{2}$/D', strtoupper((string)($r['country'] ?? ''))) ? strtoupper((string)$r['country']) : '';
    $r['machine_id'] = isset($r['machine_id']) && $r['machine_id'] !== null ? (int)$r['machine_id'] : null;
    $r['transfer_enable'] = isset($r['transfer_enable']) && $r['transfer_enable'] !== null ? (int)$r['transfer_enable'] : null;
    $r['rate_time_enable'] = !empty($r['rate_time_enable']); $r['rate_time_ranges'] = pxJ($r['rate_time_ranges'] ?? null, []);
    $r['node_token'] = (string)($r['node_token'] ?? '');
    unset($r['offline_alert']);
    return $r;
}
/** Hệ số hiện tại (như Server::getCurrentRate của Xboard): bật "theo khung giờ" thì lấy hệ số của khung đang chứa giờ hiện tại (giờ theo px_tz, mặc định Việt Nam) */
function pxCurrentRate(array $n): float {
    if (empty($n['rate_time_enable']) || !$n['rate_time_ranges']) return (float)$n['rate'];
    $now = (new DateTimeImmutable('now', new DateTimeZone((string)setting('px_tz', 'Asia/Ho_Chi_Minh') ?: 'Asia/Ho_Chi_Minh')))->format('H:i');
    foreach ($n['rate_time_ranges'] as $r) {
        $a = (string)($r['start'] ?? ''); $b = (string)($r['end'] ?? '');
        if ($a === '' || $b === '') continue;
        if ($a <= $b ? ($now >= $a && $now <= $b) : ($now >= $a || $now <= $b)) return (float)($r['rate'] ?? $n['rate']);   // khung qua nửa đêm (22:00–02:00)
    }
    return (float)$n['rate'];
}
/** Node đã dùng hết hạn mức lưu lượng riêng (0 / trống = không giới hạn) */
function pxNodeOver(array $n): bool { return ($n['transfer_enable'] ?? 0) > 0 && $n['u'] + $n['d'] >= $n['transfer_enable']; }
function pxNode(int $id): ?array { $s = db()->prepare('SELECT * FROM px_nodes WHERE id = ?'); $s->execute([$id]); $r = $s->fetch(); return $r ? pxNodeRow($r) : null; }
function pxNodes(): array { return array_map('pxNodeRow', db()->query('SELECT * FROM px_nodes ORDER BY sort, id')->fetchAll()); }
function pxServerKey(array $node, int $len): string {
    $psk = (string)($node['protocol_settings']['server_psk'] ?? '');
    $dec = $psk !== '' ? base64_decode($psk, true) : false;
    if (is_string($dec) && strlen($dec) === $len) return $psk;
    $targetId = (int)(!empty($node['parent_id']) ? $node['parent_id'] : ($node['id'] ?? 0));
    if ($targetId > 0) {
        try {
            $st = db()->prepare('SELECT protocol_settings FROM px_nodes WHERE id = ?');
            $st->execute([$targetId]);
            $curPs = pxJ($st->fetchColumn() ?: null, []);
            $curPsk = (string)($curPs['server_psk'] ?? '');
            $curDec = $curPsk !== '' ? base64_decode($curPsk, true) : false;
            if (is_string($curDec) && strlen($curDec) === $len) return $curPsk;
            $newPsk = base64_encode(random_bytes($len));
            $curPs['server_psk'] = $newPsk;
            db()->prepare('UPDATE px_nodes SET protocol_settings = ? WHERE id = ?')->execute([json_encode($curPs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $targetId]);
            return $newPsk;
        } catch (\Throwable $e) {}
    }
    return base64_encode(substr(hash_hmac('sha256', 'px-ss2022:' . ($node['id'] ?? 0) . ':' . ($node['created_ts'] ?? 0), (string)config('app.key'), true), 0, $len));
}

/** Cấu hình gửi cho node — chuyển từ ServerService::buildNodeConfig (Xboard) */
function pxNodeConfig(array $node): array {
    $ps = $node['protocol_settings']; $type = $node['type'];
    $listenIp = !empty($ps['listen_ip']) ? (string)$ps['listen_ip'] : '0.0.0.0';
    $base = ['protocol' => $type, 'listen_ip' => $listenIp, 'server_port' => (int)$node['server_port'], 'network' => $ps['network'] ?? null, 'networkSettings' => ($ps['network_settings'] ?? null) ?: null];
    // Reality: thêm "dest" = tên miền giả:cổng (nhân xray của Xboard-Node chỉ đọc dest, bỏ qua server_port → cổng khác 443 sẽ sai)
    $tlsOf = function () use ($ps) {
        if ((int)($ps['tls'] ?? 0) !== 2) return $ps['tls_settings'];
        $r = $ps['reality_settings']; $sp = (string)($r['server_port'] ?? '');
        if (!empty($r['server_name']) && $sp !== '' && $sp !== '443') $r['dest'] = $r['server_name'] . ':' . $sp;
        return $r;
    };
    $r = match ($type) {
        'shadowsocks' => $base + ['cipher' => $ps['cipher'], 'plugin' => $ps['plugin'], 'plugin_opts' => $ps['plugin_opts'], 'multiplex' => $ps['multiplex'] ?? null,
            'server_key' => isset(PX_SS2022[$ps['cipher']]) ? pxServerKey($node, PX_SS2022[$ps['cipher']][0]) : null],
        'vmess' => $base + ['tls' => (int)$ps['tls'], 'tls_settings' => $ps['tls_settings'], 'multiplex' => $ps['multiplex']],
        'trojan' => $base + ['host' => $node['host'], 'server_name' => pxGet($ps, 'tls_settings.server_name'), 'multiplex' => $ps['multiplex'], 'tls' => (int)$ps['tls'], 'tls_settings' => $tlsOf()],
        'vless' => $base + ['tls' => (int)$ps['tls'], 'flow' => pxFlow($ps), 'decryption' => pxGet($ps, 'encryption.enabled') ? pxGet($ps, 'encryption.decryption') : null, 'tls_settings' => $tlsOf(), 'multiplex' => $ps['multiplex']],
        'hysteria' => $base + ['version' => (int)$ps['version'], 'host' => $node['host'], 'server_name' => pxGet($ps, 'tls.server_name'), 'tls_settings' => $ps['tls'],
            'up_mbps' => (int)pxGet($ps, 'bandwidth.up', 0), 'down_mbps' => (int)pxGet($ps, 'bandwidth.down', 0)]
            + ((int)$ps['version'] === 1 ? ['obfs' => pxGet($ps, 'obfs.password')] : ['obfs' => pxGet($ps, 'obfs.open') ? pxGet($ps, 'obfs.type') : null, 'obfs-password' => pxGet($ps, 'obfs.password')]),
        'tuic' => $base + ['version' => (int)$ps['version'], 'server_name' => pxGet($ps, 'tls.server_name'), 'congestion_control' => $ps['congestion_control'], 'tls_settings' => $ps['tls'],
            'auth_timeout' => '3s', 'zero_rtt_handshake' => false, 'heartbeat' => '3s'],
        'anytls' => $base + ['tls' => (int)($ps['tls_mode'] ?? 1), 'server_name' => pxGet($ps, 'tls.server_name'), 'tls_settings' => (int)($ps['tls_mode'] ?? 1) === 2 ? (function () use ($ps) { $r = $ps['reality_settings'] ?? []; $sp = (string)($r['server_port'] ?? ''); if (!empty($r['server_name']) && $sp !== '' && $sp !== '443') $r['dest'] = $r['server_name'] . ':' . $sp; return $r; })() : $ps['tls'], 'padding_scheme' => $ps['padding_scheme']],
        'socks', 'naive', 'http' => $base + ['tls' => (int)($ps['tls'] ?? 0), 'tls_settings' => $ps['tls_settings']],
        'mixed' => $base + ['tls' => 0],
        'wireguard' => $base + ['server_key' => (string)($ps['private_key'] ?? ''), 'mtu' => (int)($ps['mtu'] ?? 1420)],   // Levals MixedPort™ (2.33): một cổng SOCKS5 + HTTP, chỉ nhân native
        'mieru' => $base + ['transport' => $ps['transport'] ?? 'TCP', 'traffic_pattern' => $ps['traffic_pattern'] ?? '', 'mtu' => (int)($ps['mtu'] ?? 1400)],
        'snell' => $base + ['cipher' => $ps['cipher'] ?? 'aes-128-gcm', 'version' => (int)($ps['version'] ?? 3)],
        default => $base,
    };
    // Cài đặt nâng cao cấp node & danh sách chặn IP cho levals-node (nhân native)
    if (pxoIsNativeNode($node)) {
        $r['accept_proxy_protocol'] = !empty($ps['accept_proxy_protocol']);
        $r['auto_out_ip'] = !empty($ps['auto_out_ip']);
        $r['send_through'] = (string)($ps['send_through'] ?? '');
        $r['udp_fullcone'] = !isset($ps['udp_fullcone']) || !empty($ps['udp_fullcone']);
        $sm = (string)($ps['sniffing_mode'] ?? 'auto');
        $r['sniffing'] = match ($sm) {
            'on', 'route_only' => true,
            'off'              => false,
            default            => pxSniffing(),
        };
        $r['sniff_route_only'] = match ($sm) {
            'route_only' => true,
            'on', 'off'  => false,
            default      => pxSniffRouteOnly(),
        };
        $dm = strtolower((string)($ps['desync_mode'] ?? 'auto'));
        $r['desync_mode'] = in_array($dm, ['off', 'tls-record', 'tcp-sni', 'adaptive'], true) ? $dm : pxDesyncMode();
        $r['desync_delay_ms'] = $dm === 'auto' ? pxDesyncDelay() : max(0, min(50, (int)($ps['desync_delay_ms'] ?? 2)));
        $up = strtolower((string)($ps['unlock_probe'] ?? 'auto'));
        $r['unlock_probe'] = match ($up) {
            'on'    => true,
            'off'   => false,
            default => pxUnlockProbe(),
        };
        if (!empty($ps['sudoku_mask']['enabled'])) {
            $sm2 = $ps['sudoku_mask'];
            $r['sudoku_mask'] = ['enabled' => true, 'password' => (string)($sm2['password'] ?? ''), 'ascii' => (string)($sm2['ascii'] ?? 'prefer_entropy'),
                'custom_table' => (string)($sm2['custom_table'] ?? ''), 'padding_min' => max(0, min(100, (int)($sm2['padding_min'] ?? 0))), 'padding_max' => max(0, min(100, (int)($sm2['padding_max'] ?? 0)))];
        }
        $r['trusted_relays'] = pxTransitIps($node);
        if (function_exists('secAuditRulesFor')) $r['audit_rules'] = secAuditRulesFor($node);   // Levals AuditGuard™ (levals-node ≥ 0.46)
        if (!empty($ps['shadow_tls']['enabled']) && in_array($node['type'], ['vless', 'vmess', 'trojan', 'anytls'], true) && trim((string)($ps['shadow_tls']['password'] ?? '')) !== '')
            $r['shadow_tls'] = ['enabled' => true, 'password' => (string)$ps['shadow_tls']['password'], 'handshake' => trim((string)($ps['shadow_tls']['handshake'] ?? '')) ?: 'www.microsoft.com'];   // Levals TransitTrust™: IP máy transit không bị ProbeWatch khoá
        $r['user_tcp_limit'] = (int)($ps['user_tcp_limit'] ?? 0);
        $r['user_ip_limit'] = (int)($ps['user_ip_limit'] ?? 0);
        if (!empty($ps['dynamic_speed']) && is_array($ps['dynamic_speed'])) {
            $ds = $ps['dynamic_speed'];
            $r['dynamic_speed'] = [
                'enable'       => !empty($ds['enable']),
                'traffic_mb'   => max(0, (int)($ds['traffic_mb'] ?? 0)),
                'periodic_sec' => max(10, (int)($ds['periodic_sec'] ?? 300)),
                'limit_mbps'   => max(0, (int)($ds['limit_mbps'] ?? 0)),
                'expire_sec'   => max(10, (int)($ds['expire_sec'] ?? 1800)),
            ];
        }
        try {
            $bs = db()->prepare('SELECT DISTINCT ip FROM px_ip_block WHERE expires_at IS NULL OR expires_at > ? ORDER BY ip');
            $bs->execute([lnow()]);
            $r['block_ips'] = array_values(array_filter(array_map('strval', $bs->fetchAll(PDO::FETCH_COLUMN))));
        } catch (\Throwable $e) {
            $r['block_ips'] = [];
        }
    }
    if ($node['route_ids']) {
        $in = implode(',', array_map('intval', $node['route_ids']));
        // action_value NULL (route allow không có outbound) → ép chuỗi rỗng: RouteRule.action_value của levals-node là String không-Option, gặp null sẽ hỏng cả config
        $fetched = array_map(fn($x) => ['id' => (int)$x['id'], 'match' => array_values(array_map('strval', (array)pxJ($x['match_list'], []))), 'action' => (string)$x['action'], 'action_value' => (string)($x['action_value'] ?? '')],
            db()->query("SELECT * FROM px_routes WHERE id IN ($in) ORDER BY id")->fetchAll());
        // Quy tắc danh sách trắng (allow) luôn đặt lên đầu để bỏ qua các quy tắc chặn phía sau
        $allowR = array_values(array_filter($fetched, fn($x) => $x['action'] === 'allow'));
        $otherR = array_values(array_filter($fetched, fn($x) => $x['action'] !== 'allow'));
        $r['routes'] = pxoIsNativeNode($node) ? array_merge($allowR, $otherR) : $otherR;
        // levals-node đọc whitelist_rules là Vec<RouteRule> (object), không phải string[] → gửi đúng các RouteRule allow
        if (pxoIsNativeNode($node) && $allowR) $r['whitelist_rules'] = array_values($allowR);
    }
    if (!empty($node['custom_outbounds'])) $r['custom_outbounds'] = $node['custom_outbounds'];
    if (!empty($node['custom_routes'])) $r['custom_routes'] = $node['custom_routes'];
    $cc = $node['cert_config'];
    if (is_array($cc) && ($cc['cert_mode'] ?? 'none') !== 'none') $r['cert_config'] = $cc;
    pxoForNode($node, $r);   // 11.11: outbounds + đường ra mặc định
    $r['base_config'] = pxIntervals();
    // 2.49: FairShare (0 = node tự đo băng thông, -1 = tắt), nhật ký truy cập ngắn hạn, nguồn danh sách chặn quảng cáo
    if ((int)($node['fair_share_mbps'] ?? 0) !== 0) $r['fair_share_mbps'] = (int)$node['fair_share_mbps'];
    if (!empty($node['access_trail'])) $r['access_trail'] = true;
    // 2.51: mở khoá dự phòng + giờ cao điểm (levals-node ≥ 0.61)
    $foRaw = trim((string)($node['unlock_fo_outs'] ?? ''));
    if ($foRaw === '*' && function_exists('auAutoOuts')) $foRaw = implode(',', auAutoOuts($node, $r, false));   // 2.56: tự động = mọi outbound của node, khoẻ trước
    if (($fo = array_values(array_filter(array_map('trim', explode(',', $foRaw)), 'strlen'))) !== []) $r['unlock_failover_outs'] = $fo;
    if (trim((string)($node['peak_hours'] ?? '')) !== '' && (int)($node['peak_cap_mbps'] ?? 0) > 0) { $r['peak_hours'] = (string)$node['peak_hours']; $r['peak_heavy_mbps'] = (int)$node['peak_heavy_mbps']; $r['peak_cap_mbps'] = (int)$node['peak_cap_mbps']; }
    if (!empty($node['device_swap'])) $r['device_swap'] = true;   // 2.52: nhường chỗ thiết bị (levals-node ≥ 0.62)
    if (function_exists('geoNodeConfig')) geoNodeConfig($node, $r);   // 2.60: chặn theo quốc gia (levals-node ≥ 0.66)
    if (function_exists('auNodeConfig')) auNodeConfig($node, $r);   // 2.54: AbuseGuard, AutoTune, né chặn (levals-node ≥ 0.63)
    if (!empty($node['threat_block'])) { $r['threat_block'] = true; if (($tl = trim((string)setting('px_threat_lists', ''))) !== '') $r['threat_lists'] = $tl; }   // 2.50: ThreatShield
    if (($al = trim((string)setting('adblock_list', ''))) !== '') $r['adblock_list'] = $al;
    // Bỏ mọi null: levals-node khai báo nhiều trường là String không-Option và không nhận null (gửi qua cả HTTP lẫn WebSocket sync.config)
    return pxStripNull($r);
}

/** Người dùng được dùng node: bật, chưa hết hạn, còn lưu lượng, đúng nhóm (node không chọn nhóm = mọi người) */
function pxNodeUsers(array $node): array {
    if (!empty($node['disabled'])) return [];
    // 2.0.1: giữ danh sách trong bộ nhớ đệm tới lần kéo sau (như Xboard); NodeUserSyncJob đổi phiên bản khi người dùng thay đổi
    $key = 'vpn:px_users:' . (int)$node['id'] . ':' . pxUsersVersion();
    try { $hit = \Illuminate\Support\Facades\Cache::get($key); if (is_array($hit)) return $hit; } catch (\Throwable $e) {}
    $list = pxNodeUsersLoad($node);
    try { \Illuminate\Support\Facades\Cache::put($key, $list, max(20, (int)(pxIntervals()['pull_interval'] ?? 60) - 5)); } catch (\Throwable $e) {}
    return $list;
}
function pxNodeUsersLoad(array $node): array {   // 11.50: node tắt → node không nhận ai (khách đang dùng bị ngắt ở lần node kéo danh sách kế tiếp)
    // 2.49: AdShield — khách bật riêng hoặc gói của khách bật
    $ad = function_exists('insCol') && insCol('px_users', 'adblock') && insCol('pt_plans', 'adblock')
        ? ', CASE WHEN adblock = 1 OR EXISTS (SELECT 1 FROM pt_accounts a JOIN pt_plans p ON p.id = a.plan_id WHERE a.px_user_id = px_users.id AND p.adblock = 1) THEN 1 ELSE 0 END AS ad' : '';
    $sql = 'SELECT id, uuid, speed_limit, device_limit, tcp_limit' . $ad . ' FROM px_users WHERE enabled = 1 AND (expired_at IS NULL OR expired_at > ?) AND (transfer_enable = 0 OR u + d < transfer_enable)';
    if (function_exists('secSuspendSqlExclude')) $sql .= secSuspendSqlExclude();   // 2.37: khách đang tạm ngưng
    $args = [lnow()];
    // node cha nhận cả người dùng được phép đi qua các node trung chuyển của nó (nếu không, người đó qua transit sẽ bị từ chối)
    $groups = $node['group_ids']; $all = !$groups;
    // (node trung chuyển không chọn nhóm thì dùng nhóm của node cha → không thêm ai)
    foreach (pxNodes() as $c) if ($c['parent_id'] === $node['id'] && $c['group_ids'] && empty($c['disabled'])) $groups = array_merge($groups, $c['group_ids']);
    // 11.13.3: người dùng không thuộc nhóm nào (gói "Mọi node") dùng được mọi node
    if (!$all && $groups) { $sql .= ' AND (group_id IS NULL OR group_id IN (' . implode(',', array_map('intval', array_unique($groups))) . '))'; }
    if (function_exists('insFamilyBlocked') && ($fb = insFamilyBlocked())) $sql .= ' AND id NOT IN (' . implode(',', $fb) . ')';   // 2.52: nhóm gia đình dùng hết lưu lượng chung
    $sql .= ' ORDER BY id';
    $s = db()->prepare($sql); $s->execute($args);
    $geoEx = function_exists('geoExemptFor') ? geoExemptFor($node) : [];   // 2.60: khách ngoại lệ chặn theo quốc gia
    return array_map(fn($r) => ['id' => (int)$r['id'], 'uuid' => $r['uuid'], 'speed_limit' => (int)$r['speed_limit'], 'device_limit' => (int)$r['device_limit'], 'tcp_limit' => (int)($r['tcp_limit'] ?? 0)] + (!empty($r['ad']) ? ['adblock' => true] : []) + (isset($geoEx[(int)$r['id']]) ? ['geo_any' => true] : []), $s->fetchAll());
}

/* ======================= API cho node ======================= */
/**
 * Bỏ đệ quy mọi giá trị null khỏi cấu hình node trước khi gửi.
 * levals-node (types.rs) khai báo nhiều trường là String không-Option (obfs, obfs-password,
 * server_name, decryption, flow, action_value…) và dùng #[serde(default)] — chỉ nhận "thiếu khoá",
 * KHÔNG nhận giá trị null. Gửi null cho những trường này làm hỏng toàn bộ việc giải mã config ở node.
 * Bỏ khoá null → serde dùng mặc định (""/None/[]), giữ nguyên ngữ nghĩa.
 */
function pxStripNull(array $a): array {
    foreach ($a as $k => $v) {
        if ($v === null) { unset($a[$k]); continue; }
        if (is_array($v)) $a[$k] = pxStripNull($v);
    }
    return $a;
}
function pxReply($data, int $code = 200, bool $etag = false, array $extraHeaders = []): never {
    if (is_array($data)) $data = pxStripNull($data);
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $h = ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'] + $extraHeaders;
    if ($etag) {
        $tag = sha1((string)$json);
        if (str_contains((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''), $tag)) throw new \App\Core\ApiResponse(new \Illuminate\Http\Response('', 304, ['ETag' => "\"$tag\""]));
        $h['ETag'] = "\"$tag\"";
    }
    throw new \App\Core\ApiResponse(new \Illuminate\Http\Response((string)$json, $code, $h));
}
/* 11.53: node đã xoá trên web nhưng máy vẫn còn khai báo (vd 2 node chung VPS) — Xboard-Node thoát CẢ tiến trình khi một node báo
 * "Server does not exist", kéo node còn lại sập theo. Giữ "bia mộ": trả cấu hình tối thiểu + danh sách người dùng rỗng để node đó chạy không, tới khi gỡ trên máy. */
function pxTombEnsure(): void {
    static $ok = false; if ($ok) return; $ok = true;
    $pk = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'INT UNSIGNED PRIMARY KEY' : 'INTEGER PRIMARY KEY';
    db()->exec("CREATE TABLE IF NOT EXISTS px_node_tomb (id $pk, name VARCHAR(80) NOT NULL, type VARCHAR(16) NOT NULL, config TEXT NOT NULL, deleted_at DATETIME NOT NULL, last_seen_at DATETIME NULL)");
}
function pxTombMake(array $n): void {
    if (!empty($n['parent_id']) || empty($n['last_check_at'])) return;
    $cfg = pxNodeConfig($n); unset($cfg['custom_outbounds'], $cfg['custom_route_rules'], $cfg['custom_routes'], $cfg['routes']);
    pxTombEnsure(); db()->prepare('DELETE FROM px_node_tomb WHERE id = ?')->execute([$n['id']]);
    db()->prepare('INSERT INTO px_node_tomb (id, name, type, config, deleted_at, last_seen_at) VALUES (?,?,?,?,?,?)')->execute([$n['id'], $n['name'], $n['type'], json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), lnow(), $n['last_check_at']]);
}
function pxTomb(int $id): ?array { pxTombEnsure(); $s = db()->prepare('SELECT * FROM px_node_tomb WHERE id = ?'); $s->execute([$id]); return $s->fetch() ?: null; }
function pxTombApi(array $t, string $what): never {
    db()->prepare('UPDATE px_node_tomb SET last_seen_at = ? WHERE id = ?')->execute([lnow(), $t['id']]);
    switch ($what) {
        case 'handshake': pxReply(['websocket' => ['enabled' => false], 'settings' => pxIntervals()]);
        case 'config': pxReply(pxJ($t['config'], []), 200, true);
        case 'user': pxReply(['users' => []], 200, true);
        case 'alivelist': pxReply(['alive' => (object)[]]);
        case 'kconfig': pxReply((object)[]);
        case 'wgconf': throw new \App\Core\ApiResponse(new \Illuminate\Http\Response("# sweetgram wg v2\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']));
        default: pxReply(['data' => true]);   // report / push / alive / status: nhận rồi bỏ
    }
}
function pxNodeAuth(string $what = ''): array {
    $in = input();
    $hdrTok = trim((string)($_SERVER['HTTP_X_NODE_TOKEN'] ?? ''));
    if ($hdrTok === '' && str_starts_with(strtolower((string)($_SERVER['HTTP_AUTHORIZATION'] ?? '')), 'bearer ')) {
        $hdrTok = trim(substr((string)$_SERVER['HTTP_AUTHORIZATION'], 7));
    }
    $tok = $hdrTok !== '' ? $hdrTok : (string)($_GET['token'] ?? $in['token'] ?? '');
    $mid = (int)($_GET['machine_id'] ?? $in['machine_id'] ?? 0);
    if ($mid) return pxMachineApi($mid, $tok, $what);   // 11.13: chế độ machine (token riêng của máy)
    if (str_starts_with($what, 'machine_')) pxReply(['message' => 'machine_id required'], 400);
    $id = (int)($_GET['node_id'] ?? $in['node_id'] ?? 0);
    $type = pxNormType((string)($_GET['node_type'] ?? $in['node_type'] ?? ''));
    if ($type === '__bad') pxReply(['message' => 'Invalid node type specified'], 422);
    $n = $id ? pxNode($id) : null;
    $nodeTok = $n ? (string)($n['node_token'] ?? '') : '';
    $validTok = $tok !== '' && (hash_equals(pxToken(), $tok) || ($nodeTok !== '' && hash_equals($nodeTok, $tok)));
    if (!$validTok) pxReply(['message' => 'Invalid token'], 403);
    if (!$n && $id && ($t = pxTomb($id))) pxTombApi($t, $what);   // 11.53
    if (!$n || ($type && $n['type'] !== $type)) pxReply(['message' => 'Server does not exist'], 400);
    if ($n['parent_id']) pxReply(['message' => "Node #{$n['id']} is a transit entry — install xboard-node on its parent node #{$n['parent_id']}, and forward ports on the transit server instead"], 400);
    return $n;
}
/** SEC-006: Lọc danh sách user_id do node báo cáo — chỉ chấp nhận người dùng đang bật và thuộc nhóm được phép của node (kể cả qua node trung chuyển) */
function pxAllowedNodeUidMap(array $n): array {
    if (!empty($n['disabled'])) return [];
    $key = 'vpn:px_node_uids:' . (int)$n['id'] . ':' . pxUsersVersion();
    try { $hit = \Illuminate\Support\Facades\Cache::get($key); if (is_array($hit)) return $hit; } catch (\Throwable $e) {}
    $sql = 'SELECT id FROM px_users WHERE enabled = 1';
    if (function_exists('secSuspendSqlExclude')) $sql .= secSuspendSqlExclude();
    $groups = $n['group_ids'] ?? [];
    $all = !$groups;
    foreach (pxNodes() as $c) if ($c['parent_id'] === $n['id'] && $c['group_ids'] && empty($c['disabled'])) $groups = array_merge($groups, $c['group_ids']);
    if (!$all && $groups) {
        $sql .= ' AND (group_id IS NULL OR group_id IN (' . implode(',', array_map('intval', array_unique($groups))) . '))';
    }
    $map = [];
    foreach (db()->query($sql)->fetchAll(PDO::FETCH_COLUMN) as $uid) $map[(int)$uid] = true;
    try { \Illuminate\Support\Facades\Cache::put($key, $map, 30); } catch (\Throwable $e) {}
    return $map;
}
function pxFilterNodeUserMap(array $n, array $data): array {
    if (!$data) return [];
    $allow = pxAllowedNodeUidMap($n);
    if (!$allow) return [];
    $out = [];
    foreach ($data as $uid => $val) {
        $u = (int)$uid;
        if (isset($allow[$u])) $out[$u] = $val;
    }
    return $out;
}
function pxTouch(array $n, bool $push = false, string $overrideUa = '', string $overrideIp = ''): void {
    $uaSrc = $overrideUa !== '' ? $overrideUa : (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    $uaVer = '';
    if (preg_match('#levals-node/(\d+\.\d+\.\d+)#i', $uaSrc, $uam)) {
        $uaVer = $uam[1];
    }
    if ($uaVer !== '' && $uaVer !== (string)($n['node_ver'] ?? '')) {
        db()->prepare('UPDATE px_nodes SET last_check_at = ?' . ($push ? ', last_push_at = ?' : '') . ', node_ver = ? WHERE id = ?')
            ->execute($push ? [lnow(), lnow(), $uaVer, $n['id']] : [lnow(), $uaVer, $n['id']]);
        if (is_array($n['metrics']['ota'] ?? null) && !empty($n['metrics']['ota']['target']) && version_compare($uaVer, (string)$n['metrics']['ota']['target'], '>=')) {
            pxNodeSetOtaMetric((int)$n['id'], null);
            try { \Illuminate\Support\Facades\Cache::forget("ota:rest:{$n['id']}"); } catch (\Throwable $e) {}
        }
    } else {
        db()->prepare('UPDATE px_nodes SET last_check_at = ?' . ($push ? ', last_push_at = ?' : '') . ' WHERE id = ?')
            ->execute($push ? [lnow(), lnow(), $n['id']] : [lnow(), $n['id']]);
    }
    try { pxNodeSeenIp($n, $overrideIp); } catch (Throwable $e) {}   // 2.4.0 / 2.27.1: IP thực của VPS node cho DDNS & gom nhóm đa instance cùng IP
}
/* 2.0.1 · Lưu lượng node gửi — tách như UserService::trafficFetch của Xboard: mỗi lô 1000 người dùng →
 *  TrafficFetchJob (cộng u/d của người dùng, queue traffic_fetch) + StatUserJob (thống kê theo ngày, queue stat)
 *  + StatServerJob (tổng của node, queue stat). Không có Horizon thì chạy ngay theo đúng thứ tự đó. */
function pxTrafficIn(array $n, $data): void {
    $clean = [];
    if (is_array($data)) foreach ($data as $uid => $v) if (is_array($v) && count($v) === 2 && is_numeric($v[0]) && is_numeric($v[1]) && ($v[0] > 0 || $v[1] > 0)) $clean[(int)$uid] = [max(0, (float)$v[0]), max(0, (float)$v[1])];
    $clean = pxFilterNodeUserMap($n, $clean);
    if (!$clean) return;
    $node = ['id' => (int)$n['id'], 'rate' => max(0.0, pxCurrentRate($n))];
    $day = gmdate('Y-m-d'); $ts = time();
    if (vpnQueue()) {
        try {
            foreach (array_chunk($clean, 1000, true) as $chunk) {
                dispatch(new \App\Jobs\TrafficFetchJob($node, $chunk, $ts));
                dispatch(new \App\Jobs\StatUserJob($node, $chunk, $day));
                dispatch(new \App\Jobs\StatServerJob($node, $chunk, $day));
            }
            return;
        } catch (\Throwable $e) { error_log('[vpn] hàng đợi lưu lượng lỗi, ghi trực tiếp: ' . $e->getMessage()); }
    }
    pxTrafficUsers($node, $clean); pxStatUsers($node, $clean, $day); pxStatServer($node, $clean);
}
/** Levals ExactTraffic™: áp dụng lô lưu lượng đúng MỘT lần theo push_id của node (node gửi lại nguyên lô khi chưa nhận
 *  được OK — mạng lỗi, panel 5xx, quá thời gian). Không có push_id (node cũ) → áp dụng như trước.
 *  Trả false khi lô đã được áp dụng trước đó. Lỗi khi áp dụng → bỏ dấu để lần gửi lại vẫn được cộng. */
function pxPushOnce(array $n, $pushId, callable $apply): bool {
    $pushId = is_string($pushId) ? $pushId : '';
    if ($pushId === '' || !preg_match('/^[A-Za-z0-9._:-]{1,80}$/D', $pushId)) { $apply(); return true; }
    $key = 'vpn:pushid:' . (int)$n['id'] . ':' . $pushId;
    $cache = null;
    try { $cache = \Illuminate\Support\Facades\Cache::store(); if (!$cache->add($key, 1, 172800)) { pxLedgerBump((int)$n['id'], 'dup'); return false; } }
    catch (\Throwable $e) { $cache = null; }   // cache hỏng → vẫn cộng (thà như cũ còn hơn mất)
    try { $apply(); }
    catch (\Throwable $e) { try { $cache?->forget($key); } catch (\Throwable $e2) {} throw $e; }
    pxLedgerBump((int)$n['id'], 'applied');
    return true;
}

/** Levals TrafficLedger™: đếm lô đã cộng / lô trùng đã bỏ theo node theo ngày (giữ 8 ngày). */
function pxLedgerBump(int $nodeId, string $kind): void {
    if (!in_array($kind, ['applied', 'dup'], true)) return;
    $key = 'vpn:ledger:' . $nodeId . ':' . date('Ymd') . ':' . $kind;
    try {
        $c = \Illuminate\Support\Facades\Cache::store();
        if (!$c->add($key, 1, 8 * 86400)) $c->increment($key);
    } catch (\Throwable $e) {}
}

/** Bảng đối soát: 7 ngày gần nhất × mọi node + trạng thái hàng chờ phía node. */
function pxLedgerReport(int $days = 7): array {
    $days = max(1, min(8, $days));
    $c = \Illuminate\Support\Facades\Cache::store();
    $dates = [];
    for ($i = 0; $i < $days; $i++) $dates[] = date('Ymd', time() - $i * 86400);
    $rows = [];
    foreach (db()->query('SELECT id, name, node_ver, metrics, last_push_at FROM px_nodes WHERE parent_id IS NULL ORDER BY sort, id')->fetchAll() as $r) {
        $met = json_decode((string)($r['metrics'] ?? ''), true) ?: [];
        $per = [];
        $tot = ['applied' => 0, 'dup' => 0];
        foreach ($dates as $d) {
            $a = (int)($c->get("vpn:ledger:{$r['id']}:{$d}:applied") ?? 0);
            $u = (int)($c->get("vpn:ledger:{$r['id']}:{$d}:dup") ?? 0);
            $per[] = ['date' => $d, 'applied' => $a, 'dup' => $u];
            $tot['applied'] += $a; $tot['dup'] += $u;
        }
        $rows[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'ver' => (string)($r['node_ver'] ?? ''),
            'last_push_at' => (string)($r['last_push_at'] ?? ''), 'days' => $per, 'total' => $tot,
            'push' => is_array($met['traffic_push'] ?? null) ? $met['traffic_push'] : null];
    }
    return ['dates' => $dates, 'nodes' => $rows];
}
/** TrafficFetchJob: cộng lưu lượng (nhân hệ số node) vào người dùng */
function pxTrafficUsers(array $node, array $data, ?int $ts = null): void {
    $pdo = db(); $at = gmdate('Y-m-d H:i:s', $ts ?? time()); $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare('UPDATE px_users SET u = u + ?, d = d + ?, last_online_at = ? WHERE id = ?');
        // 2.2.0: cấp độ thành viên giảm lưu lượng bị tính (rate < 100%) — nhân thêm với hệ số node
        $tierRate = []; try { if (function_exists('ptTierRateMap')) $tierRate = ptTierRateMap(); } catch (Throwable $e) {}
        foreach ($data as $uid => $v) { $f = $node['rate'] * ($tierRate[(int)$uid] ?? 1); $u = (int)round($v[0] * $f); $d = (int)round($v[1] * $f); if ($u || $d) $upd->execute([$u, $d, $at, (int)$uid]); }
        $pdo->commit();
    } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
}
/** StatUserJob: thống kê theo ngày từng người dùng trên node (bảng px_stat) */
function pxStatUsers(array $node, array $data, string $day): void {
    $pdo = db(); $pdo->beginTransaction();
    try {
        foreach ($data as $uid => $v) { $u = (int)round($v[0] * $node['rate']); $d = (int)round($v[1] * $node['rate']); if ($u || $d) pxUpsertStat($day, (int)$node['id'], (int)$uid, $u, $d); }
        $pdo->commit();
    } catch (\Throwable $e) { $pdo->rollBack(); throw $e; }
}
/** StatServerJob: tổng lưu lượng thật (chưa nhân hệ số) + số người đang dùng của node */
function pxStatServer(array $node, array $data): void {
    $tu = 0; $td = 0; foreach ($data as $v) { $tu += (int)$v[0]; $td += (int)$v[1]; }
    db()->prepare('UPDATE px_nodes SET u = u + ?, d = d + ?, online = ?, last_push_at = ? WHERE id = ?')->execute([$tu, $td, count($data), lnow(), (int)$node['id']]);
}
/** giữ cho mã cũ: ghi ngay toàn bộ */
function pxTraffic(array $n, $data): void {
    $GLOBALS['__px_no_queue'] = true;
    try { pxTrafficIn($n, $data); } finally { unset($GLOBALS['__px_no_queue']); }
}
/* 2.0.1 · Đồng bộ danh sách người dùng cho node (như NodeUserSyncJob của Xboard): danh sách mỗi node được giữ trong bộ nhớ đệm
 *  tới lần node kéo kế tiếp; có thay đổi người dùng → NodeUserSyncJob (queue node_sync) tăng số phiên bản → node nhận danh sách mới ngay lần kéo sau. */
function pxUsersTouched(): void {
    if (!empty($GLOBALS['__px_users_touched'])) return;   // mỗi yêu cầu chỉ báo 1 lần, sau khi đã trả lời
    $GLOBALS['__px_users_touched'] = true;
    deferAfter(function () {
        unset($GLOBALS['__px_users_touched']);
        if (vpnQueue()) { try { dispatch(new \App\Jobs\NodeUserSyncJob('changed')); return; } catch (\Throwable $e) {} }
        pxUsersBump();
    });
}
function pxUsersBump(): void { try { \Illuminate\Support\Facades\Cache::forever('vpn:px_users_v', (string)hrtime(true)); } catch (\Throwable $e) {} }
function pxUsersVersion(): string { try { return (string)\Illuminate\Support\Facades\Cache::get('vpn:px_users_v', '0'); } catch (\Throwable $e) { return (string)microtime(true); } }
function pxAlive(array $n, $data): void {
    if (!is_array($data)) return;
    $data = pxFilterNodeUserMap($n, $data);
    $pdo = db();
    $pdo->prepare('DELETE FROM px_alive WHERE node_id = ?')->execute([$n['id']]);
    $ins = $pdo->prepare('INSERT INTO px_alive (user_id, node_id, ips, at) VALUES (?,?,?,?)');
    foreach ($data as $uid => $ips) {
        $ips = array_values(array_unique(array_map(fn($x) => mb_substr((string)$x, 0, 64), (array)$ips)));
        if ($ips) $ins->execute([(int)$uid, $n['id'], json_encode(array_slice($ips, 0, 50)), lnow()]);
    }
}
/** 11.44.1: Xboard-Node chỉ gửi "alive" (IP) khi danh sách IP đổi, còn "online" (số kết nối mỗi user) thì gửi mỗi lần báo cáo.
 *  → khách kết nối ổn định vài phút là bị coi như offline. Dùng "online" để giữ / xoá bản ghi IP của node này;
 *  báo cáo không có cả alive lẫn online = node không còn ai kết nối. */
function pxOnlineTouch(array $n, $online, bool $hadAlive): void {
    $pdo = db();
    $filtered = is_array($online) ? pxFilterNodeUserMap($n, $online) : [];
    if ($filtered) {
        $ids = array_values(array_unique(array_map('intval', array_keys($filtered))));
        $in = implode(',', $ids);
        $pdo->prepare("UPDATE px_alive SET at = ? WHERE node_id = ? AND user_id IN ($in)")->execute([lnow(), $n['id']]);
        $pdo->prepare("DELETE FROM px_alive WHERE node_id = ? AND user_id NOT IN ($in)")->execute([$n['id']]);
        $pdo->prepare('UPDATE px_users SET last_online_at = ? WHERE id IN (' . $in . ')')->execute([lnow()]);
    } elseif (!$hadAlive) $pdo->prepare('DELETE FROM px_alive WHERE node_id = ?')->execute([$n['id']]);
}
/** 2.44 Levals ExitCheck™: IP ra / quốc gia node đo qua Cloudflare trace (levals-node ≥ 0.51) */
function pxExitClean($ex): ?array {
    if (!is_array($ex)) return null;
    $ip = (string)($ex['ip'] ?? '');
    $out = ['ip' => filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null,
        'loc' => preg_match('/^[A-Z]{2}$/D', $l = strtoupper((string)($ex['loc'] ?? ''))) ? $l : null,
        'colo' => preg_match('/^[A-Z0-9]{2,8}$/D', $c = strtoupper((string)($ex['colo'] ?? ''))) ? $c : null,
        'age_s' => max(0, (int)($ex['age_s'] ?? 0))];
    if (!empty($ex['error'])) $out['error'] = mb_substr((string)$ex['error'], 0, 160);
    return $out['ip'] || isset($out['error']) ? $out : null;
}
/** 2.44: ghi sự cố khi outbound rớt / hồi phục (cầu dao SeamlessOut đổi trạng thái) + giữ mốc down_since cho Automation; 2.45: IP ra đổi */
function pxOutTransitions(array $n, array &$outs): void {
    $prev = is_array($n['metrics']['outbounds'] ?? null) ? $n['metrics']['outbounds'] : [];
    foreach ($outs as $tag => &$o) {
        $p = is_array($prev[$tag] ?? null) ? $prev[$tag] : [];
        // 2.45: IP ra đổi (nhà cung cấp IP dân cư / WARP tự xoay IP, đổi quốc gia) → sự cố + mốc cho Automation
        $pi = $p['exit']['ip'] ?? null; $ni = $o['exit']['ip'] ?? null;
        if (isset($o['exit']) && !isset($o['exit']['ip']) && $pi) $o['exit'] = ['ip' => $pi, 'loc' => $p['exit']['loc'] ?? null] + $o['exit'];   // đo lỗi tạm thời: giữ IP cũ, không coi là đổi
        if ($pi && $ni && $pi !== $ni) {
            $pl = $p['exit']['loc'] ?? null; $nl = $o['exit']['loc'] ?? null;
            $o['exit_change'] = ['at' => time(), 'from' => $pi, 'to' => $ni, 'from_loc' => $pl, 'to_loc' => $nl];
            if (function_exists('opsEvent')) opsEvent((int)$n['id'], 'exit', $pl && $nl && $pl !== $nl ? 'error' : 'warn', "IP ra của $tag đổi $pi → $ni" . ($pl && $nl && $pl !== $nl ? " (quốc gia $pl → $nl)" : ''));
        } elseif (is_array($p['exit_change'] ?? null) && time() - (int)($p['exit_change']['at'] ?? 0) < 86400) $o['exit_change'] = $p['exit_change'];
        if (!isset($o['seamless'])) continue;
        // 2.47: LatencyWatch — đường ra chậm / rớt bất thường so với 24 giờ trước (dấu hiệu ISP bóp)
        $dw = $p['seamless']['degraded'] ?? null; $dn = $o['seamless']['degraded'] ?? null;
        if ($dn && !$dw && function_exists('opsEvent')) { opsEvent((int)$n['id'], 'latency', 'warn', "Outbound $tag chậm bất thường: $dn"); if (function_exists('mindTg')) mindTg($n, "🐢 Outbound $tag chậm bất thường: $dn"); }
        elseif (!$dn && $dw && function_exists('opsEvent')) opsEvent((int)$n['id'], 'latency', 'info', "Outbound $tag trở lại bình thường");
        $was = !empty($p['seamless']['open']); $now = !empty($o['seamless']['open']);
        if ($now) $o['down_since'] = $was && !empty($p['down_since']) ? (int)$p['down_since'] : time();
        if ($was === $now || !function_exists('opsEvent')) continue;
        if ($now) opsEvent((int)$n['id'], 'outbound', 'error', "Outbound $tag rớt — " . (!empty($o['seamless']['sticky']) ? 'đang giữ cố định IP ra, khách chờ đường hồi' : 'node chuyển kết nối mới sang đường dự phòng (nếu có)'));
        else opsEvent((int)$n['id'], 'outbound', 'info', "Outbound $tag hồi phục" . (!empty($p['down_since']) ? ' sau ' . (function_exists('secDur') ? secDur(max(0, time() - (int)$p['down_since'])) : (time() - (int)$p['down_since']) . 's') : ''));
    }
    unset($o);
}
function pxStatus(array $n, $st, $metrics = null): void {
    if (is_array($st) && $st) {
        $s = ['cpu' => round((float)($st['cpu'] ?? 0), 1), 'mem' => ['total' => (int)pxGet($st, 'mem.total', 0), 'used' => (int)pxGet($st, 'mem.used', 0)],
            'swap' => ['total' => (int)pxGet($st, 'swap.total', 0), 'used' => (int)pxGet($st, 'swap.used', 0)], 'disk' => ['total' => (int)pxGet($st, 'disk.total', 0), 'used' => (int)pxGet($st, 'disk.used', 0)], 'at' => gmdate('c')];
        db()->prepare('UPDATE px_nodes SET status = ? WHERE id = ?')->execute([json_encode($s), $n['id']]);
        $ver = (string)($st['version'] ?? '');
        if ($ver !== '' && preg_match('/^[0-9][0-9A-Za-z.\-+]{0,30}$/D', $ver) && $ver !== (string)($n['node_ver'] ?? ''))
            db()->prepare('UPDATE px_nodes SET node_ver = ? WHERE id = ?')->execute([$ver, $n['id']]);
        if (isset($st['wg']) && is_array($st['wg'])) {
            $ifs = [];
            foreach ($st['wg'] as $k => $v) {
                if (is_array($v) && isset($v['handshake'])) $ifs[strtolower((string)$k)] = ['if' => (string)($v['if'] ?? ''), 'hs' => (int)$v['handshake']];
                elseif (is_numeric($v)) $ifs[strtolower((string)$k)] = ['if' => (string)$k, 'hs' => (int)$v];
            }
            db()->prepare('UPDATE px_nodes SET kcfg_at = ?, kcfg_wg = ? WHERE id = ?')
                ->execute([lnow(), json_encode(['native' => true, 'v' => 5, 'at' => gmdate('c'), 'ifs' => $ifs]), $n['id']]);
        }
    }
    if (is_array($metrics) && $metrics) {
        $m = array_intersect_key($metrics, array_flip(['uptime', 'active_connections', 'total_connections', 'total_users', 'active_users', 'inbound_speed', 'outbound_speed', 'load', 'kernel_status']));
        foreach (['uptime', 'active_connections', 'total_connections', 'total_users', 'active_users', 'inbound_speed', 'outbound_speed'] as $ik) {
            if (isset($m[$ik])) $m[$ik] = max(0, (int)$m[$ik]);
        }
        if (isset($metrics['desync_mode']) && is_string($metrics['desync_mode'])) {
            $dm = strtolower(trim($metrics['desync_mode']));
            if (in_array($dm, ['off', 'tls-record', 'tcp-sni', 'adaptive'], true)) $m['desync_mode'] = $dm;
        }
        if (isset($metrics['desync_hits'])) $m['desync_hits'] = max(0, (int)$metrics['desync_hits']);
        if (isset($metrics['probe_bans'])) $m['probe_bans'] = max(0, (int)$metrics['probe_bans']);
        if (isset($metrics['balancers']) && is_array($metrics['balancers'])) {
            $bals = [];
            foreach (array_slice($metrics['balancers'], 0, 24, true) as $bTag => $bInfo) {
                if (!is_array($bInfo)) continue;
                $members = [];
                foreach (array_slice((array)($bInfo['members'] ?? []), 0, 24) as $mb) {
                    if (!is_array($mb) || empty($mb['tag'])) continue;
                    $members[] = [
                        'tag' => mb_substr((string)$mb['tag'], 0, 64),
                        'healthy' => !empty($mb['healthy']),
                        'rtt_ms' => isset($mb['rtt_ms']) && is_numeric($mb['rtt_ms']) ? max(0, (int)$mb['rtt_ms']) : null,
                        'fails' => max(0, (int)($mb['fails'] ?? 0)),
                    ];
                }
                $bals[mb_substr((string)$bTag, 0, 64)] = [
                    'strategy' => mb_substr((string)($bInfo['strategy'] ?? 'least-ping'), 0, 32),
                    'members' => $members,
                ];
            }
            if ($bals) $m['balancers'] = $bals;
        }
        if (isset($metrics['outbounds']) && is_array($metrics['outbounds'])) {
            $outs = [];
            foreach (array_slice($metrics['outbounds'], 0, 24, true) as $oTag => $oInfo) {
                if (!is_array($oInfo)) continue;
                $cleanTag = mb_substr((string)$oTag, 0, 64);
                if ($cleanTag === '') continue;
                $outs[$cleanTag] = [
                    'healthy' => !empty($oInfo['healthy']),
                    'rtt_ms' => isset($oInfo['rtt_ms']) && is_numeric($oInfo['rtt_ms']) ? max(0, (int)$oInfo['rtt_ms']) : null,
                    'at' => max(0, (int)($oInfo['at'] ?? time())),
                ];
                if (is_array($sm = $oInfo['seamless'] ?? null)) $outs[$cleanTag]['seamless'] = [   // 2.42: Levals SeamlessOut™ (levals-node ≥ 0.49)
                    'srtt_ms' => is_numeric($sm['srtt_ms'] ?? null) ? (int)$sm['srtt_ms'] : null, 'rttvar_ms' => (int)($sm['rttvar_ms'] ?? 0), 'hedge_ms' => (int)($sm['hedge_ms'] ?? 0),
                    'fails' => (int)($sm['fails'] ?? 0), 'open' => !empty($sm['open']), 'opens' => (int)($sm['opens'] ?? 0),
                    'sticky' => !empty($sm['sticky']), 'hold_left_s' => max(0, (int)($sm['hold_left_s'] ?? 0)),   // 2.43: chế độ giữ IP + thời gian còn giữ dự phòng (levals-node ≥ 0.50)
                    'hourly' => insHourlyClean($sm['hourly'] ?? null), 'degraded' => is_string($sm['degraded'] ?? null) ? mb_substr($sm['degraded'], 0, 120) : null];   // 2.47: LatencyWatch (levals-node ≥ 0.57)
                if (($ex = pxExitClean($oInfo['exit'] ?? null)) !== null) $outs[$cleanTag]['exit'] = $ex;   // 2.44: IP ra + quốc gia (levals-node ≥ 0.51)
            }
            pxOutTransitions($n, $outs);
            if ($outs) $m['outbounds'] = $outs;
        } elseif (is_array($n['metrics']['outbounds'] ?? null)) {
            $m['outbounds'] = $n['metrics']['outbounds'];
        }
        if (function_exists('mindClean') && ($mi = mindClean($metrics['mind'] ?? null)) !== null) { mindTransitions($n, $mi, $n['metrics']['mind'] ?? null); $m['mind'] = $mi; }   // 2.46: NodeMind (levals-node ≥ 0.53)
        elseif (is_array($n['metrics']['mind'] ?? null)) $m['mind'] = $n['metrics']['mind'];
        if (function_exists('insDiagIn')) insDiagIn($n, $metrics['diag'] ?? null);   // 2.49: kết quả chẩn đoán từ xa
        if (is_array($bw = $metrics['bandwidth'] ?? null) && ($mb = (int)($bw['down_mbps'] ?? 0)) > 0) $m['bandwidth'] = ['down_mbps' => min($mb, 1000000), 'at' => (int)($bw['at'] ?? time())];   // 2.49: BandwidthProbe
        elseif (is_array($n['metrics']['bandwidth'] ?? null)) $m['bandwidth'] = $n['metrics']['bandwidth'];
        // 2.50: ThreatShield + giờ vắng khách (levals-node ≥ 0.60)
        if (is_array($t = $metrics['threat'] ?? null)) $m['threat'] = ['domains' => max(0, (int)($t['domains'] ?? 0)), 'blocked' => max(0, (int)($t['blocked'] ?? 0)), 'loaded_at' => max(0, (int)($t['loaded_at'] ?? 0))];
        if (isset($metrics['quiet_hour']) && is_numeric($metrics['quiet_hour'])) $m['quiet_hour'] = max(0, min(23, (int)$metrics['quiet_hour']));
        if (function_exists('insNodeV061')) insNodeV061($n, $metrics, $m);
        if (function_exists('insNodeV062')) insNodeV062($n, $metrics, $m);
        if (function_exists('auNodeV063')) auNodeV063($n, $metrics, $m);   // 2.54: AbuseGuard, AutoTune, né chặn   // 2.52: chứng chỉ, Watchdog, nhường chỗ thiết bị, thống kê ứng dụng   // 2.51: mở khoá dự phòng, giờ cao điểm, ConfigGuard, IPRep (levals-node ≥ 0.61)
        elseif (isset($n['metrics']['quiet_hour'])) $m['quiet_hour'] = $n['metrics']['quiet_hour'];
        if (($ex = pxExitClean($metrics['exit_direct'] ?? null)) !== null) $m['exit_direct'] = $ex;   // 2.44: IP ra khi đi thẳng = IP VPS
        elseif (is_array($n['metrics']['exit_direct'] ?? null)) $m['exit_direct'] = $n['metrics']['exit_direct'];
        if (isset($metrics['unlock']) && is_array($metrics['unlock'])) {
            $u = $metrics['unlock'];
            $svcs = [];
            foreach (['chatgpt', 'netflix', 'youtube', 'tiktok', 'claude', 'gemini', 'prime', 'disney'] as $sk) {   // 2.50: + Gemini, Prime Video, Disney+ (levals-node ≥ 0.60)
                if (isset($u['services'][$sk]) && is_array($u['services'][$sk])) {
                    $sv = $u['services'][$sk];
                    $svcs[$sk] = [
                        'status' => mb_substr((string)($sv['status'] ?? 'blocked'), 0, 16),
                        'region' => preg_replace('/[^A-Z]/', '', strtoupper(mb_substr((string)($sv['region'] ?? ''), 0, 4))),
                        'via' => mb_substr((string)($sv['via'] ?? ''), 0, 64),
                    ];
                }
            }
            $m['unlock'] = [
                'at' => max(0, (int)($u['at'] ?? time())),
                'exit_ip' => mb_substr((string)($u['exit_ip'] ?? ''), 0, 64),
                'exit_loc' => preg_replace('/[^A-Z]/', '', strtoupper(mb_substr((string)($u['exit_loc'] ?? ''), 0, 4))),
                'warp' => mb_substr((string)($u['warp'] ?? 'off'), 0, 16),
                'colo' => preg_replace('/[^A-Z0-9]/', '', strtoupper(mb_substr((string)($u['colo'] ?? ''), 0, 8))),
                'rtt_ms' => max(0, (int)($u['rtt_ms'] ?? 0)),
                'exit_via' => mb_substr((string)($u['exit_via'] ?? ''), 0, 64),
                'services' => $svcs,
            ];
            if (function_exists('insUnlockDiff')) insUnlockDiff($n, (array)($n['metrics']['unlock']['services'] ?? []), $svcs);   // 2.50: báo khi mất / có lại mở khoá
        } elseif (is_array($n['metrics']['unlock'] ?? null)) {
            $m['unlock'] = $n['metrics']['unlock'];
        }
        $repVer = (string)($st['version'] ?? $n['node_ver'] ?? '');
        if (isset($metrics['ota']) && is_array($metrics['ota'])) {
            $o = $metrics['ota'];
            $oTarget = preg_replace('/[^0-9.]/', '', (string)($o['target'] ?? ''));
            $oState = strtolower(trim((string)($o['state'] ?? '')));
            if ($oTarget !== '' && in_array($oState, ['queued', 'scheduled', 'downloading', 'verifying', 'restarting', 'error'], true)) {   // 2.50: scheduled = QuietUpdate chờ giờ vắng
                if ($repVer === '' || version_compare($repVer, $oTarget, '<')) {
                    $defaultPct = match ($oState) {
                        'queued', 'scheduled' => 4,
                        'downloading' => 35,
                        'verifying' => 92,
                        'restarting' => 100,
                        default => 0,
                    };
                    $m['ota'] = [
                        'state' => $oState,
                        'target' => mb_substr($oTarget, 0, 24),
                        'progress' => isset($o['progress']) && is_numeric($o['progress']) ? max(0, min(100, (int)$o['progress'])) : $defaultPct,
                        'downloaded_bytes' => max(0, (int)($o['downloaded_bytes'] ?? 0)),
                        'total_bytes' => max(0, (int)($o['total_bytes'] ?? 0)),
                        'message' => mb_substr(trim((string)($o['message'] ?? '')), 0, 240),
                        'at' => max(0, (int)($o['at'] ?? time())),
                    ];
                } else {
                    try { \Illuminate\Support\Facades\Cache::forget("ota:rest:{$n['id']}"); } catch (\Throwable $e) {}
                }
            }
        } elseif (is_array($n['metrics']['ota'] ?? null)) {
            $prevOta = $n['metrics']['ota'];
            $oTarget = (string)($prevOta['target'] ?? '');
            $oAt = (int)($prevOta['at'] ?? 0);
            if ($oTarget !== '' && ($repVer === '' || version_compare($repVer, $oTarget, '<')) && (time() - $oAt) < 150) {
                $m['ota'] = $prevOta;
            } elseif ($oTarget !== '' && $repVer !== '' && version_compare($repVer, $oTarget, '>=')) {
                try { \Illuminate\Support\Facades\Cache::forget("ota:rest:{$n['id']}"); } catch (\Throwable $e) {}
            }
        }
        // Levals TrafficLedger™ (levals-node ≥ 0.41): hàng chờ / lỗi đẩy lưu lượng phía node
        if (isset($metrics['traffic_push']) && is_array($metrics['traffic_push'])) {
            $tp = $metrics['traffic_push'];
            $m['traffic_push'] = [
                'pending_batches' => max(0, (int)($tp['pending_batches'] ?? 0)),
                'pending_bytes' => max(0, (int)($tp['pending_bytes'] ?? 0)),
                'ok_total' => max(0, (int)($tp['ok_total'] ?? 0)),
                'fail_total' => max(0, (int)($tp['fail_total'] ?? 0)),
                'fail_streak' => max(0, (int)($tp['fail_streak'] ?? 0)),
                'last_ok_at' => max(0, (int)($tp['last_ok_at'] ?? 0)),
                'last_error' => mb_substr((string)($tp['last_error'] ?? ''), 0, 160),
                'spool' => !empty($tp['spool']),
            ];
        } elseif (is_array($n['metrics']['traffic_push'] ?? null)) {
            $m['traffic_push'] = $n['metrics']['traffic_push'];
        }
        $m['at'] = gmdate('c');
        db()->prepare('UPDATE px_nodes SET metrics = ? WHERE id = ?')->execute([json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $n['id']]);
    }
}
function pxNodeApi(string $what): never {
    if (in_array($what, ['transitsh', 'transitcfg', 'transitping'], true)) pxTransitApi($what);   // Levals TransitKit™ (2.34.1)
    $n = pxNodeAuth($what);
    $in = input();
    $restOtaReply = function (array $payload) use ($n): never {
        $ota = pxPendingRestOta($n);
        $cmd = function_exists('guardNodeCmdTake') ? guardNodeCmdTake((int)$n['id']) : null;   // 2.39: lệnh khởi động lại (levals-node ≥ 0.47)
        $hdr = [];
        if ($cmd !== null) { $payload['cmd'] = $cmd; $hdr['X-Levals-Cmd'] = $cmd; }
        if ($ota !== null) {
            $payload['update_to'] = $ota;
            pxReply($payload, 200, false, ['X-Levals-Update' => $ota] + $hdr);
        }
        pxReply($payload, 200, false, $hdr);
    };
    switch ($what) {
        case 'handshake': pxTouch($n); $restOtaReply(['websocket' => pxWsInfo(), 'settings' => pxIntervals()]);
        case 'config': pxTouch($n); pxReply(pxNodeConfig($n), 200, true);
        case 'user':
            pxTouch($n);
            if (function_exists('secSuspendSweep')) secSuspendSweep();   // 2.37: mở đúng giờ những khách hết tạm ngưng
            $users = pxNodeUsers($n);
            pxReply(['users' => $users], 200, true);
        case 'report':
            pxTouch($n, true);
            pxPushOnce($n, $in['push_id'] ?? null, fn() => pxTrafficIn($n, $in['traffic'] ?? null));
            if (isset($in['alive'])) pxAlive($n, $in['alive']);
            pxOnlineTouch($n, $in['online'] ?? null, isset($in['alive']));
            pxStatus($n, $in['status'] ?? null, $in['metrics'] ?? null);
            $restOtaReply(['data' => true]);
        case 'push':
            pxTouch($n, true);
            $trafficPayload = array_diff_key($in, array_flip(['token', 'node_id', 'node_type', 'machine_id', '__px', 'push_id']));
            // Levals ExactTraffic™ (levals-node ≥ 0.40): lô gửi lại có cùng push_id → đã cộng rồi, chỉ trả OK
            if (!pxPushOnce($n, $in['push_id'] ?? null, fn() => pxTrafficIn($n, $trafficPayload))) $restOtaReply(['data' => true, 'duplicate' => true]);
            if (!$trafficPayload) db()->prepare('UPDATE px_nodes SET online = 0 WHERE id = ? AND online != 0')->execute([$n['id']]);
            $restOtaReply(['data' => true]);
        case 'reqs': opsReqsIn($n, $in['reqs'] ?? null, $in['udp'] ?? null); pxReply(['data' => true]);   // Levals RequestMeter™ (levals-node ≥ 0.48)
        case 'mind': pxTouch($n, true); if (function_exists('opsMindIn')) opsMindIn($n, $in['abuse'] ?? null); pxReply(['data' => true]);   // 2.46: Levals NodeMind™ (levals-node ≥ 0.53)
        case 'audit': pxTouch($n, true); secAuditIn($n, is_array($in['hits'] ?? null) ? $in['hits'] : []); pxReply(['data' => true]);   // Levals AuditGuard™
        case 'alive': pxTouch($n, true); pxAlive($n, array_diff_key($in, array_flip(['token', 'node_id', 'node_type', 'machine_id', '__px']))); pxReply(['data' => true]);
        case 'alivelist':
            $since = gmdate('Y-m-d H:i:s', time() - 3 * pxIntervals()['push_interval'] - 60);
            $allow = pxAllowedNodeUidMap($n);
            $cnt = [];
            foreach (db()->query("SELECT a.user_id, a.ips FROM px_alive a JOIN px_users u ON u.id = a.user_id WHERE u.device_limit > 0 AND a.at > '$since'")->fetchAll() as $r) {
                $uid = (int)$r['user_id'];
                if (!isset($allow[$uid])) continue;
                foreach (pxJ($r['ips'], []) as $ip) $cnt[$uid][$ip] = 1;
            }
            pxReply(['alive' => (object)array_map('count', $cnt)]);
        case 'status': pxTouch($n, true); pxStatus($n, $in, $in); $restOtaReply(['data' => true, 'code' => 0, 'message' => 'success']);
        case 'kconfig':   // 11.42: file cấu hình bổ sung của nhân (kernel.custom_config) — script đồng bộ trên máy node tải mỗi phút
            // 11.48: script v2 báo phiên bản + lần bắt tay cuối của từng card WireGuard kernel (wg=sgw5:1700000000,…)
            $wg = ['v' => (int)($_GET['v'] ?? 1), 'cc' => (int)($_GET['cc'] ?? 1), 'at' => gmdate('c'), 'ifs' => []];
            foreach (explode(',', (string)($_GET['wg'] ?? '')) as $kv) if (preg_match('/^(sgw\d{1,6}):(\d{1,12})$/D', $kv, $m)) $wg['ifs'][$m[1]] = (int)$m[2];
            db()->prepare('UPDATE px_nodes SET kcfg_at = ?, kcfg_wg = ? WHERE id = ?')->execute([lnow(), json_encode($wg), $n['id']]);
            $n['kcfg_at'] = lnow(); $n['kcfg_wg'] = $wg;
            throw new \App\Core\ApiResponse(new \Illuminate\Http\Response(json_encode(pxKernelCustom($n) ?: new \stdClass(), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n", 200, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']));
        case 'wgconf':   // 11.48: cấu hình card WireGuard kernel cho script xbn-kcfg v2 (chỉ khoá / địa chỉ, không có lệnh)
            throw new \App\Core\ApiResponse(new \Illuminate\Http\Response(pxoWgConfText($n), 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']));
    }
    pxReply(['message' => 'Not found'], 404);
}

/* ======================= Link đăng ký ======================= */
/** Danh sách node cho một người dùng: mật khẩu theo giao thức, cổng nhảy (hysteria) — như getAvailableServers của Xboard */
/** Node trung chuyển: lấy giao thức + cài đặt + khoá SS2022 của node cha, giữ địa chỉ / cổng / tên / nhóm riêng */
function pxResolve(array $n, array $byId): ?array {
    if (!$n['parent_id']) return $n;
    $p = $byId[$n['parent_id']] ?? null;
    if (!$p || $p['parent_id']) return null;
    $n['type'] = $p['type']; $n['protocol_settings'] = $p['protocol_settings']; $n['created_ts'] = $p['created_ts'];
    if (!$n['group_ids']) $n['group_ids'] = $p['group_ids'];
    if (($n['country'] ?? '') === '') $n['country'] = $p['country'] ?? '';   // 11.32
    // SNI trống → client sẽ lấy địa chỉ máy transit làm SNI (sai chứng chỉ) → điền tên miền của node cha
    $ps = &$n['protocol_settings'];
    if ((int)($ps['tls'] ?? 0) === 1 && isset($ps['tls_settings']) && empty($ps['tls_settings']['server_name'])) $ps['tls_settings']['server_name'] = $p['host'];
    if (in_array($p['type'], ['hysteria', 'tuic', 'anytls'], true) && empty($ps['tls']['server_name'])) $ps['tls']['server_name'] = $p['host'];
    unset($ps);
    return $n;
}
/** 11.32: mã quốc gia (ISO 3166-1 alpha-2) → emoji cờ; tên đã có cờ ở đầu thì không gắn thêm */
function pxFlag(string $cc): string { $cc = strtoupper($cc); if (!preg_match('/^[A-Z]{2}$/D', $cc)) return ''; return mb_chr(0x1F1E6 + ord($cc[0]) - 65) . mb_chr(0x1F1E6 + ord($cc[1]) - 65); }
function pxHasFlag(string $name): bool { return (bool)preg_match('/^\s*[\x{1F1E6}-\x{1F1FF}]{2}/u', $name); }
/** Quốc gia theo IP của địa chỉ node (ipwho.is → country.is), nhớ 30 ngày */
function pxGeo(string $host): string {
    $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : (gethostbyname($host) ?: '');
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return '';
    return (string)cache()->remember('pxgeo:' . $ip, 30 * 86400, function () use ($ip) {
        [$st, , $j] = ptHttp('https://ipwho.is/' . rawurlencode($ip) . '?fields=success,country_code', 'GET', null, ['Accept: application/json'], 8);
        if ($st === 200 && !empty($j['success']) && preg_match('/^[A-Z]{2}$/D', (string)($j['country_code'] ?? ''))) return $j['country_code'];
        [$st, , $j] = ptHttp('https://api.country.is/' . rawurlencode($ip), 'GET', null, ['Accept: application/json'], 8);
        return $st === 200 && preg_match('/^[A-Z]{2}$/D', (string)($j['country'] ?? '')) ? $j['country'] : '';
    });
}
/** Quốc gia theo IP CHỈ đọc từ cache (không gọi HTTP) — dùng cho danh sách dài (log tải link) để không nghẽn */
function pxGeoCached(string $ip): string {
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return '';
    $v = cache()->get('pxgeo:' . $ip);
    return (is_string($v) && preg_match('/^[A-Z]{2}$/D', $v)) ? $v : '';
}
function pxUserServers(array $u): array {
    $out = []; $all = pxNodes(); $byId = array_column($all, null, 'id');
    foreach ($all as $n) {
        if (!$n['show'] || !empty($n['disabled']) || ($n['parent_id'] && !empty($byId[$n['parent_id']]['disabled']))) continue;
        if (function_exists('opsMaintSet') && (isset(opsMaintSet()[(int)$n['id']]) || ($n['parent_id'] && isset(opsMaintSet()[(int)$n['parent_id']])))) continue;   // 2.38: node đang bảo trì   // 11.50: node (hoặc node cha) đang tắt
        $n = pxResolve($n, $byId); if (!$n) continue;
        if ($n['group_ids'] && $u['group_id'] && !in_array((int)$u['group_id'], $n['group_ids'], true)) continue;
        $src = $n['parent_id'] ? ($byId[$n['parent_id']] ?? $n) : $n;   // 11.27: hết hạn mức lưu lượng của node → ẩn khỏi link đăng ký (như Xboard)
        if (pxNodeOver($src)) continue;
        $n['rate'] = pxCurrentRate($src);
        $port = (string)$n['port'];
        if (str_contains($port, '-')) { [$a, $b] = array_map('intval', explode('-', $port, 2)); $n['ports'] = $port; $n['port'] = random_int(min($a, $b), max($a, $b)); }
        else $n['port'] = (int)$port;
        $pw = $u['uuid'];
        if ($n['type'] === 'shadowsocks' && isset(PX_SS2022[$n['protocol_settings']['cipher']])) {
            [$sk, $uk] = PX_SS2022[$n['protocol_settings']['cipher']];
            $pw = pxServerKey($n, $sk) . ':' . base64_encode(substr($u['uuid'], 0, $uk));
        }
        $n['password'] = $pw;
        // Levals SmartSub™: đóng dấu chỉ số sức khoẻ lấy từ node giữ kết nối ($src = node cha nếu là bản sao)
        $n['__last_check'] = $src['last_check_at'] ?? null;
        $n['__load'] = (int)($src['online'] ?? 0);
        $n['__cpu'] = (float)(is_array($src['status'] ?? null) ? ($src['status']['cpu'] ?? 0) : 0);
        $n['__q'] = function_exists('insQualityScore') ? insQualityScore($src['metrics'] ?? null) : null;   // 2.48: độ trễ / lỗi đo trên node
        $out[] = $n;
    }
    return $out;
}

/** Levals SmartSub™: sắp node trong link đăng ký theo sức khoẻ (node sống trước, loại node chết),
 *  ưu tiên cùng quốc gia khách rồi tải thấp. Không bao giờ trả rỗng. Tắt bằng px_sub_smart = 0. */
function pxSmartOrder(array $servers, ?array $u = null): array {
    if (function_exists('schedOrder') && ($o = schedOrder($servers, $u)) !== null) return $o;   // 2.39: Levals SmartScheduler™
    $strip = static fn(array $n): array => array_diff_key($n, ['__last_check' => 1, '__load' => 1, '__cpu' => 1, '__q' => 1]);
    if (count($servers) < 2 || (string)setting('px_sub_smart', '1') !== '1') return array_map($strip, $servers);
    $deadSec = max(60, (int)setting('px_sub_dead_sec', '600'));
    $now = time();
    $cc = function_exists('ptVisitorCountry') ? (string)(ptVisitorCountry() ?? '') : '';
    $aff = function_exists('auSubAffinity') ? auSubAffinity($u, clientIp()) : [];   // 2.56: link cá nhân hoá
    $car = function_exists('nxCarrierOf') ? nxCarrierOf(clientIp()) : null;   // 2.59: tự né node đang bị nhà mạng của khách chặn
    $blk = function_exists('flCarrierBlocked') ? flCarrierBlocked($car) : [];
    if ($blk && function_exists('flCarrierGood')) foreach (flCarrierGood($car) as $gid => $cnt) $aff[(int)$gid] = max($aff[(int)$gid] ?? 0, 2.5);   // node khách cùng nhà mạng đang vào được
    if ($u && function_exists('nxPrefNodes')) foreach (array_reverse(nxPrefNodes((int)$u['id'])) as $i => $pid) $aff[$pid] = 3 + $i;   // 2.58: node khách tự đo & chọn — xếp trên mọi node đã học
    $scored = [];
    foreach ($servers as $i => $n) {
        $lc = $n['__last_check'] ?? null;
        $known = $lc ? 1 : 0;
        $alive = ($lc && ($now - strtotime($lc . ' UTC')) <= $deadSec) ? 1 : 0;
        $scored[] = [
            'i' => $i, 'n' => $n,
            'alive' => $alive,
            'known' => $known,
            'same' => ($cc !== '' && strtoupper((string)($n['country'] ?? '')) === $cc) ? 1 : 0,
            'load' => (int)($n['__load'] ?? 0),
            'cpu' => (float)($n['__cpu'] ?? 0),
            'sort' => (int)($n['sort'] ?? 0),
            'q' => $n['__q'] ?? null,
            'aff' => (int)round(4 * ($aff[(int)$n['id']] ?? $aff[(int)($n['parent_id'] ?? 0)] ?? 0)),   // 0..4 đã học; node khách chọn: 12+
            'blk' => isset($blk[(int)$n['id']]) || isset($blk[(int)($n['parent_id'] ?? 0)]) ? 1 : 0,   // 0..4: khách / người cùng dải mạng hay dùng node này
        ];
    }
    // 2.48: xếp theo chất lượng (LatencyWatch) — gom theo bậc 50 ms để chênh lệch nhỏ không lấn thứ tự theo tải; node chưa có số liệu lấy mức giữa
    $qs = array_values(array_filter(array_column($scored, 'q'), fn($v) => $v !== null)); sort($qs);
    $qmid = $qs ? $qs[intdiv(count($qs), 2)] : 0; $qOn = function_exists('insQualityOn') && insQualityOn();
    foreach ($scored as &$x) $x['qb'] = $qOn ? intdiv((int)($x['q'] ?? $qmid), 50) : 0; unset($x);
    // Có ít nhất 1 node sống → loại node đã chết (vẫn giữ node chưa từng báo cáo để không ẩn node mới).
    if (array_filter($scored, fn($x) => $x['alive'])) {
        $scored = array_values(array_filter($scored, fn($x) => $x['alive'] || $x['known'] === 0));
    }
    usort($scored, fn($a, $b) =>
        [$a['blk'], $b['alive'], $b['known'], $b['aff'], $b['same'], $a['qb'], $a['load'], $a['cpu'], $a['sort'], $a['i']]
        <=>
        [$b['blk'], $a['alive'], $a['known'], $a['aff'], $a['same'], $b['qb'], $b['load'], $b['cpu'], $b['sort'], $b['i']]
    );
    return array_map(function ($x) { $n = $x['n']; unset($n['__last_check'], $n['__load'], $n['__cpu']); return $n; }, $scored);
}

/** Levals AntiFraud™: chấm điểm rủi ro chia sẻ/bán lại tài khoản từ IP trực tiếp (px_alive, cửa sổ gần đây).
 *  Tín hiệu: (1) số IP vượt xa giới hạn thiết bị, (2) IP dùng chung bởi nhiều tài khoản (reseller/pool).
 *  CHỈ báo cáo cho admin xem — không tự khoá (IP CGNAT/di động có thể dùng chung hợp lệ). */
function pxFraudScan(int $windowSec = 1800): array {
    $windowSec = max(300, min(3600, $windowSec));
    $since = gmdate('Y-m-d H:i:s', time() - $windowSec);
    $userIps = []; $ipUsers = [];
    foreach (db()->query("SELECT user_id, ips FROM px_alive WHERE at > '$since'")->fetchAll() as $r) {
        $uid = (int)$r['user_id'];
        foreach (pxJ($r['ips'], []) as $ip) {
            $ip = (string)$ip; if ($ip === '') continue;
            $userIps[$uid][$ip] = 1; $ipUsers[$ip][$uid] = 1;
        }
    }
    if (!$userIps) return ['generated_at' => gmdate('c'), 'window' => $windowSec, 'shared_ip_count' => 0, 'users' => []];
    $ids = implode(',', array_map('intval', array_keys($userIps)));
    $meta = [];
    foreach (db()->query("SELECT id, name, device_limit FROM px_users WHERE id IN ($ids)")->fetchAll() as $r)
        $meta[(int)$r['id']] = ['name' => (string)($r['name'] ?? ('#' . $r['id'])), 'dl' => (int)$r['device_limit']];
    $sharedIps = []; // IP dùng bởi >= 3 tài khoản khác nhau
    foreach ($ipUsers as $ip => $us) if (count($us) >= 3) $sharedIps[$ip] = count($us);
    $out = [];
    foreach ($userIps as $uid => $ips) {
        $nip = count($ips); $dl = $meta[$uid]['dl'] ?? 0;
        $myShared = 0; $maxCluster = 0;
        foreach ($ips as $ip => $_) if (isset($sharedIps[$ip])) { $myShared++; $maxCluster = max($maxCluster, $sharedIps[$ip]); }
        $score = 0; $reasons = [];
        if ($dl > 0 && $nip > $dl * 2) { $score += min(40, ($nip - $dl) * 5); $reasons[] = "Số IP ($nip) vượt xa giới hạn thiết bị ($dl)"; }
        elseif ($nip >= 8) { $score += min(30, $nip * 2); $reasons[] = "Nhiều IP đồng thời ($nip)"; }
        if ($myShared > 0) { $score += min(55, $myShared * 10 + $maxCluster * 3); $reasons[] = "$myShared IP dùng chung với tài khoản khác (cụm tối đa $maxCluster)"; }
        if ($score <= 0) continue;
        $out[] = ['id' => $uid, 'name' => $meta[$uid]['name'] ?? ('#' . $uid), 'score' => (int)min(100, $score),
            'distinct_ips' => $nip, 'device_limit' => $dl, 'shared_ips' => $myShared, 'max_cluster' => $maxCluster, 'reasons' => $reasons];
    }
    usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
    return ['generated_at' => gmdate('c'), 'window' => $windowSec, 'shared_ip_count' => count($sharedIps), 'users' => array_slice($out, 0, 200)];
}
function pxFp($ps): ?string { $u = $ps['utls'] ?? null; if (!is_array($u) || empty($u['enabled'])) return null; $f = (string)($u['fingerprint'] ?? 'chrome'); return $f === 'random' ? ['chrome', 'firefox', 'safari', 'ios', 'edge'][random_int(0, 4)] : $f; }
function pxNetQuery(array $ps, array $n, array &$q, bool $vmessStyle = false): void {
    $ns = $ps['network_settings'] ?? [];
    switch ($ps['network'] ?? 'tcp') {
        case 'ws': $q['type'] = 'ws'; if ($p = pxGet($ns, 'path')) $q['path'] = $p; if ($h = pxGet($ns, 'headers.Host')) $q['host'] = $h; break;
        case 'grpc': $q['type'] = 'grpc'; if ($p = pxGet($ns, 'serviceName')) $q[$vmessStyle ? 'path' : 'serviceName'] = $p; break;
        case 'h2': $q['type'] = 'http'; if ($p = pxGet($ns, 'path')) $q['path'] = $p; if ($h = pxGet($ns, 'host')) $q['host'] = is_array($h) ? implode(',', $h) : $h; break;
        case 'httpupgrade': $q['type'] = 'httpupgrade'; if ($p = pxGet($ns, 'path')) $q['path'] = $p; $q['host'] = pxGet($ns, 'host', $n['host']); break;
        case 'xhttp': $q['type'] = 'xhttp'; if ($p = pxGet($ns, 'path')) $q['path'] = $p; $q['host'] = pxGet($ns, 'host', $n['host']); $q['mode'] = pxGet($ns, 'mode', 'auto');
            if (($e = pxGet($ns, 'extra')) && is_array($e)) $q['extra'] = json_encode($e); break;
        case 'tcp': $q['type'] = 'tcp'; if (pxGet($ns, 'header.type', 'none') === 'http') { $q['headerType'] = 'http'; if ($p = pxGet($ns, 'header.request.path')) $q['path'] = is_array($p) ? $p[0] : $p; } break;
        default: $q['type'] = $ps['network'] ?? 'tcp';
    }
}
/** Một dòng link (vless:// vmess:// …) — chuyển từ App\Protocols\General (Xboard) */
/** Levals SNI Spread™ (Levals tự phát triển, bật trong Proxy → Cài đặt): link đăng ký của mỗi khách dùng một SNI trong
 *  server_name_pool của node REALITY (chọn ổn định theo mã khách: cùng khách luôn cùng SNI, khách khác nhau rải đều) thay
 *  vì toàn bộ khách cùng một SNI → khó bị nhận diện / chặn hàng loạt theo một tên miền. Cần levals-node ≥ 0.40 (nhận cả pool).
 *  Không có pool / tắt → giữ nguyên server_name. */
function pxSniSpread(array $ps, string $userKey): array {
    static $on = null;
    $on ??= setting('px_sni_spread', '0') === '1';
    if (!$on || $userKey === '' || !is_array($ps['reality_settings'] ?? null)) return $ps;
    $r = $ps['reality_settings'];
    $cur = strtolower(trim((string)($r['server_name'] ?? '')));
    $pool = [];
    foreach (array_merge([$cur], (array)($r['server_name_pool'] ?? [])) as $h) {
        $h = strtolower(trim((string)$h));
        if ($h !== '' && !in_array($h, $pool, true)) $pool[] = $h;
    }
    if (count($pool) < 2) return $ps;
    sort($pool);   // thứ tự cố định → khách giữ nguyên SNI khi pool không đổi (dù server_name hiện tại xoay vòng)
    $ps['reality_settings']['server_name'] = $pool[crc32($userKey) % count($pool)];
    return $ps;
}

function pxLink(array $n): string {
    $ps = pxSniSpread($n['protocol_settings'], (string)($n['password'] ?? '')); $pw = $n['password']; $name = rawurlencode($n['name']); $addr = pxWrap6($n['host']); $port = $n['port'];
    switch ($n['type']) {
        case 'vless':
            $q = ['encryption' => pxGet($ps, 'encryption.enabled') ? (pxGet($ps, 'encryption.encryption') ?: 'none') : 'none', 'security' => 'none'];
            if ($f = pxFlow($ps)) $q['flow'] = $f;
            if ((int)$ps['tls'] === 1) { $q['security'] = 'tls'; if ($s = pxGet($ps, 'tls_settings.server_name')) $q['sni'] = $s; if (pxGet($ps, 'tls_settings.allow_insecure')) $q['allowInsecure'] = '1'; }
            if ((int)$ps['tls'] === 2) { $q['security'] = 'reality'; $q['pbk'] = pxGet($ps, 'reality_settings.public_key'); $q['sid'] = pxGet($ps, 'reality_settings.short_id'); $q['sni'] = pxGet($ps, 'reality_settings.server_name'); $q['spx'] = '/'; }
            if ((int)$ps['tls'] && ($fp = pxFp($ps))) $q['fp'] = $fp;
            pxNetQuery($ps, $n, $q);
            return "vless://$pw@$addr:$port?" . http_build_query(array_filter($q, fn($v) => $v !== null && $v !== '')) . "#$name";
        case 'vmess':
            $c = ['v' => '2', 'ps' => $n['name'], 'add' => $n['host'], 'port' => (string)$port, 'id' => $pw, 'aid' => '0', 'net' => $ps['network'] ?: 'tcp', 'type' => 'none', 'host' => '', 'path' => '', 'tls' => (int)$ps['tls'] ? 'tls' : ''];
            if ($s = pxGet($ps, 'tls_settings.server_name')) $c['sni'] = $s;
            if ($fp = pxFp($ps)) $c['fp'] = $fp;
            $q = []; pxNetQuery($ps, $n, $q, true);
            if (($ps['network'] ?? '') === 'tcp' && ($q['headerType'] ?? '') === 'http') { $c['type'] = 'http'; $c['path'] = $q['path'] ?? '/'; }
            elseif (in_array($ps['network'], ['ws', 'grpc', 'httpupgrade', 'xhttp', 'h2'], true)) { $c['type'] = $ps['network'] === 'h2' ? 'h2' : ($ps['network'] === 'grpc' ? 'gun' : 'none'); $c['path'] = $q['path'] ?? ''; $c['host'] = $q['host'] ?? ''; if (isset($q['mode'])) $c['mode'] = $q['mode']; }
            return 'vmess://' . base64_encode(json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        case 'trojan':
            $q = [];
            if ((int)$ps['tls'] === 2) { $q['security'] = 'reality'; $q['pbk'] = pxGet($ps, 'reality_settings.public_key'); $q['sid'] = pxGet($ps, 'reality_settings.short_id'); $q['sni'] = pxGet($ps, 'reality_settings.server_name'); }
            else { $q['security'] = 'tls'; if ($s = pxGet($ps, 'tls_settings.server_name')) { $q['sni'] = $s; $q['peer'] = $s; } if (pxGet($ps, 'tls_settings.allow_insecure')) $q['allowInsecure'] = '1'; }
            if ($fp = pxFp($ps)) $q['fp'] = $fp;
            pxNetQuery($ps, $n, $q);
            return "trojan://" . rawurlencode($pw) . "@$addr:$port?" . http_build_query(array_filter($q, fn($v) => $v !== null && $v !== '')) . "#$name";
        case 'shadowsocks':
            $s = rtrim(strtr(base64_encode($ps['cipher'] . ':' . $pw), '+/', '-_'), '=');
            $url = "ss://$s@$addr:$port";
            if ($ps['plugin'] && $ps['plugin_opts']) $url .= '/?plugin=' . rawurlencode($ps['plugin'] . ';' . $ps['plugin_opts']);
            return "$url#$name";
        case 'hysteria':
            $q = ['insecure' => pxGet($ps, 'tls.allow_insecure') ? '1' : '0']; if ($s = pxGet($ps, 'tls.server_name')) $q['sni'] = $s;
            if ((int)$ps['version'] === 2) {
                if (pxGet($ps, 'obfs.open')) { $q['obfs'] = 'salamander'; $q['obfs-password'] = pxGet($ps, 'obfs.password'); }
                if (isset($n['ports'])) $q['mport'] = $n['ports'];
                return "hysteria2://" . rawurlencode($pw) . "@$addr:$port?" . http_build_query($q) . "#$name";
            }
            $q += ['protocol' => 'udp', 'auth' => $pw]; if ($x = pxGet($ps, 'bandwidth.up')) $q['upmbps'] = $x; if ($x = pxGet($ps, 'bandwidth.down')) $q['downmbps'] = $x;
            if (pxGet($ps, 'obfs.open') && ($o = pxGet($ps, 'obfs.password'))) { $q['obfs'] = 'xplus'; $q['obfsParam'] = $o; }
            return "hysteria://$addr:$port?" . http_build_query($q) . "#$name";
        case 'tuic':
            $q = ['congestion_control' => $ps['congestion_control'] ?: 'cubic', 'udp-relay-mode' => $ps['udp_relay_mode'] ?: 'native'];
            if ($s = pxGet($ps, 'tls.server_name')) $q['sni'] = $s;
            if ($a = $ps['alpn']) $q['alpn'] = is_array($a) ? implode(',', $a) : $a;
            if (pxGet($ps, 'tls.allow_insecure')) $q['insecure'] = '1';
            return "tuic://$pw:$pw@$addr:$port?" . http_build_query($q) . "#$name";
        case 'anytls':
            return "anytls://" . rawurlencode($pw) . "@$addr:$port?" . http_build_query(array_filter(['sni' => pxGet($ps, 'tls.server_name'), 'insecure' => pxGet($ps, 'tls.allow_insecure') ? '1' : null])) . "#$name";
        case 'socks': case 'mixed': return 'socks://' . base64_encode("$pw:$pw") . "@$addr:$port#$name";
        case 'http':
            $q = (int)($ps['tls'] ?? 0) ? array_filter(['security' => 'tls', 'sni' => pxGet($ps, 'tls_settings.server_name'), 'allowInsecure' => pxGet($ps, 'tls_settings.allow_insecure') ? '1' : '0']) : [];
            return 'http://' . base64_encode("$pw:$pw") . "@$addr:$port" . ($q ? '?' . http_build_query($q) : '') . "#$name";
        case 'naive':
            if (!(int)($ps['tls'] ?? 0)) return '';
            $scheme = ($ps['network'] ?? '') === 'quic' ? 'naive+quic' : 'naive+https';
            $q = array_filter(['sni' => pxGet($ps, 'tls_settings.server_name'), 'insecure' => pxGet($ps, 'tls_settings.allow_insecure') ? '1' : null]);
            return "$scheme://" . rawurlencode($pw) . ':' . rawurlencode($pw) . "@$addr:$port" . ($q ? '?' . http_build_query($q) : '') . "#$name";
    }
    return '';
}

/** Proxy cho Clash Meta / mihomo — chuyển từ App\Protocols\ClashMeta (Xboard) */
function pxClash(array $n): ?array {
    $ps = pxSniSpread($n['protocol_settings'], (string)($n['password'] ?? '')); $pw = $n['password'];
    $b = ['name' => $n['name'], 'server' => $n['host'], 'port' => $n['port']];
    $net = function (array &$a) use ($ps) {
        $ns = $ps['network_settings'] ?? [];
        switch ($ps['network'] ?? 'tcp') {
            case 'ws': $a['network'] = 'ws'; $o = []; if ($p = pxGet($ns, 'path')) $o['path'] = $p; if ($h = pxGet($ns, 'headers.Host')) $o['headers'] = ['Host' => $h]; if ($o) $a['ws-opts'] = $o; break;
            case 'grpc': $a['network'] = 'grpc'; if ($s = pxGet($ns, 'serviceName')) $a['grpc-opts'] = ['grpc-service-name' => $s]; break;
            case 'h2': $a['network'] = 'h2'; $o = []; if ($p = pxGet($ns, 'path')) $o['path'] = $p; if ($h = pxGet($ns, 'host')) $o['host'] = (array)$h; $a['h2-opts'] = (object)$o; break;
            case 'httpupgrade': $a['network'] = 'ws'; $o = ['v2ray-http-upgrade' => true]; if ($p = pxGet($ns, 'path')) $o['path'] = $p; if ($h = pxGet($ns, 'host')) $o['headers'] = ['Host' => $h]; $a['ws-opts'] = $o; break;
            case 'xhttp': $a['network'] = 'xhttp'; $o = array_filter(['path' => pxGet($ns, 'path'), 'host' => pxGet($ns, 'host'), 'mode' => pxGet($ns, 'mode')]); if ($o) $a['xhttp-opts'] = $o; break;
            default: $a['network'] = 'tcp';
                if (pxGet($ns, 'header.type', 'none') === 'http') { $a['network'] = 'http'; $a['http-opts'] = array_filter(['headers' => pxGet($ns, 'header.request.headers'), 'path' => pxGet($ns, 'header.request.path', ['/'])]); }
        }
    };
    $fp = pxFp($ps);
    $mux = function (array &$a) use ($ps) { if (pxGet($ps, 'multiplex.enabled')) $a['smux'] = array_filter(['enabled' => true, 'protocol' => pxGet($ps, 'multiplex.protocol', 'h2mux'), 'max-connections' => pxGet($ps, 'multiplex.max_connections'), 'padding' => (bool)pxGet($ps, 'multiplex.padding')], fn($v) => $v !== null); };
    switch ($n['type']) {
        case 'shadowsocks':
            $a = $b + ['type' => 'ss', 'cipher' => $ps['cipher'], 'password' => $pw, 'udp' => true];
            if ($ps['plugin'] && $ps['plugin_opts']) {
                $o = []; foreach (array_filter(explode(';', (string)$ps['plugin_opts'])) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, true); $o[trim((string)$k)] = is_string($v) ? trim($v) : $v; }
                if (in_array($ps['plugin'], ['obfs', 'obfs-local'], true)) { $a['plugin'] = 'obfs'; $a['plugin-opts'] = array_filter(['mode' => $o['obfs'] ?? ($o['mode'] ?? 'http'), 'host' => $o['obfs-host'] ?? ($o['host'] ?? 'www.bing.com')]); }
                else { $a['plugin'] = $ps['plugin']; $a['plugin-opts'] = $o; }
            }
            return $a;
        case 'vmess':
            $a = $b + ['type' => 'vmess', 'uuid' => $pw, 'alterId' => 0, 'cipher' => 'auto', 'udp' => true];
            if ((int)$ps['tls']) { $a['tls'] = true; $a['skip-cert-verify'] = (bool)pxGet($ps, 'tls_settings.allow_insecure'); if ($s = pxGet($ps, 'tls_settings.server_name')) $a['servername'] = $s; }
            if ($fp) $a['client-fingerprint'] = $fp; $mux($a); $net($a); return $a;
        case 'vless':
            $a = $b + ['type' => 'vless', 'uuid' => $pw, 'udp' => true, 'packet-encoding' => 'xudp', 'tls' => false, 'encryption' => pxGet($ps, 'encryption.enabled') ? (pxGet($ps, 'encryption.encryption') ?: 'none') : 'none'];
            if ($f = pxFlow($ps)) $a['flow'] = $f;   // Vision bắt buộc UDP qua XUDP (packet-encoding=xudp) — thiếu thì Mihomo gửi UoT thường, node từ chối → mất UDP
            if ((int)$ps['tls'] === 1) { $a['tls'] = true; $a['skip-cert-verify'] = (bool)pxGet($ps, 'tls_settings.allow_insecure'); if ($s = pxGet($ps, 'tls_settings.server_name')) $a['servername'] = $s; }
            if ((int)$ps['tls'] === 2) { $a['tls'] = true; $a['servername'] = pxGet($ps, 'reality_settings.server_name'); $a['reality-opts'] = ['public-key' => pxGet($ps, 'reality_settings.public_key'), 'short-id' => (string)pxGet($ps, 'reality_settings.short_id', '')]; }
            if ((int)$ps['tls'] && $fp) $a['client-fingerprint'] = $fp; $net($a); $mux($a); return $a;
        case 'trojan':
            $a = $b + ['type' => 'trojan', 'password' => $pw, 'udp' => true];
            if ((int)$ps['tls'] === 2) { $a['sni'] = pxGet($ps, 'reality_settings.server_name'); $a['reality-opts'] = ['public-key' => pxGet($ps, 'reality_settings.public_key'), 'short-id' => (string)pxGet($ps, 'reality_settings.short_id', '')]; }
            else { $a['skip-cert-verify'] = (bool)pxGet($ps, 'tls_settings.allow_insecure'); if ($s = pxGet($ps, 'tls_settings.server_name')) $a['sni'] = $s; }
            if ($fp) $a['client-fingerprint'] = $fp; $mux($a); $net($a); return $a;
        case 'hysteria':
            $a = $b + ['sni' => pxGet($ps, 'tls.server_name'), 'skip-cert-verify' => (bool)pxGet($ps, 'tls.allow_insecure')];
            if ($x = pxGet($ps, 'bandwidth.up')) $a['up'] = $x; if ($x = pxGet($ps, 'bandwidth.down')) $a['down'] = $x;
            if (isset($n['ports'])) $a['ports'] = $n['ports']; if ($h = pxGet($ps, 'hop_interval')) $a['hop-interval'] = (int)$h;
            if ((int)$ps['version'] === 1) { $a['type'] = 'hysteria'; $a['auth-str'] = $pw; $a['protocol'] = 'udp'; if (pxGet($ps, 'obfs.open')) $a['obfs'] = pxGet($ps, 'obfs.password'); }
            else { $a['type'] = 'hysteria2'; $a['password'] = $pw; if (pxGet($ps, 'obfs.open')) { $a['obfs'] = pxGet($ps, 'obfs.type', 'salamander'); $a['obfs-password'] = pxGet($ps, 'obfs.password'); } }
            return array_filter($a, fn($v) => $v !== null);
        case 'tuic':
            $a = $b + ['type' => 'tuic', 'udp' => true, 'skip-cert-verify' => (bool)pxGet($ps, 'tls.allow_insecure'), 'congestion-controller' => $ps['congestion_control'] ?: 'cubic', 'udp-relay-mode' => $ps['udp_relay_mode'] ?: 'native'];
            if ((int)$ps['version'] === 4) $a['token'] = $pw; else { $a['uuid'] = $pw; $a['password'] = $pw; }
            if ($s = pxGet($ps, 'tls.server_name')) $a['sni'] = $s; if ($ps['alpn']) $a['alpn'] = (array)$ps['alpn'];
            return $a;
        case 'anytls':
            $a = $b + ['type' => 'anytls', 'password' => $pw, 'udp' => true, 'skip-cert-verify' => (bool)pxGet($ps, 'tls.allow_insecure')]; if ($s = pxGet($ps, 'tls.server_name')) $a['sni'] = $s; return $a;
        case 'socks': case 'mixed': return $b + ['type' => 'socks5', 'username' => $pw, 'password' => $pw, 'udp' => true];
        case 'http': $a = $b + ['type' => 'http', 'username' => $pw, 'password' => $pw]; if ((int)($ps['tls'] ?? 0)) { $a['tls'] = true; if ($s = pxGet($ps, 'tls_settings.server_name')) $a['sni'] = $s; } return $a;
        case 'mieru':
            $a = $b + ['type' => 'mieru', 'username' => $pw, 'password' => $pw, 'transport' => strtoupper((string)($ps['transport'] ?? 'TCP'))];
            if (isset($n['ports'])) $a['port-range'] = $n['ports'];
            return $a;
        case 'snell':
            $ver = max(2, (int)($ps['version'] ?? 3));
            return $b + ['type' => 'snell', 'psk' => $pw, 'version' => $ver] + ($ver >= 3 ? ['udp' => true] : []);
    }
    return null;
}

/** Outbound cho sing-box — chuyển từ App\Protocols\SingBox (Xboard) */
function pxSingbox(array $n): ?array {
    $ps = pxSniSpread($n['protocol_settings'], (string)($n['password'] ?? '')); $pw = $n['password'];
    $b = ['tag' => $n['name'], 'server' => $n['host'], 'server_port' => $n['port']];
    $fp = pxFp($ps);
    $tls = function (?string $sni, bool $insecure = false, ?array $reality = null) use ($fp) {
        $t = ['enabled' => true, 'insecure' => $insecure]; if ($sni) $t['server_name'] = $sni;
        if ($fp) $t['utls'] = ['enabled' => true, 'fingerprint' => $fp];
        if ($reality) { $t['reality'] = ['enabled' => true, 'public_key' => (string)($reality['public_key'] ?? ''), 'short_id' => (string)($reality['short_id'] ?? '')]; $t['utls'] = ['enabled' => true, 'fingerprint' => $fp ?: 'chrome']; }
        return $t;
    };
    $tr = function () use ($ps, $n) {
        $ns = $ps['network_settings'] ?? [];
        return match ($ps['network'] ?? 'tcp') {
            'ws' => array_filter(['type' => 'ws', 'path' => pxGet($ns, 'path'), 'headers' => ($h = pxGet($ns, 'headers.Host')) ? ['Host' => $h] : null]),
            'grpc' => array_filter(['type' => 'grpc', 'service_name' => pxGet($ns, 'serviceName')]),
            'h2' => array_filter(['type' => 'http', 'path' => pxGet($ns, 'path'), 'host' => ($h = pxGet($ns, 'host')) ? (array)$h : null]),
            'httpupgrade' => array_filter(['type' => 'httpupgrade', 'path' => pxGet($ns, 'path'), 'host' => pxGet($ns, 'host', $n['host'])]),
            'tcp' => pxGet($ns, 'header.type', 'none') === 'http' ? array_filter(['type' => 'http', 'path' => ($p = pxGet($ns, 'header.request.path')) ? (is_array($p) ? $p[0] : $p) : null]) : null,
            default => null,
        };
    };
    switch ($n['type']) {
        case 'vless':
            if (pxHasVlessEnc($ps)) return null;   // sing-box chưa hỗ trợ mã hoá VLESS (mlkem768x25519plus)
            $a = $b + ['type' => 'vless', 'uuid' => $pw, 'packet_encoding' => 'xudp']; if ($f = pxFlow($ps)) $a['flow'] = $f;
            if ((int)$ps['tls'] === 1) $a['tls'] = $tls(pxGet($ps, 'tls_settings.server_name'), (bool)pxGet($ps, 'tls_settings.allow_insecure'));
            if ((int)$ps['tls'] === 2) $a['tls'] = $tls(pxGet($ps, 'reality_settings.server_name'), false, $ps['reality_settings']);
            if ($t = $tr()) $a['transport'] = $t; if (($ps['network'] ?? '') === 'xhttp') return null;   // sing-box chưa có xhttp
            return $a;
        case 'vmess':
            $a = $b + ['type' => 'vmess', 'uuid' => $pw, 'security' => 'auto', 'alter_id' => 0];
            if ((int)$ps['tls']) $a['tls'] = $tls(pxGet($ps, 'tls_settings.server_name'), (bool)pxGet($ps, 'tls_settings.allow_insecure'));
            if ($t = $tr()) $a['transport'] = $t; if (($ps['network'] ?? '') === 'xhttp') return null; return $a;
        case 'trojan':
            $a = $b + ['type' => 'trojan', 'password' => $pw];
            $a['tls'] = (int)$ps['tls'] === 2 ? $tls(pxGet($ps, 'reality_settings.server_name'), false, $ps['reality_settings']) : $tls(pxGet($ps, 'tls_settings.server_name'), (bool)pxGet($ps, 'tls_settings.allow_insecure'));
            if ($t = $tr()) $a['transport'] = $t; if (($ps['network'] ?? '') === 'xhttp') return null; return $a;
        case 'shadowsocks':
            $a = $b + ['type' => 'shadowsocks', 'method' => $ps['cipher'], 'password' => $pw];
            if ($ps['plugin'] && $ps['plugin_opts']) { $a['plugin'] = $ps['plugin'] === 'obfs' ? 'obfs-local' : $ps['plugin']; $a['plugin_opts'] = $ps['plugin_opts']; }
            return $a;
        case 'hysteria':
            $t = $tls(pxGet($ps, 'tls.server_name'), (bool)pxGet($ps, 'tls.allow_insecure')); unset($t['utls']);
            if ((int)$ps['version'] === 2) {
                $a = $b + ['type' => 'hysteria2', 'password' => $pw, 'tls' => $t];
                if ($x = pxGet($ps, 'bandwidth.up')) $a['up_mbps'] = (int)$x; if ($x = pxGet($ps, 'bandwidth.down')) $a['down_mbps'] = (int)$x;
                if (pxGet($ps, 'obfs.open')) $a['obfs'] = ['type' => pxGet($ps, 'obfs.type', 'salamander'), 'password' => (string)pxGet($ps, 'obfs.password', '')];
                if (isset($n['ports'])) { $a['server_ports'] = [str_replace('-', ':', $n['ports'])]; unset($a['server_port']); if ($h = pxGet($ps, 'hop_interval')) $a['hop_interval'] = ((int)$h) . 's'; }
                return $a;
            }
            $a = $b + ['type' => 'hysteria', 'auth_str' => $pw, 'up_mbps' => (int)pxGet($ps, 'bandwidth.up', 100), 'down_mbps' => (int)pxGet($ps, 'bandwidth.down', 100), 'tls' => $t];
            if (pxGet($ps, 'obfs.open')) $a['obfs'] = (string)pxGet($ps, 'obfs.password', '');
            return $a;
        case 'tuic':
            $t = $tls(pxGet($ps, 'tls.server_name'), (bool)pxGet($ps, 'tls.allow_insecure')); unset($t['utls']); $t['alpn'] = (array)($ps['alpn'] ?: ['h3']);
            return $b + ['type' => 'tuic', 'uuid' => $pw, 'password' => $pw, 'congestion_control' => $ps['congestion_control'] ?: 'cubic', 'udp_relay_mode' => $ps['udp_relay_mode'] ?: 'native', 'tls' => $t];
        case 'anytls':
            $t = $tls(pxGet($ps, 'tls.server_name'), (bool)pxGet($ps, 'tls.allow_insecure')); return $b + ['type' => 'anytls', 'password' => $pw, 'tls' => $t];
        case 'socks': case 'mixed': return $b + ['type' => 'socks', 'version' => '5', 'username' => $pw, 'password' => $pw];
        case 'http': $a = $b + ['type' => 'http', 'username' => $pw, 'password' => $pw]; if ((int)($ps['tls'] ?? 0)) $a['tls'] = $tls(pxGet($ps, 'tls_settings.server_name')); return $a;
        case 'naive':
            if (!(int)($ps['tls'] ?? 0)) return null;
            $t = $tls(pxGet($ps, 'tls_settings.server_name'), (bool)pxGet($ps, 'tls_settings.allow_insecure')); unset($t['utls']);
            return $b + ['type' => 'naive', 'username' => $pw, 'password' => $pw] + (($ps['network'] ?? '') === 'quic' ? ['quic' => true] : []) + ['tls' => $t];
    }
    return null;
}

/** YAML tối giản cho Clash (đủ cho mảng/đối tượng lồng nhau, chuỗi luôn đặt trong nháy) */
function pxYaml($v, int $ind = 0): string {
    $pad = str_repeat('  ', $ind); $out = '';
    $scalar = function ($x) { if (is_bool($x)) return $x ? 'true' : 'false'; if (is_int($x) || is_float($x)) return (string)$x; if ($x === null) return 'null'; return json_encode((string)$x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); };
    if (is_object($v)) $v = (array)$v;
    if (is_array($v) && array_is_list($v)) {
        if (!$v) return " []\n";
        foreach ($v as $x) {
            if (is_object($x)) $x = (array)$x;
            if (is_array($x) && $x && !array_is_list($x)) {
                $first = true;
                foreach ($x as $k => $y) {
                    if (is_object($y)) $y = (array)$y;
                    $pre = $first ? "$pad- " : "$pad  "; $first = false;
                    $out .= is_array($y) ? $pre . $k . ':' . ($y ? "\n" . pxYaml($y, $ind + 2) : ($y === [] ? " {}\n" : "\n")) : $pre . $k . ': ' . $scalar($y) . "\n";
                }
            } else $out .= "$pad- " . (is_array($x) ? json_encode($x, JSON_UNESCAPED_UNICODE) : $scalar($x)) . "\n";
        }
        return $out;
    }
    foreach ((array)$v as $k => $y) {
        if (is_object($y)) $y = (array)$y;
        $out .= is_array($y) ? "$pad$k:" . ($y ? "\n" . pxYaml($y, $ind + 1) : " {}\n") : "$pad$k: " . $scalar($y) . "\n";
    }
    return $out;
}

/** Tên hồ sơ trong app: px_sub_title → tên cổng khách (pt_title) → Levals */
function pxSubName(): string { return (string)setting('px_sub_title', '') ?: ((string)setting('pt_title', '') ?: (string)(config('app.name') ?: 'Levals VPN')); }   // 2.6.0: tên mặc định theo APP_NAME (.env)
/* 1.9.10 · Link đăng ký theo đúng luồng Xboard (Helper::getSubscribeUrl + route client.subscribe):
 *  - px_sub_path (Xboard subscribe_path): đường dẫn ngắn → <tên miền>/<path>/<token>; để trống = kiểu cũ /api/v1/client/subscribe?token=<token>
 *    (đường dẫn này và /s/<token> luôn còn chạy, như route client.subscribe.legacy của Xboard)
 *  - px_sub_url (Xboard subscribe_url): một hoặc nhiều tên miền, ngăn bởi dấu phẩy → mỗi lần lấy link chọn ngẫu nhiên một;
 *    hỗ trợ mẫu [số-số] và [uuid] trong tên miền (Helper::replaceByPattern), vd https://s[1-9].example.com */
function pxSubPath(): string { $p = strtolower(trim((string)setting('px_sub_path', ''), '/ ')); return preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', $p) ? $p : ''; }
function pxSubUrls(): array { return array_values(array_filter(array_map(fn($x) => rtrim(trim($x), '/'), explode(',', (string)setting('px_sub_url', ''))))); }
function pxSubPattern(string $s): string {
    $s = preg_replace_callback('/\[(\d+)-(\d+)\]/', function ($m) { [$a, $b] = [(int)$m[1], (int)$m[2]]; if ($a > $b) [$a, $b] = [$b, $a]; return (string)random_int($a, $b); }, $s);
    return preg_replace_callback('/\[uuid\]/', fn() => bin2hex(random_bytes(16)), $s);
}
function pxSubUrl(string $token, ?string $base = null): string {
    $base ??= pxSubBase(true);
    $p = pxSubPath();
    return rtrim($base, '/') . ($p !== '' ? '/' . $p . '/' . $token : '/api/v1/client/subscribe?token=' . $token);
}
/** tên miền link sub: $random = chọn ngẫu nhiên trong danh sách (như Xboard), không thì lấy tên miền đầu */
function pxSubBase(bool $random = false): string {
    $list = pxSubUrls();
    if ($list) { $b = $random ? $list[array_rand($list)] : $list[0]; return rtrim(pxSubPattern($b), '/'); }
    return rtrim(vpnSafeOrigin(), '/');
}
/** 11.14.1: địa chỉ panel cho node (apiHost) — tách được khỏi tên miền web; trống = tên miền đang mở */
function pxPanelUrl(): string {
    $b = rtrim(trim((string)setting('px_panel_url', '')), '/'); if ($b !== '') return $b;
    return rtrim(vpnSafeOrigin(), '/');
}
function pxUserRow(array $r): array {
    foreach (['id', 'group_id', 'transfer_enable', 'u', 'd', 'speed_limit', 'device_limit', 'tcp_limit', 'reset_day', 'enabled', 'addon', 'reset_month'] as $k) if (array_key_exists($k, $r)) $r[$k] = $r[$k] === null ? null : (int)$r[$k];
    $r['tcp_limit'] = (int)($r['tcp_limit'] ?? 0);
    $r['adblock'] = !empty($r['adblock']);   // 2.49: AdShield
    $r['enabled'] = (bool)$r['enabled'];
    return $r;
}
/* ===== 2.57 · SNI / Host riêng của khách (khách dùng gói ưu đãi của nhà mạng / CDN riêng) ===== */
/** Bật tính năng? (Quản lý node → Cài đặt) */
function pxCustomSniOn(): bool { return setting('px_custom_sni', '0') === '1'; }
/** Tên miền gợi ý admin đặt sẵn (tối đa 30) */
function pxCustomSniHosts(): array {
    $o = [];   // tên miền gợi ý; tên miền trong pool SNI của node REALITY thêm ở pxCustomSniRealityHosts()
    foreach (preg_split('/[\s,]+/', strtolower((string)setting('px_custom_sni_hosts', ''))) as $h) if (pxCustomSniValid($h) && !in_array($h, $o, true)) $o[] = $h;
    return array_slice($o, 0, 30);
}
function pxCustomSniValid(string $h): bool {
    return strlen($h) <= 253 && (bool)preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $h);
}
/** Tên miền khách dùng được cho node REALITY (gộp pool SNI của các node REALITY đang hiện) */
function pxCustomSniRealityHosts(): array {
    $o = [];
    foreach (pxNodes() as $n) if (!empty($n['show']) && empty($n['disabled']) && pxCustomSniKind($n) === 'reality') foreach (pxRealityNames((array)$n['protocol_settings']) as $h) if (!in_array($h, $o, true)) $o[] = $h;
    return array_slice($o, 0, 40);
}
/** Cấu hình của khách: ['sni' => '', 'mode' => add|replace, 'part' => both|sni|host] */
function pxCustomSniOf(int $pxUserId): array {
    $def = ['sni' => '', 'mode' => 'add', 'part' => 'both'];
    if (!function_exists('insCol') || !insCol('px_users', 'custom_sni')) return $def;
    $s = db()->prepare('SELECT custom_sni, custom_sni_mode, custom_sni_part FROM px_users WHERE id = ?'); $s->execute([$pxUserId]); $r = $s->fetch();
    if (!$r) return $def;
    return ['sni' => (string)($r['custom_sni'] ?? ''), 'mode' => ($r['custom_sni_mode'] ?? '') === 'replace' ? 'replace' : 'add',
        'part' => in_array($r['custom_sni_part'] ?? '', ['sni', 'host'], true) ? $r['custom_sni_part'] : 'both'];
}
/** Node dùng được SNI riêng? REALITY: chỉ khi tên miền nằm trong danh sách SNI (server_name / pool) của node — node chỉ nhận
 *  SNI đã khai báo và tự nối dest tới đúng tên miền đó (levals-node SNI Pool). Node không TLS chỉ đổi được Host */
function pxCustomSniKind(array $sv): ?string {
    $t = (string)($sv['type'] ?? ''); $ps = (array)($sv['protocol_settings'] ?? []);
    if (in_array($t, ['vmess', 'vless', 'trojan'], true)) {
        $tls = (int)($ps['tls'] ?? ($t === 'trojan' ? 1 : 0));
        if ($tls === 2) return 'reality';
        return $tls === 1 || $t === 'trojan' ? 'tls_settings' : 'plain';
    }
    if (in_array($t, ['hysteria', 'tuic', 'anytls'], true)) {
        if ($t === 'anytls' && (int)($ps['tls_mode'] ?? 1) === 2) return 'reality';
        return 'tls';
    }
    return null;
}
/** Danh sách SNI node REALITY chấp nhận (chữ thường) */
function pxRealityNames(array $ps): array {
    $r = (array)($ps['reality_settings'] ?? []);
    $o = array_merge([(string)($r['server_name'] ?? '')], array_map('strval', (array)($r['server_name_pool'] ?? [])));
    return array_values(array_unique(array_filter(array_map(fn($x) => strtolower(trim($x)), $o), 'strlen')));
}
/** Áp SNI / Host riêng vào danh sách node của khách: thêm bản sao (mặc định) hoặc thay luôn */
function pxCustomSniApply(array $servers, array $u): array {
    if (!$servers || !pxCustomSniOn()) return $servers;
    $c = pxCustomSniOf((int)$u['id']); $sni = $c['sni'];
    if ($sni === '' || !pxCustomSniValid($sni)) return $servers;
    $only = setting('px_custom_sni_only', '0') === '1';
    if ($only && !in_array($sni, pxCustomSniHosts(), true) && !in_array($sni, pxCustomSniRealityHosts(), true)) return $servers;   // admin chỉ cho dùng tên miền trong danh sách
    $setSni = $c['part'] !== 'host'; $setHost = $c['part'] !== 'sni';
    $out = [];
    foreach ($servers as $sv) {
        $kind = pxCustomSniKind($sv);
        if ($kind === 'reality') {   // REALITY: chỉ đổi SNI khi node đã khai báo tên miền này trong pool; không cần bỏ qua chứng chỉ
            $ps = (array)($sv['protocol_settings'] ?? []);
            if (!$setSni || !in_array($sni, pxRealityNames($ps), true) || strtolower((string)($ps['reality_settings']['server_name'] ?? '')) === $sni) { $out[] = $sv; continue; }
            $x = $sv; $ps['reality_settings']['server_name'] = $sni; $x['protocol_settings'] = $ps;
            if ($c['mode'] === 'replace') { $out[] = $x; continue; }
            $out[] = $sv; $x['name'] = (string)$sv['name'] . ' · ' . $sni; $out[] = $x;
            continue;
        }
        if ($kind === null || ($kind === 'plain' && !$setHost)) { $out[] = $sv; continue; }
        $x = $sv; $ps = (array)($x['protocol_settings'] ?? []);
        if ($setSni && $kind !== 'plain') {
            $ps[$kind] = (array)($ps[$kind] ?? []);
            $ps[$kind]['server_name'] = $sni;
            $ps[$kind]['allow_insecure'] = true;   // chứng chỉ máy chủ không khớp tên miền mới
            if (in_array($x['type'], ['hysteria', 'tuic', 'trojan'], true)) $x['server_name'] = $sni;
        }
        if ($setHost && in_array($x['type'], ['vmess', 'vless', 'trojan'], true)) {
            $net = (string)($ps['network'] ?? 'tcp'); $ns = (array)($ps['network_settings'] ?? []);
            if ($net === 'ws') $ns['headers'] = array_merge((array)($ns['headers'] ?? []), ['Host' => $sni]);
            elseif (in_array($net, ['httpupgrade', 'xhttp', 'h2', 'http'], true)) $ns['host'] = $net === 'h2' || $net === 'http' ? [$sni] : $sni;
            elseif ($net === 'tcp' && (($ns['header']['type'] ?? '') === 'http')) $ns['header']['request']['headers']['Host'] = [$sni];
            $ps['network_settings'] = $ns;
        }
        $x['protocol_settings'] = $ps;
        if ($c['mode'] === 'replace') { $out[] = $x; continue; }
        $out[] = $sv;
        $x['name'] = (string)$sv['name'] . ' · ' . $sni;
        $out[] = $x;
    }
    return $out;
}

function pxUserByToken(string $t): ?array { if (!preg_match('/^[a-f0-9]{32}$/D', $t)) return null; $s = db()->prepare('SELECT * FROM px_users WHERE token = ?'); $s->execute([$t]); $r = $s->fetch(); return $r ? pxUserRow($r) : null; }

/** /api/v1/client/subscribe?token=… (hoặc /s/{token} cũ): tự chọn định dạng theo app (hoặc ?flag=clash|singbox|base64) */
/** 11.37 · Kiểm tra mẫu cấu hình trước khi lưu (JSON sing-box, YAML Clash/Stash, mục [Proxy] của Surge/Surfboard) */
function pxTplValidate(string $n, string $v): void {
    if ($n === 'singbox' && (!is_array($j = json_decode($v, true)) || !isset($j['outbounds']) || !is_array($j['outbounds']))) fail('Mẫu sing-box phải là JSON hợp lệ và có "outbounds": [ … ].');
    if (in_array($n, ['surge', 'surfboard'], true) && !preg_match('/^\[Proxy\]/m', $v)) fail('Mẫu ' . $n . ' cần có mục [Proxy].');
    if (in_array($n, ['clash', 'clashmeta', 'stash'], true)) { try { $y = \Symfony\Component\Yaml\Yaml::parse($v); if (!is_array($y)) throw new \RuntimeException('rỗng');
        foreach (['proxies', 'proxy-groups', 'rules'] as $kk) if (!array_key_exists($kk, $y)) throw new \RuntimeException("thiếu khoá \"$kk:\" (để trống cũng được: $kk: [])"); } catch (\Throwable $e) { fail('Mẫu ' . $n . ' phải là YAML hợp lệ: ' . mb_substr($e->getMessage(), 0, 160)); } }
            
}
function pxSubscribe(string $token): never {
    $u = pxUserByToken($token);
    if (!$u) {   // 11.19: trình duyệt → trang lỗi trung tính; app proxy → chữ thường như cũ
        if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html')) throw new \App\Core\ApiResponse(\App\Http\Middleware\ServiceHostGuard::page(404));
        throw new \App\Core\ApiResponse(new \Illuminate\Http\Response('Not found', 404, ['Content-Type' => 'text/plain']));
    }
    // 11.46: IP khách đã chặn không tải được link; ghi app / IP để khách biết thiết bị nào đang dùng link
    if (pxIpBlocked((int)$u['id'], clientIp())) throw new \App\Core\ApiResponse(new \Illuminate\Http\Response('Forbidden', 403, ['Content-Type' => 'text/plain']));
    pxSubLog($u);
    throw new \App\Core\ApiResponse(pxSubBuild($u));
}
/** 11.37 · Dựng nội dung đăng ký cho 1 khách (dùng chung cho link thật và "Xem trước" trong trình sửa mẫu) — đọc User-Agent / ?flag / ?types / ?filter từ yêu cầu hiện tại */
function pxSubBuild(array $u): \Symfony\Component\HttpFoundation\Response {
    $expired = $u['expired_at'] && strtotime($u['expired_at'] . ' UTC') <= time();
    $over = $u['transfer_enable'] > 0 && $u['u'] + $u['d'] >= $u['transfer_enable'];
    $susp = function_exists('secSuspendedPx') && secSuspendedPx((int)$u['id']);   // 2.37: tạm ngưng → không phát node
    $servers = (!$u['enabled'] || $expired || $over || $susp) ? [] : pxSmartOrder(pxUserServers($u), $u);
    // Flow Vision hợp lệ với VLESS trên tcp có TLS/Reality, hoặc bên trong mã hoá VLESS (mlkem768x25519plus) trên tcp/ws/httpupgrade/xhttp
    foreach ($servers as &$sv) {
        if (($sv['type'] ?? '') === 'vless') {
            $sv['protocol_settings']['flow'] = pxFlow($sv['protocol_settings']) ?: null;
        }
    }
    unset($sv);
    $servers = pxCustomSniApply($servers, $u);   // 2.57: SNI / Host riêng do khách tự đặt
    // 11.32: gắn emoji cờ trước tên node (Shadowrocket, Clash, sing-box… lấy cờ ở đầu tên làm biểu tượng) — tắt bằng px_flag_name = 0
    if ((string)setting('px_flag_name', '1') === '1') foreach ($servers as &$sv) { if (($f = pxFlag((string)($sv['country'] ?? ''))) !== '' && !pxHasFlag((string)$sv['name'])) $sv['name'] = $f . ' ' . $sv['name']; } unset($sv);
    $exp = $u['expired_at'] ? strtotime($u['expired_at'] . ' UTC') : 0;
    // Có node REALITY auto-rotate → hạ chu kỳ cập nhật để client tải lại SNI nguỵ trang mới sớm (hạn chế đứt sau khi xoay).
    $updH = '12';
    foreach ($servers as $sv) if (!empty(pxGet($sv, 'protocol_settings.reality_settings.auto_rotate'))) { $updH = '1'; break; }
    $h = ['Subscription-Userinfo' => "upload={$u['u']}; download={$u['d']}; total={$u['transfer_enable']}; expire=$exp", 'Profile-Update-Interval' => $updH,
        'Content-Disposition' => "attachment; filename*=UTF-8''" . rawurlencode(pxSubName()), 'Profile-Title' => 'base64:' . base64_encode(pxSubName()), 'Cache-Control' => 'no-store',
        'X-Robots-Tag' => 'noindex'];
    // 11.13.3: "node" thông tin ở đầu danh sách như Xboard (bật trong trang quản trị): trang web, hết hạn, lưu lượng còn lại
    // 11.13.4: không dùng được (hết hạn / hết lưu lượng / bị khoá) hoặc chưa có node → chỉ hiện node báo lỗi (node giả, không kết nối được)
    if (!$servers) $info = pxNoticeLines($u, $expired, $over);
    else $info = pxInfoLines($u, $expired, $over);
    if ($info) {
        // node giả Shadowsocks aes-128-gcm (app nào cũng đọc được → không bị lọc theo phiên bản như khi nhân bản node thật)
        $fake = array_map(function (string $name) {
            return ['type' => 'shadowsocks', 'name' => $name, 'host' => '127.0.0.1', 'port' => 1, 'password' => 'none', 'protocol_settings' => pxMerge(pxDefaults('shadowsocks'), ['cipher' => 'aes-128-gcm']), 'tags' => [], 'id' => 0, 'rate' => 1, '__info' => true];
        }, $info);
        $servers = array_merge($fake, $servers);
    }
    // 11.26: định dạng theo từng app y như Xboard (app/Xb: Clash, ClashMeta, Stash, Surge, Loon, QuantumultX, Shadowrocket, SingBox, Surfboard, SIP008, General)
    $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
    // cờ cũ do nút "Nhập" của cổng khách gắn (clash / singbox / base64): ưu tiên nhận app theo User-Agent (Stash, Clash Verge…), không rõ thì dùng Clash Meta / sing-box / base64
    $flag = strtolower((string)($_GET['flag'] ?? ''));
    $legacy = ['clash' => 'meta', 'meta' => 'meta', 'mihomo' => 'meta', 'singbox' => 'sing-box', 'sing-box' => 'sing-box', 'sb' => 'sing-box', 'base64' => 'general'];
    if (isset($legacy[$flag])) $flag = (\App\Xb\Subscriber::match(strtolower($ua)) !== null && $legacy[$flag] !== 'general') ? $ua : $legacy[$flag] . ' ' . $ua;
    $flag = $flag ?: $ua;
    $user = ['id' => $u['id'], 'uuid' => $u['uuid'], 'token' => $u['token'], 'u' => $u['u'], 'd' => $u['d'], 'transfer_enable' => $u['transfer_enable'], 'expired_at' => $exp ?: null,
        'speed_limit' => $u['speed_limit'], 'device_limit' => $u['device_limit'], 'email' => $u['name']];
    // Levals MixedPort™ (2.33): node mixed nhận cả SOCKS5 lẫn HTTP — gửi cho app dưới dạng SOCKS5 (hỗ trợ UDP)
    $servers = array_map(fn($s) => ($s['type'] ?? '') === 'mixed' ? ['type' => 'socks'] + $s : $s, $servers);
    // Levals SudokuMask™ (2.36): ?flag=xray → cấu hình Xray đầy đủ cho các node bật Sudoku FinalMask (v2rayN / Xray)
    if (strtolower((string)($_GET['flag'] ?? '')) === 'xray') return pxXraySudoku($u, array_values(array_filter($servers, fn($s) => !empty($s['protocol_settings']['sudoku_mask']['enabled']))), $h);
    // Mihomo / sing-box / Surge… chưa hỗ trợ Sudoku FinalMask → không đưa node có mask vào hồ sơ thường
    $servers = array_values(array_filter($servers, fn($s) => empty($s['protocol_settings']['sudoku_mask']['enabled'])));
    // Levals ShadowFront™: ShadowTLS trước VLESS / VMess / Trojan chỉ sing-box dùng được (outbound shadowtls + detour)
    if (\App\Xb\Subscriber::match(strtolower(\App\Xb\Subscriber::clientInfo($flag)['flag'])) !== \App\Xb\Protocols\SingBox::class)
        $servers = array_values(array_filter($servers, fn($s) => $s['type'] === 'shadowsocks' || empty($s['protocol_settings']['shadow_tls']['enabled'])));
    $servers = array_map(fn($s) => pxWgClientize($s, $u), $servers);
    $GLOBALS['__xb_uid'] = (int)$u['id'];   // 11.37: mẫu riêng của khách này (subscribe_template)
    $res = \App\Xb\Subscriber::handle($user, $servers, $flag, isset($_GET['types']) ? (string)$_GET['types'] : null, isset($_GET['filter']) ? (string)$_GET['filter'] : null, setting('px_proto_prefix', '0') === '1');
    // tên hồ sơ trong app, chu kỳ cập nhật… (Xboard để client tự đặt; mình gửi thêm nếu lớp định dạng chưa đặt)
    foreach ($h as $k => $v) if (!$res->headers->has($k)) $res->headers->set($k, $v);
    // mở bằng trình duyệt (Safari / Chrome…) → hiện thẳng nội dung thay vì bắt tải file
    $isApp = \App\Xb\Subscriber::match(strtolower($flag)) !== null || preg_match('/clash|mihomo|stash|verge|nyanpasu|sing-box|singbox|sfa|sfi|sfm|sft|shadowrocket|quantumult|surge|loon|v2ray|hiddify|nekobox|nekoray|karing|streisand|foxray|happ|v2box|passwall/i', $ua);
    if (!$isApp && preg_match('/mozilla|safari|chrome|firefox|edg\//i', $ua)) {
        $res->headers->set('Content-Disposition', 'inline'); $res->headers->set('Content-Type', 'text/plain; charset=utf-8'); $res->headers->set('X-Content-Type-Options', 'nosniff');
    }
    return $res;
}

function pxSiteName(): string {
    $site = trim((string)setting('px_info_site', ''));
    if ($site === '' && function_exists('ptOn') && ptOn()) $site = preg_replace('#^https?://#', '', ptBase());
    return $site !== '' ? $site : preg_replace('#^https?://#', '', pxSubBase());
}
/** Node báo lỗi khi link không có node dùng được */
function pxNoticeLines(array $u, bool $expired, bool $over): array {
    $site = pxSiteName();
    if (!$u['enabled']) return ['❗ Tài khoản đã bị khoá ❗', '❗ Liên hệ hỗ trợ: ' . $site . ' ❗'];
    if ($expired) return ['❗ Gói đã hết hạn ' . gmdate('d/m/Y', strtotime($u['expired_at'] . ' UTC') + 7 * 3600) . ' ❗', '❗ Không thể sử dụng ❗', '❗ Gia hạn tại: ' . $site . ' ❗'];
    if ($over) return ['❗ Đã dùng hết lưu lượng ❗', '❗ Không thể sử dụng ❗', '❗ Mua thêm tại: ' . $site . ' ❗'];
    return ['❗ Chưa có node nào được thêm ❗', '❗ Liên hệ hỗ trợ: ' . $site . ' ❗'];
}
/** Dòng thông tin hiện thành node giả (px_info_nodes = 1) */
function pxInfoLines(array $u, bool $expired, bool $over): array {
    if ((string)setting('px_info_nodes', '0') !== '1') return [];
    $out = ['🌐 ' . pxSiteName()];
    if ($u['expired_at']) { $t = strtotime($u['expired_at'] . ' UTC') + 7 * 3600; $out[] = ($expired ? '⛔ Đã hết hạn ' : '⏳ Hết hạn: ') . gmdate('d/m/Y', $t); }
    else $out[] = '⏳ Hạn dùng: vĩnh viễn';
    $gb = fn(int $b) => $b >= 1073741824 ? round($b / 1073741824, 2) . ' GB' : round($b / 1048576) . ' MB';
    if ($u['transfer_enable'] > 0) $out[] = ($over ? '⛔ Hết lưu lượng' : '📊 Còn lại: ' . $gb(max(0, $u['transfer_enable'] - $u['u'] - $u['d'])) . ' / ' . $gb($u['transfer_enable']));
    else $out[] = '📊 Lưu lượng: không giới hạn';
    if (!$u['enabled']) $out[] = '⛔ Tài khoản bị khoá';
    return $out;
}
/** 11.13: quy tắc thêm do admin nhập cho Clash ({proxy} = nhóm chọn node chính) */
function pxTplClashRules(string $group): array {
    $out = [];
    foreach (preg_split('/\r?\n/', (string)setting('px_tpl_clash', '')) as $l) {
        $l = trim($l); if ($l === '' || $l[0] === '#') continue;
        if (!preg_match('/^[A-Z][A-Z0-9-]+,/', $l) || str_starts_with($l, 'MATCH')) continue;
        $out[] = str_replace('{proxy}', $group, $l);
    }
    return array_slice($out, 0, 2000);
}
function pxTplJson(string $k): array { $j = json_decode((string)setting($k, ''), true); return is_array($j) && array_is_list($j) ? $j : []; }
/** Đặt lại lưu lượng: dùng = 0, bỏ phần dung lượng mua thêm (chỉ có hạn tới lần đặt lại) */
/** Đặt lại lưu lượng + ghi nhật ký (TrafficResetLog của Xboard). kind: auto | manual | plan | purchase */
function pxResetLog(int $id, string $kind, ?string $by = null): void {
    try {
        $r = db()->prepare('SELECT u, d, transfer_enable FROM px_users WHERE id = ?'); $r->execute([$id]); $row = $r->fetch();
        if ($row && ((int)$row['u'] + (int)$row['d']) > 0) db()->prepare('INSERT INTO px_reset_log (user_id, kind, u, d, total, by_who, created_at) VALUES (?,?,?,?,?,?,?)')->execute([$id, $kind, (int)$row['u'], (int)$row['d'], (int)$row['transfer_enable'], $by ?? (function_exists('adminActor') ? (adminActor() ?: null) : null), lnow()]);
    } catch (Throwable $e) { error_log('[vpn] reset log ' . $e->getMessage()); }
}
function pxResetTraffic(int $id, string $kind = 'auto', ?string $by = null): void {
    pxResetLog($id, $kind, $by);
    db()->prepare('UPDATE px_users SET u = 0, d = 0, transfer_enable = CASE WHEN transfer_enable > addon THEN transfer_enable - addon ELSE transfer_enable END, addon = 0, last_reset_at = ?, reset_count = reset_count + 1 WHERE id = ?')->execute([lnow(), $id]);
}
/** Mốc đặt lại của kỳ hiện tại (UTC 00:00): tháng này ngày $day, hoặc năm nay ngày $day tháng $month */
function pxResetMark(int $day, int $month): ?int {
    if ($day <= 0) return null; $day = min($day, 28);
    return gmmktime(0, 0, 0, $month > 0 ? $month : (int)gmdate('n'), $day, (int)gmdate('Y'));
}
/** Lần đặt lại kế tiếp (ISO) hoặc null */
function pxNextReset(array $u): ?string {
    $d0 = (int)($u['reset_day'] ?? 0); if ($d0 <= 0) return null;
    $rm = (int)($u['reset_month'] ?? 0); $mark = pxResetMark($d0, $rm);
    $last = $u['last_reset_at'] ? strtotime($u['last_reset_at'] . ' UTC') : 0;
    $c = (new DateTimeImmutable('@' . $mark))->setTimezone(new DateTimeZone('UTC'));
    if ($mark <= time() && $last >= $mark) $c = $c->modify($rm > 0 ? '+1 year' : '+1 month');   // kỳ này đã đặt lại
    return $c->format('Y-m-d\TH:i:s\Z');
}
/** Đặt lại lưu lượng hằng tháng theo reset_day (gọi mỗi giờ từ tickJobs) */
/** Khoá ECH (draft-ietf-tls-esni-18, KEM X25519) — chép từ Xboard ManageController::generateEchKey */
function pxEchKeys(string $publicName): array {
    $priv = random_bytes(32); $pubKey = sodium_crypto_scalarmult_base($priv); $cid = random_int(0, 255);
    $c = pack('C', $cid) . pack('n', 0x0020) . pack('n', 32) . $pubKey . pack('n', 8) . pack('nn', 0x0001, 0x0001) . pack('nn', 0x0001, 0x0003)
        . pack('C', 0) . pack('C', strlen($publicName)) . $publicName . pack('n', 0);
    $cfg = pack('n', 0xfe0d) . pack('n', strlen($c)) . $c;
    $list = pack('n', strlen($cfg)) . $cfg;
    $keys = pack('n', 32) . $priv . pack('n', strlen($cfg)) . $cfg;
    return ['key' => "-----BEGIN ECH KEYS-----\n" . chunk_split(base64_encode($keys), 64, "\n") . "-----END ECH KEYS-----",
        'config' => "-----BEGIN ECH CONFIGS-----\n" . chunk_split(base64_encode($list), 64, "\n") . "-----END ECH CONFIGS-----", 'config_b64' => base64_encode($list), 'public_name' => $publicName];
}
/** 11.27: báo Telegram khi node mất kết nối > 30 phút (CheckServer của Xboard) và khi có lại — gọi mỗi 5 phút từ tickJobs */
function pxOfflineCheck(): array {
    $done = [];
    try {
        $last = (string)setting('px_off_check', '');
        if ($last !== '' && time() - (int)$last < 300) return [];
        setSetting('px_off_check', (string)time());
        if (!function_exists('ptAdminTg') || setting('px_off_alert', '1') !== '1') return [];
        foreach (db()->query('SELECT id, name, host, parent_id, last_check_at, offline_alert FROM px_nodes WHERE parent_id IS NULL')->fetchAll() as $n) {
            if (!$n['last_check_at'] || (function_exists('opsMaintSet') && isset(opsMaintSet()[(int)$n['id']]))) continue;   // 2.38: bảo trì → không báo
            $gone = time() - strtotime($n['last_check_at'] . ' UTC') > 1800;
            if ($gone && !(int)$n['offline_alert']) {
                ptAdminTg("🔴 Node mất kết nối\n————\nTên node: {$n['name']}\nĐịa chỉ: {$n['host']}\nLần cuối: " . gmdate('d/m H:i', strtotime($n['last_check_at'] . ' UTC') + 7 * 3600) . ' (giờ VN)');
                db()->prepare('UPDATE px_nodes SET offline_alert = 1 WHERE id = ?')->execute([$n['id']]); $done[] = 'px_offline:' . $n['id'];
            } elseif (!$gone && (int)$n['offline_alert']) {
                ptAdminTg("🟢 Node đã kết nối lại: {$n['name']} ({$n['host']})");
                db()->prepare('UPDATE px_nodes SET offline_alert = 0 WHERE id = ?')->execute([$n['id']]); $done[] = 'px_online:' . $n['id'];
            }
        }
    } catch (Throwable $e) { error_log('[vpn] pxOfflineCheck ' . $e->getMessage()); }
    return $done;
}
/** Levals PulseAlert™ (Levals tự phát triển): mỗi 2 phút đọc số liệu node đã báo (OutboundPulse, ProbeWatch,
 *  TrafficLedger) và báo Telegram cho quản trị viên khi:
 *   • một đường ra (outbound) đứt / phục hồi, hoặc độ trễ tăng vọt (> 3× mức nền và > 300 ms);
 *   • ProbeWatch khoá nhiều IP bất thường (≥ ngưỡng và tăng ≥ 20 IP so với lần đo trước);
 *   • node đẩy lưu lượng lỗi liên tiếp (≥ ngưỡng) / đã đẩy lại được.
 *  Chống spam: mỗi loại cảnh báo của mỗi node tối đa 1 lần / giờ; trạng thái lưu trong setting px_pulse_state. */
function pxPulseAlerts(): array {
    $done = [];
    try {
        if (setting('px_pulse_alert', '1') !== '1' || !function_exists('ptAdminTg')) return [];
        if (time() - (int)setting('px_pulse_check', '0') < 120) return [];
        setSetting('px_pulse_check', (string)time());
        $probeMin = max(5, (int)setting('px_pulse_probe_min', '50'));
        $failMin = max(2, (int)setting('px_pulse_fail_min', '3'));
        $st = json_decode((string)setting('px_pulse_state', '{}'), true) ?: [];
        $now = time();
        $msgs = [];
        $can = function (string $k) use (&$st, $now): bool {
            if ($now - (int)($st['cool'][$k] ?? 0) < 3600) return false;
            $st['cool'][$k] = $now; return true;
        };
        foreach (db()->query('SELECT id, name, host, metrics, last_check_at FROM px_nodes WHERE parent_id IS NULL AND disabled = 0')->fetchAll() as $n) {
            $id = (int)$n['id'];
            if (!$n['last_check_at'] || $now - strtotime($n['last_check_at'] . ' UTC') > 1800) continue;   // đã có cảnh báo mất kết nối riêng
            $m = json_decode((string)($n['metrics'] ?? ''), true) ?: [];
            $ns = $st['n'][$id] ?? [];
            $label = $n['name'] . ($n['host'] ? " ({$n['host']})" : '');

            // 1) OutboundPulse: đứt / phục hồi / trễ tăng vọt
            foreach ((array)($m['outbounds'] ?? []) as $tag => $o) {
                if (!is_array($o)) continue;
                $tag = (string)$tag; $healthy = !empty($o['healthy']); $rtt = isset($o['rtt_ms']) ? (int)$o['rtt_ms'] : null;
                $prev = $ns['ob'][$tag] ?? null;
                if ($prev !== null && $prev['h'] && !$healthy && $can("ob:$id:$tag:down")) $msgs[] = "🔴 Đường ra đứt\n————\nNode: {$label}\nOutbound: {$tag}";
                elseif ($prev !== null && !$prev['h'] && $healthy) $msgs[] = "🟢 Đường ra phục hồi: {$tag} — {$label}" . ($rtt ? " ({$rtt} ms)" : '');
                $base = (float)($prev['base'] ?? 0);
                if ($healthy && $rtt !== null && $base > 0 && $rtt > 300 && $rtt > 3 * $base && $can("ob:$id:$tag:rtt"))
                    $msgs[] = "🟠 Độ trễ đường ra tăng vọt\n————\nNode: {$label}\nOutbound: {$tag}\nHiện tại: {$rtt} ms (bình thường ~" . (int)$base . ' ms)';
                // mức nền chỉ học từ số đo bình thường — đợt trễ vọt không kéo mức nền lên
                $nb = $healthy && $rtt !== null && !($base > 0 && $rtt > 3 * $base) ? ($base > 0 ? $base * 0.8 + $rtt * 0.2 : (float)$rtt) : $base;
                $ns['ob'][$tag] = ['h' => $healthy, 'base' => round($nb, 1)];
            }

            // 2) ProbeWatch: số IP bị khoá tăng bất thường
            $bans = (int)($m['probe_bans'] ?? 0);
            $prevBans = (int)($ns['bans'] ?? 0);
            if ($bans >= $probeMin && $bans - $prevBans >= 20 && $can("probe:$id"))
                $msgs[] = "🛡 ProbeWatch khoá nhiều IP bất thường\n————\nNode: {$label}\nĐang khoá: {$bans} IP (+" . ($bans - $prevBans) . ' so với 2 phút trước)';
            $ns['bans'] = $bans;

            // 3) TrafficLedger: đẩy lưu lượng lỗi liên tiếp
            $tp = is_array($m['traffic_push'] ?? null) ? $m['traffic_push'] : null;
            if ($tp) {
                $streak = (int)$tp['fail_streak']; $pend = (int)$tp['pending_batches'];
                if ($streak >= $failMin && empty($ns['tpbad']) && $can("tp:$id")) {
                    $msgs[] = "⚠️ Node đẩy lưu lượng lỗi liên tiếp\n————\nNode: {$label}\nLỗi liên tiếp: {$streak} lần · Lô đang chờ: {$pend}\nLỗi gần nhất: " . mb_substr((string)$tp['last_error'], 0, 120)
                        . "\n(Lưu lượng KHÔNG mất — node giữ lô trên đĩa và gửi lại khi panel nhận được.)";
                    $ns['tpbad'] = 1;
                } elseif ($streak === 0 && !empty($ns['tpbad'])) {
                    $msgs[] = "🟢 Node đã đẩy lưu lượng lại bình thường: {$label}" . ($pend ? " (còn {$pend} lô đang gửi bù)" : '');
                    $ns['tpbad'] = 0;
                }
            }
            $st['n'][$id] = $ns;
        }
        // Levals TransitKit™: máy trung chuyển đã cài tự động nhưng ngừng báo sống > 15 phút / realm dừng → báo; có lại → báo phục hồi
        foreach (db()->query('SELECT id, name, host FROM px_nodes WHERE parent_id IS NOT NULL AND disabled = 0')->fetchAll() as $t) {
            $tid = (int)$t['id']; $seen = pxTransitSeen($tid);
            if (empty($seen['at'])) continue;   // chưa cài script → không theo dõi
            $bad = ($now - strtotime((string)$seen['at'])) > 900 || !in_array((string)($seen['state'] ?? 'active'), ['active', 'iptables'], true);
            $was = !empty($st['t'][$tid]);
            if ($bad && !$was && $can("transit:$tid")) { $msgs[] = "🔴 Máy trung chuyển có vấn đề\n————\nLối vào: {$t['name']} ({$t['host']})\nLần báo cuối: " . gmdate('d/m H:i', strtotime((string)$seen['at']) + 7 * 3600) . ' (giờ VN) · trạng thái: ' . ($seen['state'] ?? '?'); $st['t'][$tid] = 1; }
            elseif (!$bad && $was) { $msgs[] = "🟢 Máy trung chuyển chạy lại: {$t['name']} ({$t['host']})"; unset($st['t'][$tid]); }
        }
        foreach ((array)($st['cool'] ?? []) as $k => $t) if ($now - (int)$t > 86400) unset($st['cool'][$k]);
        setSetting('px_pulse_state', json_encode($st, JSON_UNESCAPED_UNICODE));
        foreach (array_slice($msgs, 0, 10) as $msg) { ptAdminTg($msg); $done[] = 'px_pulse'; }
        if (count($msgs) > 10) ptAdminTg('… và ' . (count($msgs) - 10) . ' cảnh báo khác — xem bảng điều khiển Proxy.');
    } catch (Throwable $e) { error_log('[vpn] pxPulseAlerts ' . $e->getMessage()); }
    return $done;
}
/** AntiFraud auto-action: định kỳ (30 phút) quét rủi ro, cảnh báo admin qua Telegram các tài khoản
 *  điểm ≥ ngưỡng (dedupe 6h). CHỈ cảnh báo — không tự giảm device_limit (tránh nhầm IP CGNAT/di động). */
function pxFraudAutoCheck(): array {
    try {
        if (setting('px_fraud_auto', '0') !== '1' || !function_exists('ptAdminTg')) return [];
        if (time() - (int)setting('px_fraud_check', '0') < 1800) return [];
        setSetting('px_fraud_check', (string)time());
        $min = max(40, min(100, (int)setting('px_fraud_auto_min', '80')));
        $scan = pxFraudScan(1800);
        $alerted = [];
        try { $alerted = json_decode((string)setting('px_fraud_alerted', '{}'), true) ?: []; } catch (\Throwable $e) {}
        $now = time();
        foreach ($alerted as $uid => $ts) if ($now - (int)$ts > 21600) unset($alerted[$uid]);
        $new = [];
        foreach ($scan['users'] as $u) {
            if ($u['score'] < $min) break;   // danh sách đã sắp giảm dần
            if (isset($alerted[(string)$u['id']])) continue;
            $new[] = $u; $alerted[(string)$u['id']] = $now;
        }
        if ($new) {
            $lines = array_map(fn($u) => "• {$u['name']} (#{$u['id']}) — điểm {$u['score']}, {$u['distinct_ips']} IP" . ($u['shared_ips'] ? ", {$u['shared_ips']} dùng chung" : ''), array_slice($new, 0, 15));
            ptAdminTg("⚠️ Rủi ro chia sẻ/bán lại tài khoản (điểm ≥ $min)\n————\n" . implode("\n", $lines) . "\n\nChi tiết: Bảng điều khiển → An ninh → Quét rủi ro gian lận.");
            setSetting('px_fraud_alerted', json_encode($alerted));
            return ['px_fraud_alert:' . count($new)];
        }
    } catch (\Throwable $e) { error_log('[vpn] pxFraudAutoCheck ' . $e->getMessage()); }
    return [];
}
/** REALITY auto-rotate (opt-in mỗi node): xoay reality_settings.server_name theo pool nguỵ trang —
 *  định kỳ (px_rrot_hours, mặc định 6h) + tức thì khi probe_bans cao. Node tự rebind REALITY qua config sync
 *  (dest ≡ server_name). Cặp khoá public/private & short_id giữ nguyên. Client đổi SNI khi tải lại sub. */
function pxRealityRotate(): array {
    $done = [];
    try {
        if (time() - (int)setting('px_rrot_check', '0') < 120) return [];   // quét mỗi 2 phút
        setSetting('px_rrot_check', (string)time());
        $now = time();
        $rotSec = max(1800, (int)setting('px_rrot_hours', '6') * 3600);
        foreach (db()->query("SELECT id, name, type, protocol_settings, metrics FROM px_nodes WHERE parent_id IS NULL AND disabled = 0 AND type IN ('vless','trojan','anytls')")->fetchAll() as $row) {
            $ps = pxJ($row['protocol_settings'], []);
            if (!is_array($ps)) continue;
            $tlsMode = $row['type'] === 'anytls' ? (int)($ps['tls_mode'] ?? 1) : (int)($ps['tls'] ?? 0);
            if ($tlsMode !== 2) continue;
            $r = $ps['reality_settings'] ?? null;
            if (!is_array($r) || empty($r['auto_rotate'])) continue;
            $pool = [];
            foreach ((array)($r['server_name_pool'] ?? []) as $x) {
                $h = strtolower(trim((string)$x));
                $h = explode(':', explode('/', preg_replace('#^https?://#i', '', $h), 2)[0], 2)[0];
                if ($h !== '' && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/D', $h) && !in_array($h, $pool, true)) $pool[] = $h;
            }
            if (count($pool) < 2) continue;
            $cur = strtolower(trim((string)($r['server_name'] ?? '')));
            $id = (int)$row['id'];
            $metrics = pxJ($row['metrics'], []);
            $probe = (int)(is_array($metrics) ? ($metrics['probe_bans'] ?? 0) : 0);
            $last = (int)setting('px_rrot_' . $id, '0');
            $due = ($now - $last) >= $rotSec;
            $probed = $probe >= 3 && ($now - $last) >= 900;   // dò quét: xoay sớm (tối thiểu cách 15 phút)
            if (!$due && !$probed) continue;
            $i = array_search($cur, $pool, true);
            $next = $pool[($i === false ? 0 : $i + 1) % count($pool)];
            if ($next === $cur) continue;
            $ps['reality_settings']['server_name'] = $next;
            db()->prepare('UPDATE px_nodes SET protocol_settings = ? WHERE id = ?')->execute([json_encode($ps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
            try { \Illuminate\Support\Facades\Cache::put("ws:full:{$id}", 1, 60); } catch (\Throwable $e) {}
            setSetting('px_rrot_' . $id, (string)$now);
            $done[] = 'px_rrot:' . $id;
            if ($probed && function_exists('ptAdminTg')) ptAdminTg("🔄 REALITY auto-rotate: node \"{$row['name']}\" đổi SNI nguỵ trang → \"$next\" (phát hiện $probe IP dò quét).");
        }
    } catch (\Throwable $e) { error_log('[vpn] pxRealityRotate ' . $e->getMessage()); }
    return $done;
}
function pxTick(): array {
    $done = [];
    try {
        $day = (int)gmdate('j');
        $s = db()->query('SELECT id, last_reset_at, reset_day, reset_month FROM px_users WHERE reset_day > 0');
        foreach ($s->fetchAll() as $r) {
            // mốc của kỳ này (ngày reset_day tháng này, hoặc ngày/tháng reset_month năm nay); đã đặt lại sau mốc thì bỏ qua
            $rm = (int)($r['reset_month'] ?? 0); $sched = pxResetMark((int)$r['reset_day'], $rm);
            if ($sched === null || $sched > time()) continue;
            if ($r['last_reset_at'] && strtotime($r['last_reset_at'] . ' UTC') >= $sched) continue;
            pxResetTraffic((int)$r['id']);
            $done[] = 'px_reset:' . $r['id'];
        }
        db()->prepare('DELETE FROM px_alive WHERE at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 3600)]);
        db()->prepare('DELETE FROM px_stat WHERE day < ?')->execute([gmdate('Y-m-d', time() - 400 * 86400)]);
        if (function_exists('secTickPrune')) secTickPrune();   // 2.37: dọn lưu lượng theo giờ / nhật ký kiểm duyệt / lịch sử đăng nhập cũ
    } catch (Throwable $e) { error_log('[vpn] pxTick ' . $e->getMessage()); }
    return $done;
}

/* ======================= Trang quản trị ======================= */
/** 11.42 · Cấu hình bổ sung cho nhân trên node (Xboard-Node kernel.custom_config, gộp vào cấu hình panel gửi):
    chống rò DNS — Xray tra tên miền qua đường ra (WireGuard… chỉ chở IP nên Xray phải tự tra; mặc định tra bằng DNS của VPS → lộ DNS của node).
    Panel API của Xboard-Node không có trường DNS nên dùng file này. {} = không thêm gì. */
function pxKernelCustom(array $n): array {
    $c = is_array($n['dns_cfg'] ?? null) ? $n['dns_cfg'] : (pxJ($n['dns_cfg'] ?? null, []) ?: []);
    $out = [];
    if (($c['mode'] ?? 'off') === 'out' && ($n['kernel'] ?? '') === 'xray') {
        $tag = trim((string)($c['out'] ?? '')) ?: (string)($n['default_out'] ?? '');
        $servers = array_values(array_filter(array_map('trim', (array)($c['servers'] ?? [])))) ?: ['1.1.1.1', '8.8.8.8'];
        if ($tag !== '' && isset(pxoByTag()[strtolower($tag)])) {
            // 11.42.2: tên miền máy chủ của outbound (vd endpoint DDNS của WireGuard) phải tra bằng DNS của VPS ("localhost"),
            // nếu không sẽ vòng lặp: muốn tra tên miền phải qua đường hầm, mà đường hầm cần tên miền mới lên được
            $hosts = [];
            foreach (pxoAll() as $o) { $h = trim((string)($o['settings']['address'] ?? ''), '[] ');
                if ($h !== '' && !filter_var($h, FILTER_VALIDATE_IP) && preg_match('/^[a-z0-9.-]+$/iD', $h)) $hosts['full:' . strtolower($h)] = 1; }
            if ($hosts) array_unshift($servers, ['address' => 'localhost', 'domains' => array_keys($hosts), 'skipFallback' => true]);
            // 2.1.7: DNS đi qua đường ra xa (vd router nhà ở Mỹ, ~220 ms) → mỗi tên miền mới chậm thêm 1 vòng. Giảm bằng:
            //  serveStale + serveExpiredTTL: bản ghi hết hạn vẫn trả ngay (tra lại ngầm) → tên miền đã gặp không phải chờ;
            //  enableParallelQuery: hỏi các máy chủ DNS cùng lúc, lấy kết quả về trước (không chờ hết giờ máy đầu mới hỏi máy sau)
            $out['dns'] = ['servers' => $servers, 'queryStrategy' => !empty($c['ipv4']) ? 'UseIPv4' : 'UseIP', 'tag' => 'dns-in',
                'serveStale' => true, 'serveExpiredTTL' => 86400, 'enableParallelQuery' => true];
            $out['routing'] = ['rules' => [['type' => 'field', 'inboundTag' => ['dns-in'], 'outboundTag' => pxoByTag()[strtolower($tag)]['tag']]]];
        }
    }
    // 11.48: outbound WireGuard chạy bằng kernel (card sgw<id> do script dựng) → freedom gắn card, cùng tag
    if (($n['kernel'] ?? '') === 'xray' && pxoNodeScriptOk($n) && ($os = pxoOsOutbounds($n))) $out['outbounds'] = array_map('pxoOsXray', $os);
    // Chặn QUIC (2.7.2: CHỈ ở đây) — một luật xray network=udp VÀ port=443, Xboard-Node chèn lên đầu routing.rules. Cần script xbn-kcfg trên node.
    if (($n['kernel'] ?? '') === 'xray' && pxBlockQuic() && trim((string)($n['default_out'] ?? '')) !== '') $out['routing']['rules'] = array_merge([['type' => 'field', 'network' => 'udp', 'port' => '443', 'outboundTag' => 'block']], $out['routing']['rules'] ?? []);
    // 11.46: IP khách tự chặn → luật block đứng đầu (cần script đồng bộ xbn-kcfg trên node)
    if (($n['kernel'] ?? '') === 'xray' && ($br = pxBlockRules())) $out['routing']['rules'] = array_merge($br, $out['routing']['rules'] ?? []);
    $extra = trim((string)($c['extra'] ?? ''));
    if ($extra !== '' && is_array($x = json_decode($extra, true))) {
        foreach ($x as $k => $v) {
            if ($k === 'routing' && is_array($v) && isset($out['routing'])) { $out['routing']['rules'] = array_merge($out['routing']['rules'], (array)($v['rules'] ?? [])); $out['routing'] += array_diff_key($v, ['rules' => 1]); }
            else $out[$k] = $v;
        }
    }
    return $out;
}
/** Lệnh cài script đồng bộ (chạy 1 lần cho mỗi node, trên máy node, quyền root): mỗi phút tải cấu hình bổ sung của nhân (DNS, chặn IP, outbound) + dựng card WireGuard kernel.
 *  11.48 (v2): card sgw<id> bằng wg-quick (Table = off, chỉ nhận khoá an toàn — panel không chạy được lệnh trên node), bảng định tuyến riêng theo fwmark,
 *  tự dựng lại sau reboot, tra lại tên miền DDNS khi mất bắt tay; báo lần bắt tay về panel.
 *  11.49 (v3): nhiều node trên cùng VPS — mỗi node một script xbn-kcfg-<id>.sh + file custom riêng (chèn custom_config đúng instance của node trong config.yml),
 *  khoá flock, card chỉ gỡ khi không node nào trên máy còn dùng. */
function pxKcfgScript(array $n): string {
    $id = (int)$n['id']; $nt = !empty($n['node_token']) ? (string)$n['node_token'] : pxToken();
    $q = '?node_id=' . $id . '&token=' . rawurlencode($nt); $b = rtrim(pxPanelUrl(), '/') . '/api/v2/server/';
    $sh = <<<'SH'
#!/bin/bash
# Levals v4: đồng bộ cấu hình bổ sung của nhân (DNS, chặn IP, outbound) + WireGuard kernel từ panel cho node #__ID__
NID=__ID__
U='__U__'; W='__W__'
Y=/etc/xboard-node/config.yml; S=/var/lib/xbn-kcfg; mkdir -p "$S"
exec 9>/run/xbn-kcfg.lock; flock -w 50 9 || exit 0   # tiến trình con (wg-quick, systemctl) không giữ khoá: 9>&-
T=$(mktemp); D=$(mktemp -d); trap 'rm -rf "$T" "$D"' EXIT
# file custom_config của đúng instance node này trong config.yml (chưa có thì chèn custom-<id>.json dưới "kernel:" của instance đó)
blk(){ awk -v id="$NID" -v mode="$1" -v cf="$2" '
  function flush(   i,t,h,k,ci,p){ t=0; h=""; k=0
    for(i=1;i<=n;i++){ if(b[i] ~ ("^[[:space:]]*node_id:[[:space:]]*" id "[[:space:]]*$")) t=1
      if(b[i] ~ /^[[:space:]]*custom_config:/){ p=b[i]; sub(/^[[:space:]]*custom_config:[[:space:]]*/,"",p); gsub(/"/,"",p); h=p }
      if(!k && b[i] ~ /^[[:space:]]*kernel:[[:space:]]*$/) k=i }
    if(mode=="get"){ if(t && h!="") print h; n=0; return }
    for(i=1;i<=n;i++){ print b[i]
      if(t && h=="" && k && i==k){ match(b[i+1],/^[[:space:]]*/); ci=substr(b[i+1],1,RLENGTH); print ci "custom_config: \"" cf "\"" } }
    n=0 }
  /^[[:space:]]*- (id|panel):/ { flush() }
  { b[++n]=$0 }
  END{ flush() }' "$Y"; }
F=$(blk get)
if [ -z "$F" ]; then F=/etc/xboard-node/custom-$NID.json; blk put "$F" > "$D/y" && [ -s "$D/y" ] && grep -q "custom_config: \"$F\"" "$D/y" && cat "$D/y" > "$Y"; fi
# 11.49.2: báo panel instance của node đã gắn custom_config chưa (chưa có instance — vd chạy script trước khi cài node — thì panel giữ outbound WireGuard chạy bằng Xray, node vẫn khởi động được)
CC=0; [ -n "$(blk get)" ] && CC=1
ST=""
for c in /etc/wireguard/sgw*.conf; do [ -e "$c" ] || continue; i=$(basename "$c" .conf)
  hs=$(wg show "$i" latest-handshakes 2>/dev/null | awk '{print $2; exit}'); ST="$ST$i:${hs:-0},"; done
curl -fsS -m 15 "$U&v=4&cc=$CC&wg=$ST" -o "$T" || exit 0
head -c 1 "$T" | grep -q '{' || exit 0
# --- WireGuard kernel ---
if curl -fsS -m 15 "$W" -o "$D/all" && head -1 "$D/all" | grep -q '^# sweetgram wg'; then
  cur=""; RE='^(\[Interface\]|\[Peer\]|(PrivateKey|Address|MTU|PublicKey|PresharedKey|Endpoint|AllowedIPs|PersistentKeepalive) = [][A-Za-z0-9+/=.:, -]+)$'
  while IFS= read -r line; do
    case "$line" in
      "### IF "*) cur=${line#"### IF "}; [[ "$cur" =~ ^sgw[0-9]{1,6}$ ]] && : > "$D/$cur.conf" || cur="" ;;
      *) [ -n "$cur" ] || continue
         [[ "$line" =~ $RE ]] && printf '%s\n' "$line" >> "$D/$cur.conf" ;;
    esac
  done < "$D/all"
  want=" "
  for f in "$D"/sgw*.conf; do [ -e "$f" ] || continue
    i=$(basename "$f" .conf); want="$want$i "; sed -i '/^\[Interface\]/a Table = off' "$f"
    command -v wg-quick >/dev/null 2>&1 || { export DEBIAN_FRONTEND=noninteractive; (apt-get update -qq && apt-get install -y -qq wireguard-tools) >/dev/null 2>&1 || yum -y -q install wireguard-tools >/dev/null 2>&1; }
    if ! cmp -s "$f" "/etc/wireguard/$i.conf" || ! ip link show "$i" >/dev/null 2>&1; then
      mkdir -p /etc/wireguard && chmod 700 /etc/wireguard; install -m 600 "$f" "/etc/wireguard/$i.conf"
      wg-quick down "$i" >/dev/null 2>&1 9>&-; wg-quick up "$i" >/dev/null 2>&1 9>&- || logger -t xbn-kcfg "wg-quick up $i failed"
    fi
    # Xray đánh dấu gói (sockopt.mark = bảng) → bảng riêng: đi card WireGuard; card mất thì "unreachable" (không lọt ra IP node)
    tb=$((51000 + ${i#sgw}))
    ip route replace unreachable default metric 4096 table "$tb" 2>/dev/null
    ip link show "$i" >/dev/null 2>&1 && ip route replace default dev "$i" table "$tb" 2>/dev/null
    ip rule show 2>/dev/null | grep "fwmark $(printf '0x%x' "$tb") lookup $tb" >/dev/null || ip rule add fwmark "$tb" lookup "$tb" priority 100 2>/dev/null
    ip -6 route replace unreachable default metric 4096 table "$tb" 2>/dev/null
    grep -q '^AllowedIPs = .*::/0' "/etc/wireguard/$i.conf" && ip link show "$i" >/dev/null 2>&1 && ip -6 route replace default dev "$i" table "$tb" 2>/dev/null
    ip -6 rule show 2>/dev/null | grep "fwmark $(printf '0x%x' "$tb") lookup $tb" >/dev/null || ip -6 rule add fwmark "$tb" lookup "$tb" priority 100 2>/dev/null
    # DDNS: mất bắt tay > 150 giây thì tra lại tên miền endpoint
    hs=$(wg show "$i" latest-handshakes 2>/dev/null | awk '{print $2; exit}')
    if [ $(( $(date +%s) - ${hs:-0} )) -gt 150 ]; then
      pk=$(sed -n 's/^PublicKey = //p' "/etc/wireguard/$i.conf"); ep=$(sed -n 's/^Endpoint = //p' "/etc/wireguard/$i.conf")
      [ -n "$pk" ] && [ -n "$ep" ] && wg set "$i" peer "$pk" endpoint "$ep" 2>/dev/null
    fi
  done
  echo "$want" > "$S/$NID.ifs"
  # gỡ card không node nào trên máy còn dùng
  for c in /etc/wireguard/sgw*.conf; do [ -e "$c" ] || continue; i=$(basename "$c" .conf)
    cat "$S"/*.ifs 2>/dev/null | grep -qw "$i" && continue
    wg-quick down "$i" >/dev/null 2>&1; tb=$((51000 + ${i#sgw})); ip rule del fwmark "$tb" lookup "$tb" 2>/dev/null; ip -6 rule del fwmark "$tb" lookup "$tb" 2>/dev/null; ip route flush table "$tb" 2>/dev/null; ip -6 route flush table "$tb" 2>/dev/null; rm -f "$c"
  done
fi
# --- cấu hình bổ sung của nhân ---
if ! cmp -s "$T" "$F"; then cp "$T" "$F"; chmod 600 "$F"; systemctl restart xboard-node 9>&-; fi
SH;
    $sh = str_replace(['__ID__', '__U__', '__W__'], [(string)$id, $b . 'kconfig' . $q, $b . 'wgconf' . $q], $sh);
    // bỏ script v1/v2 cũ (xbn-kcfg.sh) nếu là của chính node này — tránh 2 script cùng chạy
    return "cat > /usr/local/bin/xbn-kcfg-$id.sh <<'EOF'\n" . $sh . "\nEOF\n"
        . "chmod 700 /usr/local/bin/xbn-kcfg-$id.sh && { grep -qE 'node #$id\$' /usr/local/bin/xbn-kcfg.sh 2>/dev/null && rm -f /usr/local/bin/xbn-kcfg.sh; true; }"
        . " && (crontab -l 2>/dev/null | grep -v 'xbn-kcfg-$id.sh' | { [ -e /usr/local/bin/xbn-kcfg.sh ] && cat || grep -v 'xbn-kcfg.sh\$'; }; echo '* * * * * /usr/local/bin/xbn-kcfg-$id.sh') | crontab -"
        . " && /usr/local/bin/xbn-kcfg-$id.sh; crontab -l | grep xbn-kcfg; grep -n custom_config /etc/xboard-node/config.yml; ls /etc/wireguard/ 2>/dev/null";
}
/** 2.3.3 · Lệnh gỡ script đồng bộ của node (chạy trên VPS node): bỏ cron + script, bỏ custom_config của instance node này,
 *  tắt card WireGuard kernel không node nào khác trên máy còn dùng, khởi động lại Xboard-Node → node chạy như bình thường (chỉ cấu hình panel). */
function pxKcfgUninstall(int $id): string {
    return "crontab -l 2>/dev/null | grep -v 'xbn-kcfg-$id.sh' | crontab -\n"
        . "grep -qE 'node #$id\$' /usr/local/bin/xbn-kcfg.sh 2>/dev/null && { crontab -l 2>/dev/null | grep -v 'xbn-kcfg.sh\$' | crontab -; rm -f /usr/local/bin/xbn-kcfg.sh; }\n"
        . "rm -f /usr/local/bin/xbn-kcfg-$id.sh /var/lib/xbn-kcfg/$id.ifs\n"
        . "sed -i '\\#custom_config: \"/etc/xboard-node/custom-$id.json\"#d' /etc/xboard-node/config.yml; rm -f /etc/xboard-node/custom-$id.json\n"
        . "for c in /etc/wireguard/sgw*.conf; do [ -e \"\$c\" ] || continue; i=\$(basename \"\$c\" .conf); cat /var/lib/xbn-kcfg/*.ifs 2>/dev/null | grep -qw \"\$i\" && continue; tb=\$((51000 + \${i#sgw}))\n"
        . "  wg-quick down \"\$i\" 2>/dev/null; ip rule del fwmark \$tb lookup \$tb 2>/dev/null; ip -6 rule del fwmark \$tb lookup \$tb 2>/dev/null; ip route flush table \$tb 2>/dev/null; ip -6 route flush table \$tb 2>/dev/null; rm -f \"\$c\"; done\n"
        . "systemctl restart xboard-node\n"
        . "echo '--- kiểm tra (không in gì bên dưới = đã gỡ sạch) ---'; crontab -l 2>/dev/null | grep 'xbn-kcfg-$id'; grep -n 'custom-$id.json' /etc/xboard-node/config.yml";
}
function pxNodeOut(array $n, array $byId = []): array {
    $n['ddns'] = pxDdnsOut($n); unset($n['ddns_ips'], $n['ddns_state'], $n['ddns_due'], $n['node_ip4'], $n['node_ip6']);   // 2.4.0
    if ($n['parent_id'] && ($p = $byId[$n['parent_id']] ?? null)) {   // node trung chuyển: hiện tình trạng của node cha
        foreach (['last_check_at', 'last_push_at', 'status', 'metrics', 'online', 'type', 'u', 'd', 'node_ver'] as $k) $n[$k] = $p[$k];
        $n['protocol_settings'] = $p['protocol_settings']; $n['parent_name'] = $p['name'];
        $n['target'] = ['host' => $p['host'], 'port' => str_contains((string)$p['port'], '-') ? (string)$p['server_port'] : (string)$p['port']];
        $seen = pxTransitSeen((int)$n['id']);
        $n['transit_seen_at'] = $seen['at'] ?? null; $n['transit_state'] = $seen['state'] ?? null; $n['transit_ip'] = $seen['ip'] ?? null;
        $n['transit_install'] = "bash <(curl -fsSL '" . rtrim(pxPanelUrl(), '/') . '/api/v2/server/transitsh?node_id=' . (int)$n['id'] . '&token=' . rawurlencode((string)($n['node_token'] ?? '')) . "')";
    }
    $effKernel = (!empty($n['node_ver']) || ($n['kernel'] ?? '') === 'native') ? 'native' : $n['kernel'];
    // 11.11: cảnh báo outbound không chạy được trên nhân của node
    $n['out_warning'] = null;
    if (!$n['parent_id'] && $n['default_out'] !== '') {
        $o = pxoByTag()[strtolower($n['default_out'])] ?? null;
        $n['out_warning'] = $o ? pxoUnsupported($o, $effKernel) : 'Outbound "' . $n['default_out'] . '" không còn tồn tại.';
    }
    $n['kernel_warning'] = null;
    $n['wg_public_key'] = ($n['type'] ?? '') === 'wireguard' ? pxWgPublic((string)($n['protocol_settings']['private_key'] ?? '')) : null;
    if (!$n['parent_id'] && in_array($n['type'] ?? '', ['snell', 'mixed', 'wireguard'], true) && $effKernel !== 'native')
        $n['kernel_warning'] = 'Giao thức ' . (['mixed' => 'Mixed', 'wireguard' => 'WireGuard'][$n['type'] ?? ''] ?? 'Snell') . ' chỉ chạy trên nhân native (levals-node) — hãy đổi nhân sang native.';
    elseif (!$n['parent_id'] && ($n['type'] ?? '') === 'vless' && pxHasVlessEnc($n['protocol_settings'] ?? []) && $effKernel === 'singbox')
        $n['kernel_warning'] = 'Mã hoá VLESS (mlkem768x25519plus) không chạy trên nhân sing-box — hãy chọn nhân native (levals-node).';
    elseif (!$n['parent_id'] && $effKernel !== 'native' && is_array($n['metrics'] ?? null) && array_key_exists('kernel_status', $n['metrics']) && !$n['metrics']['kernel_status'])
        $n['kernel_warning'] = 'Nhân trên node đang dừng. Thường do chọn nhân ở web (' . ($n['kernel'] ?: 'singbox') . ') khác nhân đã cài trên node — kiểm tra bằng: grep -A1 "kernel:" /etc/xboard-node/config.yml';
    // 11.42: DNS của node (chống rò DNS qua đường ra) + lệnh cài script đồng bộ
    $n['dns_cfg'] = pxJ($n['dns_cfg'] ?? null, null);
    // 11.48 / 2.12.0: trạng thái card WireGuard kernel (hỗ trợ cả levals-node native tự dựng lvwg<id> lẫn script xbn-kcfg cũ)
    $n['wg_os'] = [];
    $w = pxJ($n['kcfg_wg'] ?? null, []) ?: [];
    if (!$n['parent_id'] && $effKernel === 'native') {
        $wgTags = array_values(array_filter(pxoNodeTags($n), fn($o) => $o['protocol'] === 'wireguard'));
        $fresh = !empty($w['native']) && !empty($n['kcfg_at']) && strtotime($n['kcfg_at'] . ' UTC') > time() - 300;
        foreach ($wgTags as $o) {
            $entry = $w['ifs'][strtolower($o['tag'])] ?? null;
            $ifName = is_array($entry) && !empty($entry['if']) ? $entry['if'] : ('lvwg' . (int)$o['id']);
            $hs = is_array($entry) ? (int)($entry['hs'] ?? 0) : 0;
            $n['wg_os'][] = ['tag' => $o['tag'], 'if' => $ifName, 'script' => $fresh || !empty($w['native']), 'handshake_age' => $hs > 0 ? max(0, time() - $hs) : null];
        }
    } elseif (!$n['parent_id'] && ($n['kernel'] ?? '') === 'xray') {
        $ok = pxoNodeScriptOk($n);
        foreach (pxoOsOutbounds($n) as $o) { $hs = (int)($w['ifs'][pxoIfName($o)] ?? 0);
            $n['wg_os'][] = ['tag' => $o['tag'], 'if' => pxoIfName($o), 'script' => $ok, 'handshake_age' => $hs > 0 ? max(0, time() - $hs) : null]; }
    }
    $n['kcfg_ver'] = (int)($w['v'] ?? ($n['kcfg_at'] ? 1 : 0)); unset($n['kcfg_wg']);
    $n['kcfg_at'] = iso($n['kcfg_at'] ?? null);
    if (!$n['parent_id'] && $effKernel !== 'native') { $n['kcfg_script'] = pxKcfgScript($n); $n['kcfg_uninstall'] = pxKcfgUninstall((int)$n['id']); }
    elseif (!$n['parent_id'] && !empty($n['kcfg_at']) && empty($w['native'])) { $n['kcfg_uninstall'] = pxKcfgUninstall((int)$n['id']); }
    $iv = pxIntervals();
    $chk = $n['last_check_at'] ? strtotime($n['last_check_at'] . ' UTC') : 0; $push = $n['last_push_at'] ? strtotime($n['last_push_at'] . ' UTC') : 0;
    $n['state'] = !$chk ? 'never' : (time() - $chk <= 3 * $iv['pull_interval'] + 30 ? (time() - $push <= 3 * $iv['push_interval'] + 30 ? 'online' : 'nopush') : 'offline');
    $n['last_check_at'] = iso($n['last_check_at']); $n['last_push_at'] = iso($n['last_push_at']);
    if ($n['state'] === 'offline' || $n['state'] === 'never') $n['online'] = 0;
    unset($n['created_ts']);
    return $n;
}
function pxUsersOut(): array {
    $alive = [];
    $since = gmdate('Y-m-d H:i:s', time() - 3 * pxIntervals()['push_interval'] - 60);
    foreach (db()->query("SELECT user_id, ips FROM px_alive WHERE at > '$since'")->fetchAll() as $r) foreach (pxJ($r['ips'], []) as $ip) $alive[(int)$r['user_id']][$ip] = 1;
    return array_map(function ($r) use ($alive) {
        $u = pxUserRow($r); $u['online'] = count($alive[$u['id']] ?? []); $u['ips'] = array_keys($alive[$u['id']] ?? []);
        $u['expired_at'] = iso($u['expired_at']); $u['last_online_at'] = iso($u['last_online_at']); $u['created_at'] = iso($u['created_at']);
        return $u;
    }, db()->query('SELECT * FROM px_users ORDER BY id DESC')->fetchAll());
}
function pxJsonIn(string $k, bool $list = false) {
    $v = input()[$k] ?? null;
    if (is_string($v)) { $v = trim($v); if ($v === '') return null; $v = json_decode($v, true); if ($v === null) fail("Trường $k không phải JSON hợp lệ."); }
    if ($v !== null && !is_array($v)) fail("Trường $k không hợp lệ.");
    if ($list && $v !== null && !array_is_list($v)) fail("Trường $k phải là mảng JSON [...].");
    return $v ?: null;
}

function proxyRoute(string $action): void {
    switch ($action) {
    case 'px_node': pxNodeApi((string)($_GET['__px'] ?? ''));
    case 'px_sub': pxSubscribe((string)($_GET['token'] ?? ''));
    case 'px_enroll': auEnrollUse((string)($_GET['token'] ?? ''));   // 2.54: cài node 1 lệnh

    case 'admin_px':
        requireAdmin(); session_write_close_compat();
        $all = pxNodes(); $byId = array_column($all, null, 'id');
        out(['machines' => pxMachinesOut(), 'nodes' => pxEnrichSameVpsOut(array_map(fn($n) => pxNodeOut($n, $byId), $all), $all),
            'groups' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'users' => (int)$r['n']], db()->query('SELECT g.*, (SELECT COUNT(*) FROM px_users u WHERE u.group_id = g.id) AS n FROM px_groups g ORDER BY g.id')->fetchAll()),
            'routes' => array_map(fn($r) => ['id' => (int)$r['id'], 'remarks' => $r['remarks'], 'match' => pxJ($r['match_list'], []), 'action' => $r['action'], 'action_value' => (string)($r['action_value'] ?? '')], db()->query('SELECT * FROM px_routes ORDER BY id')->fetchAll()),
            'users' => pxUsersOut(), 'outbounds' => pxoAll(),
            'tombs' => (function () { pxTombEnsure(); return array_map(fn($t) => ['id' => (int)$t['id'], 'name' => $t['name'], 'type' => $t['type'], 'deleted_at' => iso($t['deleted_at']), 'last_seen_at' => iso($t['last_seen_at'])],
                db()->query('SELECT id, name, type, deleted_at, last_seen_at FROM px_node_tomb ORDER BY id')->fetchAll()); })(),   // 11.53
            'ddns' => ['mode' => (string)setting('px_ddns_mode', ''), 'key' => (string)setting('px_ddns_key', ''), 'secret' => setting('px_ddns_secret', '') !== '' ? '••••••' : '', 'providers' => \App\Ddns\Ddns::list()],
            'settings' => ['token' => pxToken(), 'panel' => pxPanelUrl(), 'panel_url' => (string)setting('px_panel_url', ''), 'sub_base' => pxSubBase(), 'sub_url' => (string)setting('px_sub_url', ''), 'sub_path' => pxSubPath(), 'block_quic' => pxBlockQuic(), 'sniffing' => pxSniffing(), 'sniff_route_only' => pxSniffRouteOnly(), 'desync_mode' => pxDesyncMode(), 'desync_delay_ms' => pxDesyncDelay(), 'unlock_probe' => pxUnlockProbe(), 'ws_on' => setting('px_ws_on', '1') === '1', 'ws_running' => (function () { try { return \Illuminate\Support\Facades\Cache::has('ws_server:heartbeat'); } catch (\Throwable $e) { return false; } })(), 'ws_url' => (string)setting('px_ws_url', ''), 'ws_nodes' => (function () { try { return \Illuminate\Support\Facades\Cache::get('vpn:ws:nodes', []); } catch (\Throwable $e) { return []; } })(), 'sub_example' => pxSubUrl(str_repeat('x', 8)), 'sub_title' => (string)setting('px_sub_title', ''),
                'info_nodes' => (string)setting('px_info_nodes', '0') === '1', 'surge_vless' => (string)setting('px_surge_vless', '1') === '1', 'info_site' => (string)setting('px_info_site', ''),
                'proto_prefix' => setting('px_proto_prefix', '0') === '1', 'off_alert' => setting('px_off_alert', '1') === '1', 'flag_name' => (string)setting('px_flag_name', '1') === '1',
                'node_latest' => pxNodeLatestVersion(false), 'node_latest_manual' => (string)setting('px_node_latest', ''),
                'sub_smart' => setting('px_sub_smart', '1') === '1', 'sub_dead_sec' => (int)setting('px_sub_dead_sec', '600'),
                'fraud_auto' => setting('px_fraud_auto', '0') === '1', 'fraud_auto_min' => (int)setting('px_fraud_auto_min', '80'),
                'sni_spread' => setting('px_sni_spread', '0') === '1',
                'custom_sni' => pxCustomSniOn(), 'custom_sni_hosts' => implode(', ', pxCustomSniHosts()), 'custom_sni_only' => setting('px_custom_sni_only', '0') === '1',   // 2.57
                'custom_sni_tags' => function_exists('nxSniTags') ? nxSniTags() : [], 'carriers' => function_exists('nxCarriers') ? array_map(fn($k, $c) => ['key' => $k, 'name' => $c['name']], array_keys(nxCarriers()), nxCarriers()) : [],   // 2.58
                'pulse_alert' => setting('px_pulse_alert', '1') === '1', 'threat_lists' => (string)setting('px_threat_lists', ''),   // 2.50 'pulse_probe_min' => (int)setting('px_pulse_probe_min', '50'), 'pulse_fail_min' => (int)setting('px_pulse_fail_min', '3'),
                // 11.26: mẫu cấu hình đầy đủ theo từng app như Xboard (v2_subscribe_templates) — trống = mẫu mặc định
                'tpl' => array_combine(PX_TPL_NAMES, array_map(fn($n) => (string)setting('px_tpl_full_' . $n, ''), PX_TPL_NAMES)),
                'tpl_def' => array_combine(PX_TPL_NAMES, array_map(fn($n) => (string)xb_default_template($n), PX_TPL_NAMES))] + pxIntervals(),
            'defaults' => array_combine(PX_TYPES, array_map('pxDefaults', PX_TYPES))]);

    case 'admin_px_geo':   // 11.32: đoán quốc gia theo IP địa chỉ node
        requireAdmin(); requirePost(); $h = trim(lstr('host', 255)); if ($h === '' || preg_match('/[\s\/]/', $h)) fail('Nhập địa chỉ node trước.');
        $cc = pxGeo($h); if ($cc === '') fail('Không xác định được quốc gia của địa chỉ này — chọn tay.');
        out(['ok' => true, 'country' => $cc]);

    case 'admin_px_ledger':   // Levals TrafficLedger™: đối soát lô lưu lượng (đã cộng / trùng bỏ qua / đang chờ phía node)
        requireAdmin(); session_write_close_compat();
        out(pxLedgerReport((int)(input()['days'] ?? 7)));

    case 'admin_px_stats':
        requireAdmin(); session_write_close_compat();
        $from = gmdate('Y-m-d', time() - 29 * 86400);
        $days = db()->prepare('SELECT day, SUM(u) AS u, SUM(d) AS d FROM px_stat WHERE day >= ? GROUP BY day ORDER BY day'); $days->execute([$from]);
        $users = db()->prepare('SELECT s.user_id, x.name, SUM(s.u + s.d) AS t FROM px_stat s LEFT JOIN px_users x ON x.id = s.user_id WHERE s.day >= ? GROUP BY s.user_id, x.name ORDER BY t DESC LIMIT 10'); $users->execute([$from]);
        $nodes = db()->prepare('SELECT s.node_id, n.name, SUM(s.u + s.d) AS t FROM px_stat s LEFT JOIN px_nodes n ON n.id = s.node_id WHERE s.day >= ? GROUP BY s.node_id, n.name ORDER BY t DESC'); $nodes->execute([$from]);
        // 11.28: xếp hạng hôm nay / hôm qua (Xboard getServerTodayRank / getUserTodayRank…) theo ngày lưu trong px_stat
        $rank = function (string $col, string $join, string $day, int $lim) { $q = db()->prepare("SELECT s.$col AS id, x.name, SUM(s.u + s.d) AS t FROM px_stat s LEFT JOIN $join x ON x.id = s.$col WHERE s.day = ? GROUP BY s.$col, x.name ORDER BY t DESC LIMIT $lim"); $q->execute([$day]);
            return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => (string)($r['name'] ?? '#' . $r['id']), 't' => (int)$r['t']], $q->fetchAll()); };
        $td = gmdate('Y-m-d'); $yd = gmdate('Y-m-d', time() - 86400);
        $ranks = ['nodes_today' => $rank('node_id', 'px_nodes', $td, 15), 'nodes_yesterday' => $rank('node_id', 'px_nodes', $yd, 15), 'users_today' => $rank('user_id', 'px_users', $td, 15), 'users_yesterday' => $rank('user_id', 'px_users', $yd, 15)];
        out(['days' => array_map(fn($r) => ['day' => $r['day'], 'u' => (int)$r['u'], 'd' => (int)$r['d']], $days->fetchAll()),
            'users' => array_map(fn($r) => ['id' => (int)$r['user_id'], 'name' => (string)($r['name'] ?? '#' . $r['user_id']), 't' => (int)$r['t']], $users->fetchAll()),
            'nodes' => array_map(fn($r) => ['id' => (int)$r['node_id'], 'name' => (string)($r['name'] ?? '#' . $r['node_id']), 't' => (int)$r['t']], $nodes->fetchAll())] + $ranks);

    case 'admin_px_fraud':   // Levals AntiFraud™ — điểm rủi ro chia sẻ/bán lại tài khoản (report-only)
        requireAdmin(); session_write_close_compat();
        out(pxFraudScan((int)($_GET['window'] ?? 1800)));

    case 'admin_px_node_save':
        requireAdmin(); requirePost();
        $in = input(); $id = (int)($in['id'] ?? 0);
        $revBefore = $id && function_exists('insNodeRow') ? insNodeRow($id) : null;   // 2.50: lịch sử cấu hình node
        $parent = null;
        if (!empty($in['parent_id'])) {
            $parent = pxNode((int)$in['parent_id']);
            if (!$parent) fail('Không có node cha này.');
            if ($parent['parent_id']) fail('Node cha không được là node trung chuyển.');
            if ($id && $parent['id'] === $id) fail('Node không thể là cha của chính nó.');
            if ($id) foreach (pxNodes() as $c) if ($c['parent_id'] === $id) fail('Node này đang có node trung chuyển trỏ về — không thể biến nó thành node trung chuyển.');
            $in['type'] = $parent['type']; $in['protocol_settings'] = $parent['protocol_settings']; $in['server_port'] = $parent['server_port']; $in['cert_config'] = null; $in['custom_outbounds'] = null; $in['custom_routes'] = null;
        }
        $type = pxNormType((string)($in['type'] ?? '')); if (!$type || $type === '__bad') fail('Chọn giao thức.');
        $name = trim(lstr('name', 80)); if ($name === '') fail('Nhập tên node.');
        $host = trim(lstr('host', 255)); if ($host === '' || preg_match('/[\s\/]/', $host)) fail('Địa chỉ node không hợp lệ (tên miền hoặc IP, không có http://).');
        $port = trim((string)($in['port'] ?? '')); if (!preg_match('/^\d{1,5}(-\d{1,5})?$/D', $port)) fail('Cổng kết nối không hợp lệ (vd 443 hoặc 20000-30000).');
        $sp = (int)($in['server_port'] ?? 0); if ($sp < 1 || $sp > 65535) fail('Cổng lắng nghe trên node không hợp lệ.');
        $ps = pxCleanSettings($type, $in['protocol_settings'] ?? []);
        if ($type === 'wireguard' && !pxWgKey((string)($ps['private_key'] ?? ''))) $ps['private_key'] = base64_encode(random_bytes(32));   // khoá riêng node WireGuard
        if ($type === 'vless' && (int)$ps['tls'] === 2 && (!pxGet($ps, 'reality_settings.private_key') || !pxGet($ps, 'reality_settings.server_name'))) fail('Reality cần tên miền giả (SNI) và khoá riêng — bấm "Tạo khoá".');
        if ($type === 'vless' && !empty(pxGet($ps, 'encryption.enabled')) && (in_array(strtolower(trim((string)pxGet($ps, 'encryption.decryption'))), ['', 'none'], true) || in_array(strtolower(trim((string)pxGet($ps, 'encryption.encryption'))), ['', 'none'], true))) fail('Mã hoá VLESS cần nhập đủ Decryption (node) và Encryption (client) — bấm "Tạo khoá".');
        $cc = is_array($in['cert_config'] ?? null) ? $in['cert_config'] : null;
        if ($cc) { $cc = array_intersect_key($cc, array_flip(['cert_mode', 'domain', 'email', 'dns_provider', 'dns_env', 'http_port', 'cert_file', 'key_file', 'cert_content', 'key_content'])); if (($cc['cert_mode'] ?? 'none') === 'none') $cc = null; }
        $vals = [$name, $type, $host, $port, $sp, max(0, min(100, (float)($in['rate'] ?? 1))), json_encode(array_values(array_filter(array_map('strval', (array)($in['tags'] ?? []))))),
            json_encode(array_values(array_map('intval', (array)($in['group_ids'] ?? [])))), json_encode(array_values(array_map('intval', (array)($in['route_ids'] ?? [])))),
            json_encode($ps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $cc ? json_encode($cc, JSON_UNESCAPED_UNICODE) : null,
            ($x = pxJsonIn('custom_outbounds', true)) ? json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            ($x = pxJsonIn('custom_routes', true)) ? json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            !empty($in['show']) ? 1 : 0, (int)($in['sort'] ?? 0), $parent ? $parent['id'] : null,
            in_array($in['kernel'] ?? '', ['native', 'xray', 'singbox'], true) ? $in['kernel'] : 'native', ($dOut = trim((string)($in['default_out'] ?? ''))) !== '' && !$parent && isset(pxoByTag()[strtolower($dOut)]) ? $dOut : null, lnow()];
        if ($id && !$parent) db()->prepare('UPDATE px_nodes SET type = ?, server_port = ? WHERE parent_id = ?')->execute([$type, $sp, $id]);
        if ($parent && pxoIsNativeNode($parent) && empty($parent['protocol_settings']['accept_proxy_protocol']) && !in_array($parent['type'], ['hysteria', 'tuic', 'wireguard'], true)) {
            // Levals TransitKit™: node cha (levals-node) tự nhận PROXY protocol để thấy IP thật qua máy transit — kết nối thẳng vẫn chạy (tiêu đề không bắt buộc)
            $pps = $parent['protocol_settings']; $pps['accept_proxy_protocol'] = true;
            db()->prepare('UPDATE px_nodes SET protocol_settings = ?, updated_at = ? WHERE id = ?')->execute([json_encode($pps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), lnow(), $parent['id']]);
        }   // node trung chuyển theo node cha
        if ($id) {
            db()->prepare('UPDATE px_nodes SET name=?, type=?, host=?, port=?, server_port=?, rate=?, tags=?, group_ids=?, route_ids=?, protocol_settings=?, cert_config=?, custom_outbounds=?, custom_routes=?, show_node=?, sort=?, parent_id=?, kernel=?, default_out=?, updated_at=? WHERE id = ?')->execute([...$vals, $id]);
            if (!empty($in['regen_token'])) db()->prepare('UPDATE px_nodes SET node_token = ? WHERE id = ?')->execute([bin2hex(random_bytes(16)), $id]);
            adminLog('px_node', "sửa node #$id $name");
        } else {
            db()->prepare('INSERT INTO px_nodes (name, type, host, port, server_port, rate, tags, group_ids, route_ids, protocol_settings, cert_config, custom_outbounds, custom_routes, show_node, sort, parent_id, kernel, default_out, updated_at, created_at, node_token) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([...$vals, lnow(), bin2hex(random_bytes(16))]);
            $id = (int)db()->lastInsertId();
            adminLog('px_node', "thêm node #$id $name ($type)");
        }
        if (array_key_exists('dns_cfg', $in)) {   // 11.42
            $d = is_array($in['dns_cfg']) ? $in['dns_cfg'] : [];
            $servers = array_values(array_slice(array_filter(array_map(fn($x) => trim((string)$x), (array)($d['servers'] ?? [])), fn($x) => preg_match('#^[A-Za-z0-9.:\[\]/_+-]{2,200}$#D', $x)), 0, 6));
            $extra = trim((string)($d['extra'] ?? ''));
            if ($extra !== '' && !is_array(json_decode($extra, true))) fail('JSON nâng cao của DNS không hợp lệ.');
            $cfg = ['mode' => ($d['mode'] ?? '') === 'out' ? 'out' : 'off', 'out' => mb_substr(trim((string)($d['out'] ?? '')), 0, 64), 'servers' => $servers, 'ipv4' => !empty($d['ipv4']), 'extra' => mb_substr($extra, 0, 20000)];
            db()->prepare('UPDATE px_nodes SET dns_cfg = ? WHERE id = ?')->execute([$cfg['mode'] === 'off' && $extra === '' ? null : json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $id]);
        }
        if (array_key_exists('ddns', $in) || array_key_exists('ddns_ips', $in)) {   // 2.4.0: DDNS
            $before = pxNode($id); $mode = max(0, min(2, (int)($in['ddns'] ?? $before['ddns'] ?? 0)));
            $ips = implode(', ', array_values(array_unique(array_filter(preg_split('/[\s,;]+/', (string)($in['ddns_ips'] ?? $before['ddns_ips'] ?? '')), fn($x) => filter_var($x, FILTER_VALIDATE_IP)))));
            if ($mode === 2 && $ips === '') fail('DDNS danh sách IP: nhập ít nhất một IPv4 / IPv6 hợp lệ.');
            if ($mode && $parent && $mode === 1) fail('Node trung chuyển không tự báo IP — dùng chế độ danh sách IP.');
            $due = $mode || !empty(pxDdnsState($before)['applied']);   // lưu node → đồng bộ lại (tick làm trong ~5 giây)
            db()->prepare('UPDATE px_nodes SET ddns = ?, ddns_ips = ?' . ($due ? ', ddns_due = 1' : '') . ' WHERE id = ?')->execute([$mode, $ips ?: null, $id]);
        } elseif ($id && ($b = pxNode($id)) && !empty(pxDdnsState($b)['host']) && pxDdnsHost($b) !== (pxDdnsState($b)['host'] ?? null)) db()->prepare('UPDATE px_nodes SET ddns_due = 1 WHERE id = ?')->execute([$id]);
        if (array_key_exists('fair_share_mbps', $in) && function_exists('insCol') && insCol('px_nodes', 'fair_share_mbps')) {   // 2.49: FairShare + nhật ký truy cập theo node
            $fs = (int)$in['fair_share_mbps']; $fs = $fs < 0 ? -1 : min(400000, $fs);
            db()->prepare('UPDATE px_nodes SET fair_share_mbps = ?, access_trail = ? WHERE id = ?')->execute([$fs, !empty($in['access_trail']) && !$parent ? 1 : 0, $id]);
        }
        if (array_key_exists('peak_hours', $in) && function_exists('insCol') && insCol('px_nodes', 'unlock_fo_outs')) {   // 2.51: giờ cao điểm (UTC) + mở khoá dự phòng
            $ph = []; foreach (preg_split('/[\s,;]+/', (string)$in['peak_hours']) as $rg) { if ($rg === '') continue; if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/D', $rg)) fail('Giờ cao điểm dạng HH:MM-HH:MM (vd 19:00-23:00).'); $ph[] = $rg; }
            $heavy = max(0, min(10000, (int)($in['peak_heavy_mbps'] ?? 0))); $cap = max(0, min(10000, (int)($in['peak_cap_mbps'] ?? 0)));
            if ($ph && (!$heavy || !$cap || $cap >= $heavy)) fail('Giờ cao điểm: nhập ngưỡng tải nặng và mức hạ (mức hạ phải nhỏ hơn ngưỡng).');
            $fo = trim((string)($in['unlock_fo_outs'] ?? '')) === '*' ? ['*'] : array_slice(array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', (string)($in['unlock_fo_outs'] ?? ''))), fn($x) => preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', $x)))), 0, 6);   // 2.56: '*' = tự động
            db()->prepare('UPDATE px_nodes SET peak_hours = ?, peak_heavy_mbps = ?, peak_cap_mbps = ?, unlock_fo_outs = ? WHERE id = ?')->execute([$parent ? null : (implode(',', array_slice($ph, 0, 8)) ?: null), $heavy, $cap, $parent || !$fo ? null : implode(',', $fo), $id]);
        }
        if (array_key_exists('auto_evade', $in) && function_exists('insCol') && insCol('px_nodes', 'auto_evade')) {   // 2.54: levals-node 0.63
            $ep = []; foreach (preg_split('/[\s,]+/', (string)($in['evade_ports'] ?? '')) as $x) { if ($x === '') continue; if (strtolower($x) === 'auto') { $ep = ['auto']; break; } if (!preg_match('/^\d{1,5}(-\d{1,5})?$/D', $x)) fail('Cổng dự phòng: số hoặc khoảng, vd 443, 8443, 2053-2096.'); $ep[] = $x; }
            db()->prepare('UPDATE px_nodes SET abuse_guard = ?, abuse_minutes = ?, auto_tune = ?, auto_evade = ?, evade_ports = ? WHERE id = ?')->execute([
                !empty($in['abuse_guard']) && !$parent ? 1 : 0, max(5, min(1440, (int)($in['abuse_minutes'] ?? 30) ?: 30)), !empty($in['auto_tune']) && !$parent ? 1 : 0, !empty($in['auto_evade']) && !$parent ? 1 : 0, $parent || !$ep ? null : implode(',', array_slice($ep, 0, 20)), $id]);
        }
        if (array_key_exists('smart_qos', $in) && function_exists('insCol') && insCol('px_nodes', 'smart_qos')) {   // 2.56: levals-node 0.64
            $so = trim((string)($in['smart_outs'] ?? ''));
            $so = $so === '*' ? '*' : implode(',', array_slice(array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $so)), fn($x) => preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', $x)))), 0, 8));
            $em = in_array($in['evade_mode'] ?? '', ['block', 'hop'], true) ? $in['evade_mode'] : 'block';
            db()->prepare('UPDATE px_nodes SET smart_outs = ?, smart_qos = ?, sni_check = ?, evade_mode = ?, hop_hours = ? WHERE id = ?')->execute([
                $parent || $so === '' ? null : $so, !empty($in['smart_qos']) && !$parent ? 1 : 0, !empty($in['sni_check']) && !$parent ? 1 : 0, $em, max(1, min(168, (int)($in['hop_hours'] ?? 24) ?: 24)), $id]);
        }
        if (array_key_exists('device_swap', $in) && function_exists('insCol') && insCol('px_nodes', 'device_swap'))   // 2.52
            db()->prepare('UPDATE px_nodes SET device_swap = ? WHERE id = ?')->execute([!empty($in['device_swap']) && !$parent ? 1 : 0, $id]);
        if (array_key_exists('threat_block', $in) && function_exists('insCol') && insCol('px_nodes', 'threat_block'))   // 2.50: ThreatShield
            db()->prepare('UPDATE px_nodes SET threat_block = ? WHERE id = ?')->execute([!empty($in['threat_block']) && !$parent ? 1 : 0, $id]);
        if (array_key_exists('country', $in)) { $cc = strtoupper(trim((string)$in['country'])); db()->prepare('UPDATE px_nodes SET country = ? WHERE id = ?')->execute([preg_match('/^[A-Z]{2}$/D', $cc) ? $cc : null, $id]); }   // 11.32
        if (array_key_exists('machine_id', $in)) { $mid = (int)$in['machine_id']; db()->prepare('UPDATE px_nodes SET machine_id = ? WHERE id = ?')->execute([$mid && !$parent && pxMachine($mid) ? $mid : null, $id]); }   // 11.13
        // 11.27 (như Xboard): hạn mức lưu lượng riêng (GB, trống / 0 = không giới hạn) + hệ số theo khung giờ
        if (array_key_exists('transfer_gb', $in)) { $gb = (float)($in['transfer_gb'] ?? 0); db()->prepare('UPDATE px_nodes SET transfer_enable = ? WHERE id = ?')->execute([$gb > 0 && !$parent ? (int)round($gb * 1073741824) : null, $id]); }
        if (array_key_exists('rate_time_enable', $in)) {
            $ranges = [];
            foreach (array_slice((array)($in['rate_time_ranges'] ?? []), 0, 24) as $r) {
                $a = (string)($r['start'] ?? ''); $b = (string)($r['end'] ?? '');
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $a) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $b)) fail('Khung giờ phải dạng HH:MM (vd 08:00 – 23:59).');
                $ranges[] = ['start' => $a, 'end' => $b, 'rate' => max(0, min(100, (float)($r['rate'] ?? 1)))];
            }
            $on = !empty($in['rate_time_enable']) && $ranges && !$parent;
            db()->prepare('UPDATE px_nodes SET rate_time_enable = ?, rate_time_ranges = ? WHERE id = ?')->execute([$on ? 1 : 0, $ranges ? json_encode($ranges) : null, $id]);
        }
        if (function_exists('insNodeRevRecord')) insNodeRevRecord($id, $revBefore, (string)($GLOBALS['ADMIN_ACTOR'] ?? 'admin'), (string)($in['__rev_note'] ?? ''));
        $all = pxNodes();
        out(['ok' => true, 'id' => $id, 'node' => pxNodeOut(pxNode($id), array_column($all, null, 'id'))]);

    case 'admin_px_node_copy':
        requireAdmin(); requirePost();
        $n = pxNode(int_in('id')); if (!$n) fail('Không có node này.', 404);
        $s = db()->prepare('SELECT * FROM px_nodes WHERE id = ?'); $s->execute([$n['id']]); $r = $s->fetch();
        unset($r['id'], $r['u'], $r['d'], $r['status'], $r['metrics'], $r['online'], $r['last_check_at'], $r['last_push_at']);
        $r['name'] = mb_substr($r['name'] . ' (bản sao)', 0, 80); $r['show_node'] = 0; $r['created_at'] = $r['updated_at'] = lnow();
        $r['node_token'] = bin2hex(random_bytes(16));
        if (($r['type'] ?? '') === 'shadowsocks') {
            $cps = pxJ($r['protocol_settings'] ?? null, []);
            if (isset(PX_SS2022[$cps['cipher'] ?? ''])) { $cps['server_psk'] = base64_encode(random_bytes(PX_SS2022[$cps['cipher']][0])); $r['protocol_settings'] = json_encode($cps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
        }
        db()->prepare('INSERT INTO px_nodes (' . implode(',', array_keys($r)) . ') VALUES (' . implode(',', array_fill(0, count($r), '?')) . ')')->execute(array_values($r));
        out(['ok' => true]);

    case 'admin_px_node_toggle':
        requireAdmin(); requirePost();
        db()->prepare('UPDATE px_nodes SET show_node = ?, updated_at = ? WHERE id = ?')->execute([!empty(input()['show']) ? 1 : 0, lnow(), int_in('id')]);
        out(['ok' => true]);

    case 'admin_px_tomb_forget':   // 11.53: bỏ bia mộ (đã gỡ node trên máy) — máy nào còn hỏi sẽ nhận "Server does not exist"
        requireAdmin(); requirePost(); pxTombEnsure();
        db()->prepare('DELETE FROM px_node_tomb WHERE id = ?')->execute([int_in('id')]);
        out(['ok' => true]);

    case 'admin_px_node_sort':   // 11.52: kéo thả sắp xếp (như "编辑排序" của Xboard server/manage/sort) — ids theo thứ tự mới
        requireAdmin(); requirePost();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)(input()['ids'] ?? [])))));
        if (!$ids) fail('Danh sách trống.');
        $st = db()->prepare('UPDATE px_nodes SET sort = ?, updated_at = ? WHERE id = ?');
        foreach ($ids as $i => $id) $st->execute([$i + 1, lnow(), $id]);
        adminLog('px_node', 'sắp xếp lại ' . count($ids) . ' node');
        out(['ok' => true]);

    case 'admin_px_node_power':   // 11.50: tắt / bật node — tắt: ẩn khỏi link đăng ký + node nhận danh sách người dùng rỗng (không ai kết nối được), không cần gỡ trên máy
        requireAdmin(); requirePost();
        $n = pxNode(int_in('id')); if (!$n) fail('Không có node này.', 404); $off = !empty(input()['disabled']);
        db()->prepare('UPDATE px_nodes SET disabled = ?, updated_at = ? WHERE id = ?')->execute([$off ? 1 : 0, lnow(), $n['id']]);
        adminLog('px_node', ($off ? 'tắt' : 'bật') . " node #{$n['id']} {$n['name']}");
        out(['ok' => true]);

    case 'admin_px_node_probe':   // 2.19.0: Levals Pulse™ — kích hoạt kiểm toán tức thì đường ra & mở khoá Streaming/AI qua WebSocket
        requireAdmin(); requirePost();
        $targetId = (int)(input()['id'] ?? 0);
        if ($targetId > 0) {
            $n = pxNode($targetId);
            if (!$n) fail('Không có node này.', 404);
            if (!empty($n['parent_id'])) $targetId = (int)$n['parent_id'];
        }
        $wsRunning = false;
        $wsNodes = [];
        try {
            $wsRunning = \Illuminate\Support\Facades\Cache::has(\App\WebSocket\NodeWorker::HEARTBEAT_CACHE_KEY);
            $wsNodes = array_map('intval', (array)\Illuminate\Support\Facades\Cache::get('vpn:ws:nodes', []));
        } catch (\Throwable $e) {}
        if (!$wsRunning || !$wsNodes) {
            fail('Chưa có node nào đang nối WebSocket — node sẽ tự động kiểm toán định kỳ ở nền hoặc hãy bật WebSocket ở mục Kết nối & đăng ký.');
        }
        $targets = $targetId > 0 ? (in_array($targetId, $wsNodes, true) ? [$targetId] : []) : $wsNodes;
        if (!$targets) fail('Node này hiện chưa nối WebSocket (hoặc chạy bản < 0.34.0) — hãy chạy lvnode update trên VPS.');
        foreach ($targets as $nid) {
            try { \Illuminate\Support\Facades\Cache::put("ws:probe:{$nid}", 1, 60); } catch (\Throwable $e) {}
        }
        adminLog('px_node', 'quét mở khoá Levals Pulse™ cho ' . count($targets) . ' node');
        out(['ok' => true, 'queued' => $targets, 'count' => count($targets)]);

    case 'admin_px_node_update':   // 2.27.1: Levals FleetOTA™ v2 — tự nhận biết nhiều instance trên cùng 1 IP VPS, chỉ tải 1 lần mỗi VPS & đồng bộ tiến trình
        requireAdmin(); requirePost();
        $in = input();
        $latest = pxNodeLatestVersion(true);
        if (!empty($in['check_only'])) {
            out(['ok' => true, 'version' => $latest]);
        }
        if (!preg_match('/^\d+\.\d+\.\d+$/D', $latest)) fail('Không xác định được phiên bản levals-node mới nhất hợp lệ.');
        $targetId = (int)($in['id'] ?? 0);
        $rawAll = pxNodes();
        $rawById = array_column($rawAll, null, 'id');
        if ($targetId > 0) {
            $n = $rawById[$targetId] ?? null;
            if (!$n) fail('Không có node này.', 404);
            if (!empty($n['parent_id'])) $targetId = (int)$n['parent_id'];
        }
        $wsNodes = [];
        try { $wsNodes = array_map('intval', (array)\Illuminate\Support\Facades\Cache::get('vpn:ws:nodes', [])); } catch (\Throwable $e) {}
        $canSsh = !function_exists('vpnOwner') || vpnOwner();
        $winSec = max(300, 3 * pxIntervals()['pull_interval'] + 60);
        $forceUpdate = !empty($in['force']);
        $quiet = !empty($in['quiet']);   // 2.50: QuietUpdate — node ≥ 0.60 tự chờ giờ vắng khách mới cập nhật

        // Gom toàn bộ node gốc theo máy chủ vật lý (cùng IP thực node_ip4/node_ip6, host IP hoặc machine_id)
        $grouped = pxGroupNodesByVps($rawAll, true);
        $targetClusters = [];
        if ($targetId > 0) {
            $ck = $grouped['node_key'][$targetId] ?? ('node:' . $targetId);
            if (isset($grouped['clusters'][$ck])) {
                $targetClusters[$ck] = $grouped['clusters'][$ck];
            } elseif (isset($rawById[$targetId])) {
                $targetClusters[$ck] = ['key' => $ck, 'ip' => '', 'nodes' => [$rawById[$targetId]]];
            }
        } else {
            $targetClusters = $grouped['clusters'];
        }

        $queued = [];
        $channels = [];
        $vpsCount = 0;
        $sshDoneHosts = [];
        $sshErrors = [];
        $skippedNoChannel = [];

        foreach ($targetClusters as $ck => $cl) {
            $clusterNodes = $cl['nodes'];
            $vpsIp = (string)$cl['ip'];

            // Lọc các instance trên VPS này thực sự cần cập nhật
            $outdatedInCluster = [];
            foreach ($clusterNodes as $row) {
                $cur = trim((string)($row['node_ver'] ?? ''));
                if ($forceUpdate) {
                    $outdatedInCluster[] = $row;
                } elseif ($targetId === 0) {
                    if ($cur !== '' && version_compare($cur, $latest, '<')) {
                        $outdatedInCluster[] = $row;
                    }
                } else {
                    if ($cur === '' || version_compare($cur, $latest, '<')) {
                        $outdatedInCluster[] = $row;
                    }
                }
            }

            if (!$outdatedInCluster) {
                if ($targetId > 0) {
                    $tCur = trim((string)($rawById[$targetId]['node_ver'] ?? $latest));
                    fail("Node #{$targetId} đang chạy v{$tCur} (đã ở bản mới nhất v{$latest}).");
                }
                continue;
            }

            // Bầu 1 instance đại diện (Leader) có kênh kết nối tốt nhất trên VPS này để tải gói 1 lần duy nhất
            // (WS >= 0.38.0 ưu tiên cao nhất -> WS >= 0.36.0 -> HTTPS REST >= 0.38.0 -> dự phòng SSH)
            $leaderRow = null;
            $leaderChan = '';
            $bestScore = 0;
            if (empty($in['force_ssh'])) {
                foreach ($outdatedInCluster as $cand) {
                    $cid = (int)$cand['id'];
                    $cur = trim((string)($cand['node_ver'] ?? ''));
                    $inWs = in_array($cid, $wsNodes, true);
                    $lastSeenTs = !empty($cand['last_check_at']) ? strtotime($cand['last_check_at'] . ' UTC') : 0;
                    $isOnlineRest = $lastSeenTs > 0 && (time() - $lastSeenTs) <= $winSec;

                    $score = 0;
                    $chan = '';
                    if ($inWs && $cur !== '' && version_compare($cur, '0.38.0', '>=')) {
                        $score = 40;
                        $chan = 'ws';
                    } elseif ($inWs && $cur !== '' && version_compare($cur, '0.36.0', '>=')) {
                        $score = 30;
                        $chan = 'ws';
                    } elseif ($isOnlineRest && $cur !== '' && version_compare($cur, '0.38.0', '>=')) {
                        $score = 20;
                        $chan = 'rest';
                    }
                    if ($score > 0 && $cid === $targetId) {
                        $score += 1; // Ưu tiên chính node được bấm nếu đồng hạng kênh
                    }
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $leaderRow = $cand;
                        $leaderChan = $chan;
                    }
                }
            }

            if ($leaderRow !== null && $leaderChan !== '') {
                $leaderId = (int)$leaderRow['id'];
                $totalClusterOutdated = count($outdatedInCluster);
                $ipLabel = $vpsIp !== '' ? " ({$vpsIp})" : '';
                $multiSuffix = $totalClusterOutdated > 1
                    ? " — đại diện gộp {$totalClusterOutdated} instance cùng IP{$ipLabel}"
                    : '';

                $lq = $quiet && version_compare(trim((string)($leaderRow['node_ver'] ?? '')) ?: '0', '0.60.0', '>=');
                $send = $lq ? "$latest@quiet" : $latest;
                if ($lq) {
                    try { \Illuminate\Support\Facades\Cache::put("ws:update:{$leaderId}", $send, 180); } catch (\Throwable $e) {}
                    try { \Illuminate\Support\Facades\Cache::put("ota:rest:{$leaderId}", $send, 900); } catch (\Throwable $e) {}
                    $qh = is_array($leaderRow['metrics'] ?? null) ? ($leaderRow['metrics']['quiet_hour'] ?? null) : null;
                    pxNodeSetOtaMetric($leaderId, ['state' => 'scheduled', 'target' => $latest, 'progress' => 4, 'downloaded_bytes' => 0, 'total_bytes' => 0,
                        'message' => "Hẹn cập nhật v{$latest} vào giờ vắng khách" . ($qh !== null ? sprintf(' (~%02d:00 UTC)', (int)$qh) : '') . " — chậm nhất 24 giờ{$multiSuffix}", 'at' => time()]);
                } elseif ($leaderChan === 'ws') {
                    try { \Illuminate\Support\Facades\Cache::put("ws:update:{$leaderId}", $latest, 180); } catch (\Throwable $e) {}
                    try { \Illuminate\Support\Facades\Cache::put("ota:rest:{$leaderId}", $latest, 900); } catch (\Throwable $e) {}
                    pxNodeSetOtaMetric($leaderId, [
                        'state' => 'queued',
                        'target' => $latest,
                        'progress' => 4,
                        'downloaded_bytes' => 0,
                        'total_bytes' => 0,
                        'message' => "Đã gửi lệnh OTA v{$latest} qua WebSocket{$multiSuffix}…",
                        'at' => time(),
                    ]);
                } else {
                    try { \Illuminate\Support\Facades\Cache::put("ota:rest:{$leaderId}", $latest, 900); } catch (\Throwable $e) {}
                    pxNodeSetOtaMetric($leaderId, [
                        'state' => 'queued',
                        'target' => $latest,
                        'progress' => 4,
                        'downloaded_bytes' => 0,
                        'total_bytes' => 0,
                        'message' => "Đã xếp hàng OTA v{$latest} qua HTTPS REST{$multiSuffix}…",
                        'at' => time(),
                    ]);
                }
                $queued[] = $leaderId;
                $channels[$leaderId] = $leaderChan;
                $vpsCount++;

                // Các instance anh em trên cùng 1 IP VPS: không phát lệnh tải trùng, chỉ gắn cờ đồng bộ theo Leader!
                foreach ($outdatedInCluster as $sib) {
                    $sid = (int)$sib['id'];
                    if ($sid === $leaderId) continue;
                    try { \Illuminate\Support\Facades\Cache::forget("ws:update:{$sid}"); } catch (\Throwable $e) {}
                    try { \Illuminate\Support\Facades\Cache::forget("ota:rest:{$sid}"); } catch (\Throwable $e) {}
                    pxNodeSetOtaMetric($sid, [
                        'state' => 'queued',
                        'target' => $latest,
                        'progress' => 4,
                        'downloaded_bytes' => 0,
                        'total_bytes' => 0,
                        'leader_id' => $leaderId,
                        'message' => "Đồng bộ cùng IP{$ipLabel} theo node #{$leaderId} (tải 1 lần cho cả VPS)…",
                        'at' => time(),
                    ]);
                    $queued[] = $sid;
                    $channels[$sid] = 'shared-' . $leaderChan;
                }
                continue;
            }

            // Dự phòng tự động qua SSH (SshBridge) cho cả cụm VPS (tìm thông tin SSH trên bất kỳ instance nào cùng IP)
            $primaryCand = $outdatedInCluster[0];
            $creds = $canSsh ? pxNodeFindSshCreds($primaryCand, $clusterNodes) : null;
            if ($creds) {
                $hostKey = strtolower($creds['host']) . ':' . (int)$creds['port'];
                if (!isset($sshDoneHosts[$hostKey])) {
                    try {
                        $ssh = \App\WebSocket\SshBridge::connectAndLogin($creds, 8);
                        $ssh->setTimeout(10);
                        $safeVer = escapeshellarg($latest);
                        $sudo = ($creds['user'] === 'root') ? '' : 'sudo -n ';
                        $cmd = "{$sudo}nohup sh -c '/usr/local/bin/lvnode self-update >/dev/null 2>&1 || true; LEVALS_NO_REAP=1 /usr/local/bin/lvnode update {$safeVer}' >/tmp/lvnode-ota.log 2>&1 </dev/null & echo LEVALS_SSH_OTA_OK";
                        $outSsh = (string)$ssh->exec($cmd);
                        try { $ssh->disconnect(); } catch (\Throwable $e2) {}
                        if (!str_contains($outSsh, 'LEVALS_SSH_OTA_OK')) {
                            throw new \RuntimeException('Không khởi chạy được tiến trình nền lvnode trên VPS.');
                        }
                        $sshDoneHosts[$hostKey] = true;
                        $vpsCount++;
                    } catch (\Throwable $e) {
                        $sshDoneHosts[$hostKey] = false;
                        $pid = (int)$primaryCand['id'];
                        $sshErrors[] = "#{$pid} ({$primaryCand['name']}): " . $e->getMessage();
                        continue;
                    }
                }
                if ($sshDoneHosts[$hostKey] === true) {
                    $leaderId = (int)$primaryCand['id'];
                    $ipLabel = $vpsIp !== '' ? " ({$vpsIp})" : '';
                    foreach ($outdatedInCluster as $idx => $sib) {
                        $sid = (int)$sib['id'];
                        pxNodeSetOtaMetric($sid, [
                            'state' => 'downloading',
                            'target' => $latest,
                            'progress' => 20,
                            'downloaded_bytes' => 0,
                            'total_bytes' => 0,
                            'leader_id' => $idx === 0 ? 0 : $leaderId,
                            'message' => $idx === 0
                                ? "Đã kích hoạt lvnode update v{$latest} từ xa qua SSH{$ipLabel}…"
                                : "Đồng bộ cùng IP{$ipLabel} qua tiến trình SSH của node #{$leaderId}…",
                            'at' => time(),
                        ]);
                        $queued[] = $sid;
                        $channels[$sid] = $idx === 0 ? 'ssh' : 'shared-ssh';
                    }
                }
                continue;
            }

            foreach ($outdatedInCluster as $miss) {
                $mid = (int)$miss['id'];
                $mCur = trim((string)($miss['node_ver'] ?? ''));
                $skippedNoChannel[] = "#{$mid} ({$miss['name']}" . ($mCur !== '' ? " v{$mCur}" : '') . ')';
            }
        }

        if (!$queued) {
            if ($sshErrors) {
                fail('Cập nhật dự phòng qua SSH thất bại: ' . implode(' · ', $sshErrors));
            }
            if ($skippedNoChannel) {
                fail('Không gửi được lệnh OTA cho ' . implode(', ', array_slice($skippedNoChannel, 0, 4)) . ' — node chưa nối WebSocket (hoặc chạy bản < 0.36.0) và chưa lưu thông tin đăng nhập SSH trong mục Máy / Terminal SSH.');
            }
            fail('Tất cả node đều đang ở phiên bản mới nhất (v' . $latest . ').');
        }
        $deduped = max(0, count($queued) - $vpsCount);
        adminLog('px_node', "cập nhật từ xa levals-node v{$latest} cho " . count($queued) . " instance / {$vpsCount} VPS (" . implode(',', array_unique(array_values($channels))) . ')');
        out([
            'ok' => true,
            'queued' => $queued,
            'channels' => $channels,
            'count' => count($queued),
            'vps_count' => $vpsCount,
            'deduped_instances' => $deduped,
            'version' => $latest,
            'skipped' => $skippedNoChannel,
            'ssh_errors' => $sshErrors,
        ]);

    case 'admin_px_node_unlock_tags':   // 2.19.0: Levals Pulse™ — đồng bộ tự động nhãn mở khoá (ChatGPT, Netflix, TikTok…) vào thẻ của node trên cổng khách
        requireAdmin(); requirePost();
        $targetId = (int)(input()['id'] ?? 0);
        $managedLower = ['chatgpt', 'netflix', 'netflix orig', 'youtube', 'tiktok', 'claude', 'gemini', 'prime video', 'disney+'];
        $labelMap = PX_UNLOCK_LABELS;
        $all = pxNodes();
        $byId = array_column($all, null, 'id');
        $updated = 0;
        $stmt = db()->prepare('UPDATE px_nodes SET tags = ?, updated_at = ? WHERE id = ?');
        foreach ($all as $n) {
            if ($targetId > 0 && (int)$n['id'] !== $targetId) continue;
            $src = !empty($n['parent_id']) && isset($byId[$n['parent_id']]) ? $byId[$n['parent_id']] : $n;
            $svcs = $src['metrics']['unlock']['services'] ?? null;
            if (!is_array($svcs) || !$svcs) continue;
            $keep = array_values(array_filter((array)($n['tags'] ?? []), fn($t) => !in_array(mb_strtolower(trim((string)$t)), $managedLower, true)));
            $auto = [];
            foreach ($labelMap as $sk => $lbl) {
                $st = (string)($svcs[$sk]['status'] ?? '');
                if ($st === 'ok') $auto[] = $lbl;
                elseif ($sk === 'netflix' && $st === 'originals') $auto[] = 'Netflix Orig';
            }
            $merged = array_values(array_unique(array_merge($keep, $auto)));
            $stmt->execute([json_encode($merged, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), lnow(), $n['id']]);
            $updated++;
        }
        if ($targetId > 0 && !$updated) fail('Node này chưa có dữ liệu kiểm toán mở khoá — hãy bấm Quét ngay trước.');
        adminLog('px_node', "đồng bộ nhãn mở khoá cho $updated node");
        out(['ok' => true, 'updated' => $updated]);

    case 'admin_px_node_reset':   // 11.27: đặt lại lưu lượng của node (như server/manage/resetTraffic của Xboard)
        requireAdmin(); requirePost();
        $n = pxNode(int_in('id')); if (!$n) fail('Không có node này.', 404);
        db()->prepare('UPDATE px_nodes SET u = 0, d = 0, updated_at = ? WHERE id = ?')->execute([lnow(), $n['id']]);
        adminLog('px_node', "đặt lại lưu lượng node #{$n['id']} {$n['name']}");
        out(['ok' => true]);

    case 'admin_px_node_batch':   // 11.27: thao tác hàng loạt (batchUpdate / batchDelete / batchResetTraffic của Xboard)
        requireAdmin(); requirePost(); $in = input();
        $ids = array_values(array_unique(array_filter(array_map('intval', (array)($in['ids'] ?? [])))));
        if (!$ids) fail('Chọn ít nhất một node.');
        $op = (string)($in['op'] ?? ''); $all = array_column(pxNodes(), null, 'id'); $ids = array_values(array_filter($ids, fn($i) => isset($all[$i])));
        $ph = implode(',', array_fill(0, count($ids), '?'));
        switch ($op) {
            case 'show': case 'hide': db()->prepare("UPDATE px_nodes SET show_node = ?, updated_at = ? WHERE id IN ($ph)")->execute([$op === 'show' ? 1 : 0, lnow(), ...$ids]); break;
            case 'disable': case 'enable': db()->prepare("UPDATE px_nodes SET disabled = ?, updated_at = ? WHERE id IN ($ph)")->execute([$op === 'disable' ? 1 : 0, lnow(), ...$ids]); break;   // 11.50
            case 'reset': db()->prepare("UPDATE px_nodes SET u = 0, d = 0, updated_at = ? WHERE id IN ($ph)")->execute([lnow(), ...$ids]); break;
            case 'rate': $r = max(0, min(100, (float)($in['value'] ?? 1))); db()->prepare("UPDATE px_nodes SET rate = ?, updated_at = ? WHERE id IN ($ph) AND parent_id IS NULL")->execute([$r, lnow(), ...$ids]); break;
            case 'groups': $g = json_encode(array_values(array_map('intval', (array)($in['value'] ?? [])))); db()->prepare("UPDATE px_nodes SET group_ids = ?, updated_at = ? WHERE id IN ($ph)")->execute([$g, lnow(), ...$ids]); break;
            case 'delete':
                foreach ($ids as $i) { $kids = array_filter($all, fn($c) => $c['parent_id'] === $i && !in_array($c['id'], $ids, true)); if ($kids) fail('Node "' . $all[$i]['name'] . '" còn node trung chuyển trỏ về (' . implode(', ', array_column($kids, 'name')) . ') — chọn luôn các node đó hoặc đổi cha trước.'); }
                foreach ($ids as $i) if (isset($all[$i])) pxTombMake($all[$i]);   // 11.53
                db()->prepare("DELETE FROM px_nodes WHERE id IN ($ph)")->execute($ids); db()->prepare("DELETE FROM px_alive WHERE node_id IN ($ph)")->execute($ids); break;
            default: fail('Thao tác không hợp lệ.');
        }
        adminLog('px_node', "hàng loạt ($op): " . implode(', ', array_map(fn($i) => '#' . $i, $ids)));
        out(['ok' => true, 'count' => count($ids)]);

    case 'admin_px_ech_key':   // 11.27: tạo cặp khoá ECH (X25519) như server/manage/generateEchKey của Xboard
        requireAdmin(); requirePost();
        $pub = strtolower(trim(lstr('public_name', 253))) ?: 'ech.example.com';
        if (!preg_match('/^[a-z0-9.-]{1,253}$/D', $pub)) fail('Tên miền công khai (public name) không hợp lệ.');
        if (!function_exists('sodium_crypto_scalarmult_base')) fail('Máy chủ thiếu tiện ích sodium của PHP.', 500);
        out(pxEchKeys($pub));

    case 'admin_px_ddns_test':   // 2.4.0: thử Key / Secret (liệt kê tên miền trong tài khoản, không ghi gì)
        requireAdmin(); requirePost();
        try { $z = pxDdnsProvider()->test(); out(['ok' => true, 'zones' => array_slice($z, 0, 50), 'count' => count($z)]); } catch (Throwable $e) { fail(mb_substr($e->getMessage(), 0, 400)); }
    case 'admin_px_ddns_sync':   // 2.4.0: đồng bộ DDNS một node ngay
        requireAdmin(); requirePost();
        $n = pxNode(int_in('id')); if (!$n) fail('Không có node này.', 404);
        $st = pxDdnsRun($n); $all = pxNodes();
        out(['ok' => $st['err'] === null, 'state' => $st, 'node' => pxNodeOut(pxNode($n['id']), array_column($all, null, 'id'))]);
    case 'admin_px_node_del':
        requireAdmin(); requirePost();
        $n = pxNode(int_in('id')); if (!$n) fail('Không có node này.', 404);
        $kids = array_filter(pxNodes(), fn($c) => $c['parent_id'] === $n['id']);
        if ($kids) fail('Node này còn ' . count($kids) . ' node trung chuyển trỏ về (' . implode(', ', array_column($kids, 'name')) . ') — xoá hoặc đổi cha cho chúng trước.');
        // 11.53: node từng kết nối → giữ bia mộ (cấu hình tối thiểu: không outbound / quy tắc riêng, không người dùng) để máy không sập các node chạy chung
        pxDdnsForget($n);   // 2.4.0: xoá bản ghi DDNS web đã tạo
        pxTombMake($n);
        db()->prepare('DELETE FROM px_nodes WHERE id = ?')->execute([$n['id']]); db()->prepare('DELETE FROM px_alive WHERE node_id = ?')->execute([$n['id']]);
        adminLog('px_node', "xoá node #{$n['id']} {$n['name']}");
        out(['ok' => true]);

    case 'admin_px_reality_keys':
        requireAdmin();
        $priv = random_bytes(32); $priv[0] = chr(ord($priv[0]) & 248); $priv[31] = chr((ord($priv[31]) & 127) | 64);
        $pub = sodium_crypto_scalarmult_base($priv);
        $b64 = fn($b) => rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
        out(['private_key' => $b64($priv), 'public_key' => $b64($pub), 'short_id' => bin2hex(random_bytes(random_int(2, 8)))]);

    case 'admin_px_vless_enc_keys':
        requireAdmin(); requirePost();
        if (!function_exists('sodium_crypto_scalarmult_base')) fail('Máy chủ thiếu tiện ích sodium của PHP.', 500);
        $in = input();
        out(pxVlessEncGenerate((string)($in['mode'] ?? 'native'), (string)($in['rtt'] ?? '0rtt'), (string)($in['auth'] ?? 'mlkem768'), (int)($in['lifetime'] ?? 600)));

    case 'admin_px_group_save':
        requireAdmin(); requirePost();
        $name = trim(lstr('name', 60)); if ($name === '') fail('Nhập tên nhóm.');
        if ($id = int_in('id')) db()->prepare('UPDATE px_groups SET name = ? WHERE id = ?')->execute([$name, $id]);
        else db()->prepare('INSERT INTO px_groups (name, created_at) VALUES (?,?)')->execute([$name, lnow()]);
        out(['ok' => true]);
    case 'admin_px_group_del':
        requireAdmin(); requirePost();
        $id = int_in('id');
        db()->prepare('DELETE FROM px_groups WHERE id = ?')->execute([$id]); db()->prepare('UPDATE px_users SET group_id = NULL WHERE group_id = ?')->execute([$id]);
        foreach (pxNodes() as $n) if (in_array($id, $n['group_ids'], true)) db()->prepare('UPDATE px_nodes SET group_ids = ? WHERE id = ?')->execute([json_encode(array_values(array_diff($n['group_ids'], [$id]))), $n['id']]);
        out(['ok' => true]);

    case 'admin_px_route_save':
        requireAdmin(); requirePost();
        $rem = trim(lstr('remarks', 80)); if ($rem === '') fail('Nhập tên quy tắc.');
        $act = (string)(input()['action'] ?? ''); if (!in_array($act, ['allow', 'block', 'direct', 'dns', 'proxy'], true)) fail('Hành động không hợp lệ.');
        $m = input()['match'] ?? []; if (is_string($m)) $m = preg_split('/[\r\n,]+/', $m);
        $m = array_values(array_filter(array_map(fn($x) => trim((string)$x), (array)$m))); if (!$m) fail('Nhập ít nhất một điều kiện khớp.');
        $val = trim(lstr('action_value', 255));
        if ($act === 'proxy' && $val === '') fail('Chọn outbound cho quy tắc này.');
        if ($id = int_in('id')) db()->prepare('UPDATE px_routes SET remarks = ?, match_list = ?, action = ?, action_value = ? WHERE id = ?')->execute([$rem, json_encode($m), $act, $val ?: null, $id]);
        else db()->prepare('INSERT INTO px_routes (remarks, match_list, action, action_value, created_at) VALUES (?,?,?,?,?)')->execute([$rem, json_encode($m), $act, $val ?: null, lnow()]);
        out(['ok' => true]);
    case 'admin_px_route_del':
        requireAdmin(); requirePost();
        $id = int_in('id'); db()->prepare('DELETE FROM px_routes WHERE id = ?')->execute([$id]);
        foreach (pxNodes() as $n) if (in_array($id, $n['route_ids'], true)) db()->prepare('UPDATE px_nodes SET route_ids = ? WHERE id = ?')->execute([json_encode(array_values(array_diff($n['route_ids'], [$id]))), $n['id']]);
        out(['ok' => true]);

    case 'admin_px_user_save':
        requireAdmin(); requirePost();
        $in = input(); $id = (int)($in['id'] ?? 0);
        $name = trim(lstr('name', 80)); if ($name === '') fail('Nhập tên người dùng.');
        $gid = (int)($in['group_id'] ?? 0) ?: null;
        $gb = (float)($in['transfer_gb'] ?? 0); $te = $gb > 0 ? (int)round($gb * 1073741824) : 0;
        $exp = !empty($in['expired_at']) ? fromIso((string)$in['expired_at']) : null;
        $vals = [$name, $gid, $te, $exp, max(0, (int)($in['speed_limit'] ?? 0)), max(0, (int)($in['device_limit'] ?? 0)), max(0, (int)($in['tcp_limit'] ?? 0)), max(0, min(28, (int)($in['reset_day'] ?? 0))), !empty($in['enabled']) ? 1 : 0, trim(lstr('note', 300)) ?: null, lnow()];
        if ($id) { db()->prepare('UPDATE px_users SET name=?, group_id=?, transfer_enable=?, expired_at=?, speed_limit=?, device_limit=?, tcp_limit=?, reset_day=?, enabled=?, note=?, updated_at=? WHERE id = ?')->execute([...$vals, $id]); adminLog('px_user', "sửa người dùng proxy #$id $name"); }
        else {
            $uuid = !empty($in['uuid']) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', (string)$in['uuid']) ? strtolower((string)$in['uuid']) : pxUuid();
            db()->prepare('INSERT INTO px_users (name, group_id, transfer_enable, expired_at, speed_limit, device_limit, tcp_limit, reset_day, enabled, note, updated_at, uuid, token, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([...$vals, $uuid, bin2hex(random_bytes(16)), lnow()]);
            $id = (int)db()->lastInsertId(); adminLog('px_user', "thêm người dùng proxy #$id $name");
        }
        if (array_key_exists('adblock', $in) && function_exists('insCol') && insCol('px_users', 'adblock')) {   // 2.49: AdShield
            db()->prepare('UPDATE px_users SET adblock = ? WHERE id = ?')->execute([!empty($in['adblock']) ? 1 : 0, $id]);
            if (function_exists('pxUsersBump')) pxUsersBump();
        }
        out(['ok' => true, 'id' => $id, 'users' => pxUsersOut()]);

    case 'admin_px_user_action':
        requireAdmin(); requirePost();
        $id = int_in('id'); $what = (string)(input()['what'] ?? '');
        $s = db()->prepare('SELECT * FROM px_users WHERE id = ?'); $s->execute([$id]); $u = $s->fetch(); if (!$u) fail('Không có người dùng này.', 404);
        match ($what) {
            'reset_traffic' => (function () use ($id) { pxResetLog($id, 'manual'); return db()->prepare('UPDATE px_users SET u = 0, d = 0, last_reset_at = ?, reset_count = reset_count + 1 WHERE id = ?')->execute([lnow(), $id]); })(),
            'reset_uuid' => db()->prepare('UPDATE px_users SET uuid = ?, updated_at = ? WHERE id = ?')->execute([pxUuid(), lnow(), $id]),
            'reset_token' => db()->prepare('UPDATE px_users SET token = ?, updated_at = ? WHERE id = ?')->execute([bin2hex(random_bytes(16)), lnow(), $id]),
            'toggle' => db()->prepare('UPDATE px_users SET enabled = 1 - enabled, updated_at = ? WHERE id = ?')->execute([lnow(), $id]),
            'delete' => (function () use ($id) { db()->prepare('DELETE FROM px_users WHERE id = ?')->execute([$id]); db()->prepare('DELETE FROM px_tpl_user WHERE px_user_id = ?')->execute([$id]); db()->prepare('DELETE FROM px_alive WHERE user_id = ?')->execute([$id]); })(),
            default => fail('Thao tác không hợp lệ.'),
        };
        adminLog('px_user', "$what #$id {$u['name']}");
        out(['ok' => true, 'users' => pxUsersOut()]);

    case 'admin_px_user_links':
        requireAdmin(); session_write_close_compat();
        $s = db()->prepare('SELECT * FROM px_users WHERE id = ?'); $s->execute([int_in('id')]); $u = $s->fetch(); if (!$u) fail('Không có người dùng này.', 404);
        $u = pxUserRow($u);
        $sub = pxSubUrl($u['token']);
        out(['sub' => $sub, 'clash' => $sub . '&flag=clash', 'singbox' => $sub . '&flag=singbox',
            'links' => array_map(fn($n) => ['node' => $n['name'], 'type' => $n['type'], 'link' => pxLink($n)], pxUserServers($u))]);

    case 'admin_px_tpl':   // 11.37: mẫu đang dùng cho 1 app (chung hoặc của 1 khách) + danh sách khách có mẫu riêng
        requireAdmin(); session_write_close_compat();
        if (isset($_GET['q'])) {   // tìm khách để sửa mẫu riêng: theo email cổng khách, tên người dùng proxy hoặc #id
            $q = trim(mb_substr((string)$_GET['q'], 0, 60)); $like = '%' . str_replace(['%', '_'], '', $q) . '%';
            $hasPt = function_exists('ptOn');
            $sql = 'SELECT u.id, u.name' . ($hasPt ? ', a.email' : ', NULL AS email') . ' FROM px_users u' . ($hasPt ? ' LEFT JOIN pt_accounts a ON a.px_user_id = u.id' : '')
                . ' WHERE u.name LIKE ?' . ($hasPt ? ' OR a.email LIKE ?' : '') . (ctype_digit(ltrim($q, '#')) && $q !== '' ? ' OR u.id = ' . (int)ltrim($q, '#') : '') . ' ORDER BY u.id DESC LIMIT 12';
            $st = db()->prepare($sql); $st->execute($hasPt ? [$like, $like] : [$like]);
            out(['users' => array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['email'] ?: ($r['name'] ?: '#' . $r['id']), 'sub' => $r['email'] && $r['name'] && $r['name'] !== $r['email'] ? $r['name'] : null], $st->fetchAll())]);
        }
        $app = (string)($_GET['app'] ?? 'clashmeta'); if (!in_array($app, PX_TPL_NAMES, true)) fail('App không hợp lệ.');
        $uid = (int)($_GET['user_id'] ?? 0); $def = (string)xb_default_template($app); $glob = trim((string)setting('px_tpl_full_' . $app, ''));
        $own = null;
        if ($uid) { $q = db()->prepare('SELECT content, note, updated_at FROM px_tpl_user WHERE px_user_id = ? AND app = ?'); $q->execute([$uid, $app]); $own = $q->fetch() ?: null; }
        $list = db()->query('SELECT t.px_user_id, t.app, t.note, t.updated_at, u.name, u.token FROM px_tpl_user t LEFT JOIN px_users u ON u.id = t.px_user_id ORDER BY t.updated_at DESC LIMIT 500')->fetchAll();
        $em = [];
        if ($list && function_exists('ptOn')) { $ids = array_unique(array_map(fn($r) => (int)$r['px_user_id'], $list)); $q = db()->query('SELECT px_user_id, email FROM pt_accounts WHERE px_user_id IN (' . implode(',', $ids) . ')'); foreach ($q as $r) $em[(int)$r['px_user_id']] = $r['email']; }
        // 2.1.3/2.1.5: mẫu Meta Verified (Facebook… đi node Mỹ) cho Surge, Clash Meta, Clash cũ, Stash, Surfboard
        $mf = ['surge' => 'meta.surge.conf', 'clashmeta' => 'meta.clash.yaml', 'clash' => 'meta.clash-legacy.yaml', 'stash' => 'meta.stash.yaml', 'surfboard' => 'meta.surfboard.conf'][$app] ?? null;
        $meta = $mf && is_file(resource_path('xb-rules/' . $mf)) ? (string)file_get_contents(resource_path('xb-rules/' . $mf)) : null;
        out(['app' => $app, 'default' => $def, 'meta' => $meta, 'global' => $glob !== '' ? $glob : null, 'user' => $own ? ['content' => $own['content'], 'note' => $own['note'], 'updated_at' => iso($own['updated_at'])] : null,
            'overrides' => array_map(fn($r) => ['user_id' => (int)$r['px_user_id'], 'app' => $r['app'], 'note' => $r['note'], 'updated_at' => iso($r['updated_at']), 'name' => $em[(int)$r['px_user_id']] ?? ($r['name'] ?: ('#' . $r['px_user_id']))], $list)]);

    case 'admin_px_tpl_save':   // 11.37: lưu mẫu — user_id = 0 → áp dụng cho mọi khách; > 0 → riêng khách đó. content trống = bỏ mẫu (về mẫu chung / mặc định)
        requireAdmin(); requirePost(); $in = input();
        $app = (string)($in['app'] ?? ''); if (!in_array($app, PX_TPL_NAMES, true)) fail('App không hợp lệ.');
        $uid = (int)($in['user_id'] ?? 0); $v = str_replace("\r\n", "\n", (string)($in['content'] ?? ''));
        if (strlen($v) > 500000) fail('Mẫu quá dài (tối đa 500 KB).');
        if (trim($v) !== '') pxTplValidate($app, $v);
        if ($uid > 0) {
            $q = db()->prepare('SELECT id, name FROM px_users WHERE id = ?'); $q->execute([$uid]); $pu = $q->fetch(); if (!$pu) fail('Không có khách này.', 404);
            db()->prepare('DELETE FROM px_tpl_user WHERE px_user_id = ? AND app = ?')->execute([$uid, $app]);
            if (trim($v) !== '') db()->prepare('INSERT INTO px_tpl_user (px_user_id, app, content, note, updated_at) VALUES (?,?,?,?,?)')->execute([$uid, $app, $v, mb_substr(trim((string)($in['note'] ?? '')), 0, 120) ?: null, lnow()]);
            adminLog('px_tpl', (trim($v) === '' ? 'bỏ mẫu riêng ' : 'lưu mẫu riêng ') . "$app cho khách #$uid");
        } else {
            if (trim($v) === trim((string)xb_default_template($app))) $v = '';
            setSetting('px_tpl_full_' . $app, $v);
            if (!empty($in['reset_users'])) { $d = db()->prepare('DELETE FROM px_tpl_user WHERE app = ?'); $d->execute([$app]); }   // áp cho tất cả: xoá luôn mẫu riêng
            adminLog('px_tpl', ($v === '' ? 'dùng mẫu mặc định ' : 'lưu mẫu chung ') . $app . (!empty($in['reset_users']) ? ' (xoá mẫu riêng của khách)' : ''));
        }
        out(['ok' => true]);

    case 'admin_px_tpl_preview':   // 11.37: dựng thử nội dung đăng ký của 1 khách với mẫu đang sửa (chưa lưu)
        requireAdmin(); requirePost(); session_write_close_compat(); $in = input();
        $app = (string)($in['app'] ?? ''); if (!in_array($app, PX_TPL_NAMES, true)) fail('App không hợp lệ.');
        $uid = (int)($in['user_id'] ?? 0);
        $q = $uid ? db()->prepare('SELECT * FROM px_users WHERE id = ?') : db()->prepare('SELECT * FROM px_users WHERE enabled = 1 ORDER BY id LIMIT 1');
        $q->execute($uid ? [$uid] : []); $pu = $q->fetch(); if (!$pu) fail('Chưa có khách nào để xem trước.', 404);
        $v = str_replace("\r\n", "\n", (string)($in['content'] ?? '')); $err = null;
        if (trim($v) !== '') { try { pxTplValidate($app, $v); } catch (\App\Core\ApiResponse $e) { $ej = json_decode((string)$e->response->getContent(), true); $err = is_array($ej['error'] ?? null) ? ($ej['error']['message'] ?? 'Mẫu không hợp lệ') : ($ej['error'] ?? 'Mẫu không hợp lệ'); } }
        $ua = ['clashmeta' => 'mihomo/1.19.15', 'clash' => 'clash/1.18', 'stash' => 'Stash/3.1.0', 'singbox' => 'sing-box 1.12.0', 'surge' => 'Surge iOS/3195', 'surfboard' => 'Surfboard/2.24'][$app];
        $bak = [$_SERVER['HTTP_USER_AGENT'] ?? null, $_GET];
        $_SERVER['HTTP_USER_AGENT'] = $ua; $_GET = []; $GLOBALS['__xb_tpl_draft'] = [$app => trim($v) !== '' ? $v : null];
        try { $res = pxSubBuild($pu); $body = (string)$res->getContent(); }
        catch (\Throwable $e) { $body = ''; $err = $err ?: $e->getMessage(); }
        finally { $_SERVER['HTTP_USER_AGENT'] = $bak[0]; $_GET = $bak[1]; unset($GLOBALS['__xb_tpl_draft']); }
        $em = null; if (function_exists('ptOn')) { $q = db()->prepare('SELECT email FROM pt_accounts WHERE px_user_id = ?'); $q->execute([$pu['id']]); $em = $q->fetchColumn() ?: null; }
        out(['ok' => $err === null, 'error' => $err, 'user' => ['id' => (int)$pu['id'], 'name' => $em ?: $pu['name']], 'ua' => $ua, 'bytes' => strlen($body), 'content' => mb_substr($body, 0, 400000)]);

    case 'admin_px_settings':
        requireAdmin(); requirePost();
        $in = input();
        if (!empty($in['regen_token'])) { setSetting('px_token', bin2hex(random_bytes(16))); adminLog('px_settings', 'đổi token node'); }
        foreach (['push_interval' => 'px_push', 'pull_interval' => 'px_pull'] as $k => $s) if (isset($in[$k])) setSetting($s, (string)max(10, min(3600, (int)$in[$k])));
        if (array_key_exists('sub_url', $in)) {
            $list = array_values(array_filter(array_map(fn($x) => rtrim(trim($x), '/'), preg_split('/[,\n]+/', (string)$in['sub_url']))));
            foreach ($list as $v) if (!preg_match('#^https?://[a-z0-9.\-\[\]]+(:\d+)?$#iD', $v)) fail('Mỗi tên miền link đăng ký phải dạng https://ten-mien (nhiều tên miền ngăn bằng dấu phẩy)');
            setSetting('px_sub_url', implode(',', $list));
        }
        if (array_key_exists('ws_on', $in)) setSetting('px_ws_on', !empty($in['ws_on']) ? '1' : '0');
        if (array_key_exists('ws_url', $in)) { $v = trim((string)$in['ws_url']); if ($v !== '' && !preg_match('#^wss?://[a-z0-9.\-]+(:\d+)?(/[^\s]*)?$#iD', $v)) fail('Địa chỉ WebSocket phải dạng wss://ten-mien/ws'); setSetting('px_ws_url', $v); }
        $pushNodeCfg = false;
        if (array_key_exists('block_quic', $in)) { setSetting('px_block_quic', !empty($in['block_quic']) ? '1' : '0'); $pushNodeCfg = true; }
        if (array_key_exists('sniffing', $in)) { setSetting('px_sniffing', !empty($in['sniffing']) ? '1' : '0'); $pushNodeCfg = true; }
        if (array_key_exists('sniff_route_only', $in)) { setSetting('px_sniff_route_only', !empty($in['sniff_route_only']) ? '1' : '0'); $pushNodeCfg = true; }
        if (array_key_exists('desync_mode', $in)) {
            $dm = strtolower(trim((string)$in['desync_mode']));
            if (!in_array($dm, ['off', 'tls-record', 'tcp-sni', 'adaptive'], true)) fail('Chế độ chống chặn SNI/DPI không hợp lệ.');
            setSetting('px_desync_mode', $dm); $pushNodeCfg = true;
        }
        if (array_key_exists('desync_delay_ms', $in)) { setSetting('px_desync_delay', (string)max(0, min(50, (int)$in['desync_delay_ms']))); $pushNodeCfg = true; }
        if (array_key_exists('unlock_probe', $in)) { setSetting('px_unlock_probe', !empty($in['unlock_probe']) ? '1' : '0'); $pushNodeCfg = true; }
        if ($pushNodeCfg) {
            try { foreach ((array)\Illuminate\Support\Facades\Cache::get('vpn:ws:nodes', []) as $wn) \App\Services\NodeSyncService::notifyConfigUpdated((int)$wn); } catch (\Throwable $e) {}
        }
        if (array_key_exists('ddns_mode', $in)) {   // 2.4.0: DDNS — nhà cung cấp + Key / Secret (Secret trả về dạng che)
            $m = (string)$in['ddns_mode']; if ($m !== '' && !in_array($m, array_column(\App\Ddns\Ddns::list(), 'key'), true)) fail('Nhà cung cấp DNS không hợp lệ.');
            if ($m !== setting('px_ddns_mode', '')) adminLog('ddns', 'đổi nhà cung cấp DNS: ' . ($m ?: 'tắt'));
            setSetting('px_ddns_mode', $m);
        }
        if (array_key_exists('ddns_key', $in)) setSetting('px_ddns_key', mb_substr(trim((string)$in['ddns_key']), 0, 500));
        if (array_key_exists('ddns_secret', $in) && (string)$in['ddns_secret'] !== '••••••') { setSetting('px_ddns_secret', mb_substr(trim((string)$in['ddns_secret']), 0, 8000)); adminLog('ddns', 'đổi DNS Secret'); }
        if (array_key_exists('sub_path', $in)) {
            $p = strtolower(trim((string)$in['sub_path'], '/ '));
            if ($p !== '' && (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', $p) || in_array($p, ['api', 'assets', 'fonts', 'icons', 'clients', 'brand', 'up', 'robots.txt', 'sitemap.xml', adminPath(), ptPath()], true))) fail('Đường dẫn link đăng ký chỉ gồm chữ thường, số, - _ (tối đa 32 ký tự) và không trùng đường dẫn có sẵn.');
            setSetting('px_sub_path', $p);
        }
        if (array_key_exists('sub_title', $in)) setSetting('px_sub_title', trim(lstr('sub_title', 40)));
        if (array_key_exists('panel_url', $in)) { $v = rtrim(trim((string)$in['panel_url']), '/'); if ($v !== '' && !preg_match('#^https?://[^\s/]+$#D', $v)) fail('Địa chỉ panel phải dạng https://ten-mien (không có đường dẫn phía sau).'); setSetting('px_panel_url', $v); }
        if (array_key_exists('proto_prefix', $in)) setSetting('px_proto_prefix', !empty($in['proto_prefix']) ? '1' : '0');
        if (array_key_exists('off_alert', $in)) setSetting('px_off_alert', !empty($in['off_alert']) ? '1' : '0');
        if (array_key_exists('flag_name', $in)) setSetting('px_flag_name', !empty($in['flag_name']) ? '1' : '0');   // 11.32
        if (array_key_exists('sub_smart', $in)) setSetting('px_sub_smart', !empty($in['sub_smart']) ? '1' : '0');   // SmartSub
        if (array_key_exists('sub_dead_sec', $in)) setSetting('px_sub_dead_sec', (string)max(60, min(3600, (int)$in['sub_dead_sec'])));
        if (array_key_exists('fraud_auto', $in)) setSetting('px_fraud_auto', !empty($in['fraud_auto']) ? '1' : '0');   // AntiFraud auto-action
        if (array_key_exists('fraud_auto_min', $in)) setSetting('px_fraud_auto_min', (string)max(40, min(100, (int)$in['fraud_auto_min'])));
        if (array_key_exists('sni_spread', $in)) setSetting('px_sni_spread', !empty($in['sni_spread']) ? '1' : '0');
        if (array_key_exists('custom_sni', $in)) {   // 2.57: SNI / Host riêng của khách
            $hs = [];
            foreach (preg_split('/[\s,]+/', strtolower((string)($in['custom_sni_hosts'] ?? ''))) as $h) { if ($h === '') continue; if (!pxCustomSniValid($h)) fail("Tên miền gợi ý không hợp lệ: $h"); $hs[] = $h; }
            if (!empty($in['custom_sni_only']) && !$hs) fail('Bật "chỉ cho chọn trong danh sách" thì cần ít nhất một tên miền gợi ý.');
            setSetting('px_custom_sni', !empty($in['custom_sni']) ? '1' : '0');
            setSetting('px_custom_sni_hosts', implode(',', array_slice(array_values(array_unique($hs)), 0, 30)));
            if (is_array($in['custom_sni_tags'] ?? null) && function_exists('nxSniTagsSave')) nxSniTagsSave($in['custom_sni_tags']);   // 2.58: gắn nhà mạng cho từng tên miền
            setSetting('px_custom_sni_only', !empty($in['custom_sni_only']) ? '1' : '0');
        }
        if (array_key_exists('pulse_alert', $in)) setSetting('px_pulse_alert', !empty($in['pulse_alert']) ? '1' : '0');
        if (array_key_exists('threat_lists', $in)) {   // 2.50: ThreatShield — nguồn danh sách (https, mỗi dòng một link; trống = mặc định)
            $ls = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', (string)$in['threat_lists'])), 'strlen')));
            foreach ($ls as $u) if (!preg_match('#^https://[A-Za-z0-9.\-]+(:\d+)?/[^\s]{0,250}$#D', $u)) fail('Nguồn danh sách chặn phải là link https:// (mỗi dòng một link).');
            if (count($ls) > 6) fail('Tối đa 6 nguồn danh sách chặn.');
            setSetting('px_threat_lists', implode("\n", $ls));
            try { foreach ((array)\Illuminate\Support\Facades\Cache::get('vpn:ws:nodes', []) as $wn) \App\Services\NodeSyncService::notifyConfigUpdated((int)$wn); } catch (\Throwable $e) {}
        }
        if (array_key_exists('pulse_probe_min', $in)) setSetting('px_pulse_probe_min', (string)max(5, min(100000, (int)$in['pulse_probe_min'])));
        if (array_key_exists('pulse_fail_min', $in)) setSetting('px_pulse_fail_min', (string)max(2, min(1000, (int)$in['pulse_fail_min'])));
        if (array_key_exists('node_latest', $in)) { $v = trim((string)$in['node_latest']); if ($v !== '' && !preg_match('/^[0-9][0-9A-Za-z.\-+]{0,30}$/D', $v)) fail('Phiên bản node mới nhất không hợp lệ (vd 0.2.0).'); setSetting('px_node_latest', $v); }   // 2.9.7
        if (isset($in['tpl']) && is_array($in['tpl'])) foreach ($in['tpl'] as $n => $v) {
            if (!in_array($n, PX_TPL_NAMES, true)) continue;
            $v = str_replace("\r\n", "\n", (string)$v);
            if (trim($v) === trim((string)xb_default_template($n))) $v = '';   // giống mặc định → lưu trống (theo mẫu mặc định khi cập nhật)
            if (strlen($v) > 500000) fail('Mẫu quá dài (tối đa 500 KB).');
            if (trim($v) !== '') pxTplValidate($n, $v);
            setSetting('px_tpl_full_' . $n, $v);
        }
        if (array_key_exists('tpl_clash', $in)) setSetting('px_tpl_clash', mb_substr((string)$in['tpl_clash'], 0, 100000));
        if (array_key_exists('info_nodes', $in)) setSetting('px_info_nodes', !empty($in['info_nodes']) ? '1' : '0');
        if (array_key_exists('surge_vless', $in)) setSetting('px_surge_vless', !empty($in['surge_vless']) ? '1' : '0');   // 11.36
        if (array_key_exists('info_site', $in)) setSetting('px_info_site', trim(lstr('info_site', 120)));
        foreach (['tpl_sb_rules' => 'px_tpl_sb_rules', 'tpl_sb_rulesets' => 'px_tpl_sb_rulesets'] as $k => $sk) if (array_key_exists($k, $in)) {
            $v = trim((string)$in[$k]); if ($v !== '') { $j = json_decode($v, true); if (!is_array($j) || !array_is_list($j)) fail('Ô ' . ($k === 'tpl_sb_rules' ? 'quy tắc' : 'rule_set') . ' sing-box phải là mảng JSON [ … ].'); }
            setSetting($sk, mb_substr($v, 0, 100000));
        }
        out(['ok' => true]);
    }
}

/* ===== Levals WireGate™ (2.34): inbound WireGuard của levals-node — khoá & địa chỉ khách suy ra giống hệt phía node ===== */
function pxWgKey(string $b64): ?string { $k = base64_decode(trim($b64), true); return ($k !== false && strlen($k) === 32) ? $k : null; }
function pxWgPublic(string $privB64): ?string { $k = pxWgKey($privB64); return $k ? base64_encode(sodium_crypto_scalarmult_base($k)) : null; }
/** Khoá riêng của khách = SHA-256("levals-wg-user|" ‖ khoá node ‖ uuid) (base64) */
function pxWgUserPrivate(string $nodePrivB64, string $uuid): ?string { $k = pxWgKey($nodePrivB64); return $k ? base64_encode(hash('sha256', 'levals-wg-user|' . $k . $uuid, true)) : null; }
function pxWgIp4(int $id): string { $n = ((max(1, $id) - 1) % 0xfffffd) + 1; return '10.' . (($n >> 16) & 255) . '.' . (($n >> 8) & 255) . '.' . ($n & 255); }
function pxWgIp6(int $id): string { $n = max(1, $id); return inet_ntop(pack('n8', 0xfd6c, 0x766c, 0, 0, 0, 0, ($n >> 16) & 0xffff, $n & 0xffff)); }
/** Điền thông tin client WireGuard (khoá, địa chỉ) của khách vào node trước khi sinh hồ sơ */
function pxWgClientize(array $s, array $u): array {
    if (($s['type'] ?? '') !== 'wireguard') return $s;
    $ps = $s['protocol_settings'] ?? []; $priv = (string)($ps['private_key'] ?? '');
    $ps['client_private_key'] = pxWgUserPrivate($priv, (string)$u['uuid']); $ps['server_public_key'] = pxWgPublic($priv);
    $ps['client_ip'] = pxWgIp4((int)$u['id']); $ps['client_ipv6'] = pxWgIp6((int)$u['id']);
    unset($ps['private_key']);
    $s['protocol_settings'] = $ps;
    return $s;
}

/* ===== Levals TransitKit™ (2.34.1): tự động hoá máy trung chuyển — một lệnh cài realm + tự đồng bộ cấu hình + báo sống ===== */
function pxTransitSeen(int $id): array { try { $v = \Illuminate\Support\Facades\Cache::get('vpn:transit:' . $id); return is_array($v) ? $v : []; } catch (\Throwable $e) { return []; } }
/** IP các máy transit trỏ về node cha (IP máy báo sống + IP phân giải từ địa chỉ transit) */
function pxTransitIps(array $parent): array {
    $ips = [];
    foreach (pxNodes() as $c) {
        if ((int)($c['parent_id'] ?? 0) !== (int)$parent['id'] || !empty($c['disabled'])) continue;
        if ($ip = (pxTransitSeen((int)$c['id'])['ip'] ?? '')) $ips[] = $ip;
        $h = (string)$c['host'];
        if (filter_var($h, FILTER_VALIDATE_IP)) { $ips[] = $h; continue; }
        try {
            $res = \Illuminate\Support\Facades\Cache::remember('vpn:transit_dns:' . md5($h), 600, fn() => array_values(array_merge(@gethostbynamel($h) ?: [], array_column(@dns_get_record($h, DNS_AAAA) ?: [], 'ipv6'))));
            foreach ((array)$res as $x) $ips[] = (string)$x;
        } catch (\Throwable $e) {}
    }
    return array_values(array_unique(array_filter($ips, fn($x) => filter_var($x, FILTER_VALIDATE_IP))));
}
/** Đích chuyển tiếp: IP thật node cha báo về (nếu có) — tránh tên miền đi qua CDN; không có thì dùng địa chỉ node cha */
function pxTransitTarget(array $p): array {
    $ip = trim((string)($p['node_ip4'] ?? ''));
    $host = ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) ? $ip : (string)$p['host'];
    $port = str_contains((string)$p['port'], '-') ? (int)$p['server_port'] : (int)$p['port'];
    return [$host, $port];
}
function pxTransitApi(string $what): never {
    $id = (int)($_GET['node_id'] ?? 0); $tok = (string)($_GET['token'] ?? '');
    $n = $id ? pxNode($id) : null;
    if (!$n || empty($n['parent_id']) || $tok === '' || !hash_equals((string)($n['node_token'] ?? ''), $tok)) pxReply(['message' => 'Invalid token'], 403);
    $p = pxNode((int)$n['parent_id']);
    if (!$p) pxReply(['message' => 'Parent node not found'], 404);
    [$th, $tp] = pxTransitTarget($p);
    $range = str_contains((string)$n['port'], '-');
    $text = fn(string $t): never => throw new \App\Core\ApiResponse(new \Illuminate\Http\Response($t, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']));
    if ($what === 'transitping') {
        $st = preg_replace('/[^a-z-]/', '', strtolower((string)($_GET['state'] ?? '')));
        try { \Illuminate\Support\Facades\Cache::put('vpn:transit:' . $id, ['at' => gmdate('c'), 'ip' => clientIp(), 'state' => $st ?: 'active'], 86400 * 3); } catch (\Throwable $e) {}
        $text("ok\n");
    }
    if ($what === 'transitcfg') {
        if ($range) {
            $ip = filter_var($th, FILTER_VALIDATE_IP) ? $th : (@gethostbyname($th) ?: $th);
            $text('#mode=iptables dport=' . str_replace('-', ':', (string)$n['port']) . ' to=' . $ip . ':' . $tp . "\n");
        }
        $pp = pxoIsNativeNode($p) && !in_array($p['type'], ['hysteria', 'tuic', 'wireguard'], true);
        $remote = (str_contains($th, ':') && filter_var($th, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) ? "[$th]:$tp" : "$th:$tp";
        $text("#mode=realm\n# node trung chuyển #$id → node cha #{$p['id']} ({$p['name']})\n[log]\nlevel = \"warn\"\n\n[network]\nuse_udp = true\n"
            . ($pp ? "send_proxy = true\nsend_proxy_version = 2\n" : '')
            . "\n[[endpoints]]\nlisten = \"0.0.0.0:" . (int)$n['port'] . "\"\nremote = \"$remote\"\n");
    }
    // transitsh: script cài đặt
    $q = '?node_id=' . $id . '&token=' . rawurlencode($tok); $b = rtrim(pxPanelUrl(), '/') . '/api/v2/server/';
    $sh = <<<'SH'
#!/bin/bash
# Levals TransitKit: máy trung chuyển cho node #__ID__ — cài realm, tự đồng bộ cấu hình từ panel mỗi 5 phút, báo sống
set -e
[ "$(id -u)" = 0 ] || { echo "Cần chạy bằng root"; exit 1; }
ID=__ID__; D=/etc/levals-transit/$ID; mkdir -p "$D"
cat > "$D/sync.sh" <<'EOS'
#!/bin/bash
ID=__ID__; D=/etc/levals-transit/$ID; U='__CFG__'; P='__PING__'
C=$(curl -fsS --max-time 20 "$U") || exit 0
M=$(printf '%s
' "$C" | head -n1)
case "$M" in
  "#mode=realm"*)
    command -v realm >/dev/null || /etc/levals-transit/install-realm.sh
    printf '%s
' "$C" > "$D/realm.toml.new"
    if ! cmp -s "$D/realm.toml.new" "$D/realm.toml"; then mv "$D/realm.toml.new" "$D/realm.toml"; systemctl restart "levals-transit-$ID"; else rm -f "$D/realm.toml.new"; fi
    systemctl is-active -q "levals-transit-$ID" || systemctl restart "levals-transit-$ID"
    S=$(systemctl is-active "levals-transit-$ID" 2>/dev/null || true) ;;
  "#mode=iptables"*)
    DP=$(printf '%s' "$M" | sed -n 's/.*dport=\([0-9:]*\).*/\1/p'); TO=$(printf '%s' "$M" | sed -n 's/.*to=\([^ ]*\).*/\1/p')
    TIP=${TO%:*}; TPT=${TO##*:}
    sysctl -qw net.ipv4.ip_forward=1
    for pr in tcp udp; do
      iptables -t nat -C PREROUTING -p $pr --dport "$DP" -j DNAT --to-destination "$TO" 2>/dev/null || iptables -t nat -A PREROUTING -p $pr --dport "$DP" -j DNAT --to-destination "$TO"
      iptables -t nat -C POSTROUTING -d "$TIP" -p $pr --dport "$TPT" -j MASQUERADE 2>/dev/null || iptables -t nat -A POSTROUTING -d "$TIP" -p $pr --dport "$TPT" -j MASQUERADE
    done
    S=iptables ;;
  *) exit 0 ;;
esac
curl -fsS --max-time 10 "$P&state=$S" >/dev/null 2>&1 || true
EOS
cat > /etc/levals-transit/install-realm.sh <<'EOS'
#!/bin/bash
set -e
case "$(uname -m)" in x86_64|amd64) A=x86_64 ;; aarch64|arm64) A=aarch64 ;; *) echo "Kiến trúc $(uname -m) chưa hỗ trợ"; exit 1 ;; esac
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
for L in gnu musl; do
  if curl -fsSL "https://github.com/zhboner/realm/releases/latest/download/realm-$A-unknown-linux-$L.tar.gz" -o "$T/r.tgz" && tar -xzf "$T/r.tgz" -C "$T" realm 2>/dev/null; then
    install -m 755 "$T/realm" /usr/local/bin/realm; exit 0
  fi
done
echo "Không tải được realm từ GitHub"; exit 1
EOS
chmod +x "$D/sync.sh" /etc/levals-transit/install-realm.sh
command -v realm >/dev/null || /etc/levals-transit/install-realm.sh
cat > "/etc/systemd/system/levals-transit-$ID.service" <<EOS
[Unit]
Description=Levals transit #$ID (realm)
After=network-online.target
Wants=network-online.target
[Service]
ExecStart=/usr/local/bin/realm -c $D/realm.toml
Restart=always
RestartSec=3
LimitNOFILE=1048576
[Install]
WantedBy=multi-user.target
EOS
systemctl daemon-reload
echo "*/5 * * * * root $D/sync.sh >/dev/null 2>&1" > "/etc/cron.d/levals-transit-$ID"
"$D/sync.sh"
if grep -q '^#mode=realm' "$D/realm.toml" 2>/dev/null; then systemctl enable -q "levals-transit-$ID"; fi
echo "Xong: máy trung chuyển #$ID đã chạy và tự đồng bộ mỗi 5 phút. Gỡ: systemctl disable --now levals-transit-$ID; rm -rf $D /etc/cron.d/levals-transit-$ID /etc/systemd/system/levals-transit-$ID.service"
SH;
    $text(str_replace(['__ID__', '__CFG__', '__PING__'], [(string)$id, $b . 'transitcfg' . $q, $b . 'transitping' . $q], $sh));
}

/* ===== Levals SudokuMask™ (2.36): cấu hình Xray (JSON) cho node bật Sudoku FinalMask — nhập vào v2rayN / Xray ===== */
function pxXrayStream(array $ps, string $host): array {
    $net = (string)($ps['network'] ?? 'tcp'); $ns = (array)($ps['network_settings'] ?? []);
    $st = ['network' => match ($net) { 'tcp', '' => 'raw', 'h2' => 'xhttp', default => $net }];
    if ($net === 'ws') $st['wsSettings'] = ['path' => (string)($ns['path'] ?? '/'), 'host' => (string)($ns['headers']['Host'] ?? $ns['host'] ?? '')];
    if ($net === 'grpc') $st['grpcSettings'] = ['serviceName' => (string)($ns['serviceName'] ?? $ns['service_name'] ?? '')];
    if ($net === 'httpupgrade') $st['httpupgradeSettings'] = ['path' => (string)($ns['path'] ?? '/'), 'host' => (string)($ns['host'] ?? '')];
    if ($net === 'xhttp') $st['xhttpSettings'] = ['path' => (string)($ns['path'] ?? '/'), 'host' => (string)($ns['host'] ?? ''), 'mode' => (string)($ns['mode'] ?? 'auto')];
    $tls = (int)($ps['tls'] ?? 0);
    if ($tls === 2) {
        $rs = (array)($ps['reality_settings'] ?? []);
        $st['security'] = 'reality';
        $st['realitySettings'] = ['serverName' => (string)($rs['server_name'] ?? ''), 'publicKey' => (string)($rs['public_key'] ?? ''), 'shortId' => (string)($rs['short_id'] ?? ''), 'fingerprint' => 'chrome'];
    } elseif ($tls === 1) {
        $ts = (array)($ps['tls_settings'] ?? []);
        $st['security'] = 'tls';
        $st['tlsSettings'] = ['serverName' => (string)(($ts['server_name'] ?? '') ?: $host), 'allowInsecure' => !empty($ts['allow_insecure']), 'fingerprint' => 'chrome'];
    }
    $sm = (array)($ps['sudoku_mask'] ?? []);
    $st['finalmask'] = ['tcp' => [['type' => 'sudoku', 'settings' => array_filter([
        'password' => (string)($sm['password'] ?? ''), 'ascii' => (string)($sm['ascii'] ?? 'prefer_entropy'),
        'customTable' => (string)($sm['custom_table'] ?? ''), 'paddingMin' => (int)($sm['padding_min'] ?? 0), 'paddingMax' => (int)($sm['padding_max'] ?? 0),
    ], fn($v) => $v !== '')]]];
    return $st;
}
function pxXrayOutbound(array $s, array $u, string $tag): ?array {
    $ps = (array)($s['protocol_settings'] ?? []); $host = (string)$s['host']; $port = (int)$s['port']; $id = (string)$u['uuid'];
    $o = match ($s['type']) {
        'vless' => ['protocol' => 'vless', 'settings' => ['vnext' => [['address' => $host, 'port' => $port, 'users' => [array_filter(['id' => $id, 'encryption' => 'none', 'flow' => (string)($ps['flow'] ?? '')])]]]]],
        'vmess' => ['protocol' => 'vmess', 'settings' => ['vnext' => [['address' => $host, 'port' => $port, 'users' => [['id' => $id, 'security' => 'auto']]]]]],
        'trojan' => ['protocol' => 'trojan', 'settings' => ['servers' => [['address' => $host, 'port' => $port, 'password' => $id]]]],
        'shadowsocks' => str_starts_with((string)($ps['cipher'] ?? ''), '2022-') ? null
            : ['protocol' => 'shadowsocks', 'settings' => ['servers' => [['address' => $host, 'port' => $port, 'method' => (string)($ps['cipher'] ?? 'aes-128-gcm'), 'password' => $id]]]],
        default => null,
    };
    if (!$o) return null;
    return ['tag' => $tag] + $o + ['streamSettings' => pxXrayStream($ps, $host)];
}
function pxXraySudoku(array $u, array $servers, array $h): \Symfony\Component\HttpFoundation\Response {
    $outs = []; $tags = [];
    foreach ($servers as $i => $s) {
        $tag = 'node-' . ($i + 1);
        if ($o = pxXrayOutbound($s, $u, $tag)) { $o['_name'] = (string)$s['name']; $outs[] = $o; $tags[] = $tag; }
    }
    $remarks = pxSubName() . ' · Sudoku';
    if (!$outs) $cfg = ['remarks' => $remarks, 'outbounds' => [['protocol' => 'blackhole', 'tag' => 'none']], 'log' => ['loglevel' => 'warning']];
    else {
        $names = array_map(fn($o) => $o['_name'], $outs);
        $outs = array_map(function ($o) { unset($o['_name']); return $o; }, $outs);
        $cfg = [
            'remarks' => $remarks . ' (' . implode(', ', array_slice($names, 0, 3)) . (count($names) > 3 ? '…' : '') . ')',
            'log' => ['loglevel' => 'warning'],
            'dns' => ['servers' => ['1.1.1.1', '8.8.8.8']],
            'inbounds' => [
                ['tag' => 'socks', 'listen' => '127.0.0.1', 'port' => 10808, 'protocol' => 'socks', 'settings' => ['udp' => true], 'sniffing' => ['enabled' => true, 'destOverride' => ['http', 'tls', 'quic']]],
                ['tag' => 'http', 'listen' => '127.0.0.1', 'port' => 10809, 'protocol' => 'http'],
            ],
            'outbounds' => array_merge($outs, [['tag' => 'direct', 'protocol' => 'freedom'], ['tag' => 'block', 'protocol' => 'blackhole']]),
            'observatory' => ['subjectSelector' => $tags, 'probeUrl' => 'https://www.gstatic.com/generate_204', 'probeInterval' => '5m'],
            'routing' => [
                'domainStrategy' => 'AsIs',
                'balancers' => [['tag' => 'auto', 'selector' => $tags, 'strategy' => ['type' => 'leastPing']]],
                'rules' => [
                    ['type' => 'field', 'ip' => ['geoip:private'], 'outboundTag' => 'direct'],
                    ['type' => 'field', 'network' => 'tcp,udp', 'balancerTag' => 'auto'],
                ],
            ],
        ];
    }
    $h['Content-Disposition'] = "attachment; filename*=UTF-8''" . rawurlencode(pxSubName() . '-sudoku.json');
    return new \Illuminate\Http\Response(json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), 200, ['Content-Type' => 'application/json; charset=utf-8'] + $h);
}

