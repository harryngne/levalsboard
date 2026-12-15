<?php
/*
 * Bản 11.11 · Outbounds (đường ra của node) kiểu 3x-ui cho tab Proxy / Node.
 *
 * Người dùng nhập outbound bằng một form chung (địa chỉ, cổng, UUID/mật khẩu, truyền tải, TLS/Reality, WireGuard…).
 * Xboard-Node chép `custom_outbounds[].settings` NGUYÊN TRẠNG vào nhân:
 *   - sing-box: các trường phẳng (server, server_port, uuid, tls{}, transport{}, detour)
 *   - xray: settings lồng nhau (vnext/servers/peers) — KHÔNG có streamSettings → xray chỉ nhận outbound không TLS / không ws
 * nên panel dịch form chung sang đúng cú pháp theo nhân của từng node (px_nodes.kernel).
 * Đường ra mặc định của node = quy tắc custom_route_rules {networks: tcp,udp} → route tới outbound (đặt sau chặn IP nội bộ).
 */
declare(strict_types=1);

const PXO_PROTOCOLS = ['vless', 'vmess', 'trojan', 'shadowsocks', 'socks', 'http', 'wireguard', 'hysteria2', 'tuic', 'anytls', 'balancer'];
const PXO_STRATEGIES = ['least-ping', 'round-robin', 'failover', 'random', 'ip-hash'];
const PXO_XRAY = ['vless', 'vmess', 'trojan', 'shadowsocks', 'socks', 'http', 'wireguard'];
const PXO_RESERVED = ['direct', 'block', 'dns-out', 'dns', 'any'];

function pxoRow(array $r): array { return ['id' => (int)$r['id'], 'tag' => $r['tag'], 'remark' => (string)($r['remark'] ?? ''), 'protocol' => $r['protocol'], 'settings' => pxJ($r['settings'], []), 'proxy_tag' => (string)($r['proxy_tag'] ?? '')]; }
function pxoAll(): array { return array_map('pxoRow', db()->query('SELECT * FROM px_outbounds ORDER BY id')->fetchAll()); }
function pxoByTag(): array { $o = []; foreach (pxoAll() as $x) $o[strtolower($x['tag'])] = $x; return $o; }

/** Nhận diện yêu cầu lấy cấu hình từ levals-node (hoặc node đã chọn nhân native) */
function pxoIsNativeNode(array $node): bool {
    if (!empty($node['__is_native']) || ($node['kernel'] ?? '') === 'native' || !empty($node['node_ver'])) return true;
    if (!empty($_SERVER['HTTP_X_LEVALS_LICENSE']) || !empty($_SERVER['HTTP_X_LEVALS_KEY'])) return true;
    return str_starts_with((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 'levals-node/');
}

/** Lý do outbound không chạy được trên nhân (null = được) */
function pxoUnsupported(array $o, string $kernel): ?string {
    $s = $o['settings'];
    if ($kernel !== 'native' && $o['protocol'] === 'balancer')
        return 'Nhóm cân bằng tải (Balancer) yêu cầu nhân native (levals-node).';
    if ($kernel === 'native') {
        if (in_array($o['protocol'], ['vless', 'vmess', 'trojan'], true) && !in_array((string)($s['network'] ?? 'tcp'), ['tcp', 'ws', ''], true))
            return 'Đường ra nhân native (levals-node) hiện chỉ hỗ trợ truyền tải tcp hoặc ws (chưa hỗ trợ ' . $s['network'] . ').';
        return null;
    }
    if ($kernel === 'singbox' && $o['protocol'] === 'vless' && !empty($s['encryption']) && strtolower((string)$s['encryption']) !== 'none')
        return 'Nhân sing-box không hỗ trợ mã hoá VLESS (mlkem768x25519plus) — chọn nhân native (levals-node).';
    if ($kernel !== 'xray' && $o['protocol'] === 'wireguard')
        return 'sing-box của Xboard-Node đã bỏ outbound WireGuard (chỉ còn dạng endpoint, panel không gửi được) — chọn nhân native (levals-node) hoặc xray cho node.';
    if ($kernel === 'xray') {
        if (!in_array($o['protocol'], PXO_XRAY, true)) return 'Nhân xray của Xboard-Node không hỗ trợ outbound ' . $o['protocol'] . ' — chọn nhân native (levals-node) hoặc sing-box.';
        if (in_array($o['protocol'], ['vless', 'vmess', 'trojan', 'http'], true) && ((($s['tls'] ?? 'none') !== 'none') || (($s['network'] ?? 'tcp') !== 'tcp')))
            return 'Xboard-Node không truyền TLS / Reality / WebSocket… cho outbound trên nhân xray — chọn nhân native (levals-node) hoặc sing-box.';
    }
    return null;
}

/** Dịch form chung → OutboundConfig theo nhân */
/** 11.31.1: địa chỉ nội bộ WireGuard phải là /32 (IPv4) hoặc /128 (IPv6) — Xboard-Node/Xray báo "interface address subnet should be /32…" và không chạy nhân
 *  nếu dán nguyên "Address = 10.0.0.2/24" từ file .conf → đổi về đúng địa chỉ máy */
function pxoValidWgKey(string $k): bool {
    if (strlen($k) !== 44 || !str_ends_with($k, '=')) return false;
    if (!preg_match('/^[A-Za-z0-9+\/]{43}=$/D', $k)) return false;
    $raw = base64_decode($k, true);
    return is_string($raw) && strlen($raw) === 32;
}
function pxoWgAddr(string $v): string {
    $out = [];
    foreach (array_filter(array_map('trim', explode(',', $v))) as $a) {
        $ip = explode('/', $a)[0];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $out[] = $ip . '/32';
        elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) $out[] = $ip . '/128';
    }
    return implode(', ', $out);
}
function pxoNative(array $o, string $kernel): array {
    $s = $o['settings']; $p = $o['protocol']; $addr = (string)($s['address'] ?? ''); $port = (int)($s['port'] ?? 0);
    if ($p === 'balancer') return ['tag' => $o['tag'], 'protocol' => 'balancer', 'settings' => $s];
    if ($p === 'wireguard') $s['wg_address'] = pxoWgAddr((string)($s['wg_address'] ?? ''));
    $csv = fn($v) => array_values(array_filter(array_map('trim', is_array($v) ? $v : explode(',', (string)$v)), fn($x) => $x !== ''));
    if ($kernel === 'xray') {
        $set = match ($p) {
            'socks', 'http' => ['servers' => [array_filter(['address' => $addr, 'port' => $port, 'users' => ($s['username'] ?? '') !== '' ? [['user' => $s['username'], 'pass' => (string)($s['password'] ?? '')]] : null])]],
            'shadowsocks' => ['servers' => [['address' => $addr, 'port' => $port, 'method' => $s['method'] ?? 'aes-128-gcm', 'password' => (string)($s['password'] ?? '')]]],
            'vmess' => ['vnext' => [['address' => $addr, 'port' => $port, 'users' => [['id' => $s['uuid'] ?? '', 'alterId' => 0, 'security' => $s['cipher'] ?? 'auto']]]]],
            'vless' => ['vnext' => [['address' => $addr, 'port' => $port, 'users' => [array_filter(['id' => $s['uuid'] ?? '', 'encryption' => ($s['encryption'] ?? '') ?: 'none', 'flow' => $s['flow'] ?? ''])]]]],
            'trojan' => ['servers' => [['address' => $addr, 'port' => $port, 'password' => (string)($s['password'] ?? '')]]],
            // 11.47: MTU trống → 1280 (mặc định 1420 của Xray quá lớn khi gói WG lại đi qua mạng nhà PPPoE / 4G → gói bị cắt, tải lên đứng, tốc độ thấp);
            // domainStrategy: tên miền đích tra IPv4 khi đường hầm chỉ có địa chỉ IPv4 (nếu không app hay thử IPv6 → lỗi, "kết nối không ổn định")
            'wireguard' => array_filter(['secretKey' => $s['wg_secret'] ?? '', 'address' => $csv($s['wg_address'] ?? ''), 'mtu' => (int)($s['mtu'] ?? 0) ?: 1280,
                'domainStrategy' => str_contains((string)($s['wg_address'] ?? ''), ':') ? 'ForceIPv4v6' : 'ForceIPv4',
                'reserved' => ($r = $csv($s['wg_reserved'] ?? '')) ? array_map('intval', $r) : null, 'noKernelTun' => empty($s['wg_kernel']) ? true : null,   // 11.41: mặc định gVisor — Xray (bản trong Xboard-Node) ở chế độ TUN kernel làm rơi mọi gói UDP ("use of WriteTo with pre-connected connection")
                'peers' => [array_filter(['publicKey' => $s['wg_peer'] ?? '', 'endpoint' => (str_contains($addr, ':') && !str_starts_with($addr, '[') ? '[' . $addr . ']' : $addr) . ':' . $port, 'preSharedKey' => ($s['wg_psk'] ?? '') ?: null, 'keepAlive' => 25])]]),
            default => [],
        };
        $out = ['tag' => $o['tag'], 'protocol' => $p, 'settings' => $set];
        if ($o['proxy_tag'] !== '') $out['proxy_tag'] = $o['proxy_tag'];
        return $out;
    }
    // sing-box / native: các trường phẳng
    $tls = null;
    if (($s['tls'] ?? 'none') !== 'none' || in_array($p, ['hysteria2', 'tuic', 'anytls'], true)) {
        $tls = ['enabled' => true, 'insecure' => !empty($s['insecure'])];
        if (!empty($s['sni'])) $tls['server_name'] = $s['sni'];
        if ($a = $csv($s['alpn'] ?? '')) $tls['alpn'] = $a;
        elseif ($p === 'tuic') $tls['alpn'] = ['h3'];
        if (!empty($s['fp']) && !in_array($p, ['hysteria2', 'tuic'], true)) $tls['utls'] = ['enabled' => true, 'fingerprint' => $s['fp']];
        if (($s['tls'] ?? '') === 'reality') { $tls['reality'] = ['enabled' => true, 'public_key' => (string)($s['pbk'] ?? ''), 'short_id' => (string)($s['sid'] ?? '')]; $tls['utls'] = ['enabled' => true, 'fingerprint' => ($s['fp'] ?? '') ?: 'chrome']; unset($tls['insecure']); }
    }
    $tr = match ($s['network'] ?? 'tcp') {
        'ws' => array_filter(['type' => 'ws', 'path' => ($s['path'] ?? '') ?: '/', 'headers' => ($s['host'] ?? '') !== '' ? ['Host' => $s['host']] : null]),
        'grpc' => ['type' => 'grpc', 'service_name' => (string)($s['service_name'] ?? '')],
        'httpupgrade' => array_filter(['type' => 'httpupgrade', 'path' => ($s['path'] ?? '') ?: '/', 'host' => ($s['host'] ?? '') ?: null]),
        'h2' => array_filter(['type' => 'http', 'path' => ($s['path'] ?? '') ?: '/', 'host' => ($s['host'] ?? '') !== '' ? $csv($s['host']) : null]),
        default => null,
    };
    $base = ['server' => $addr, 'server_port' => $port];
    $set = match ($p) {
        'socks' => $base + array_filter(['version' => '5', 'username' => ($s['username'] ?? '') ?: null, 'password' => ($s['password'] ?? '') ?: null]),
        'http' => $base + array_filter(['username' => ($s['username'] ?? '') ?: null, 'password' => ($s['password'] ?? '') ?: null, 'tls' => $tls]),
        'shadowsocks' => $base + ['method' => $s['method'] ?? 'aes-128-gcm', 'password' => (string)($s['password'] ?? '')],
        'vmess' => $base + array_filter(['uuid' => $s['uuid'] ?? '', 'security' => ($s['cipher'] ?? '') ?: 'auto', 'alter_id' => 0, 'tls' => $tls, 'transport' => $tr], fn($v) => $v !== null),
        'vless' => $base + array_filter(['uuid' => $s['uuid'] ?? '', 'flow' => ($s['flow'] ?? '') ?: null, 'encryption' => (!empty($s['encryption']) && strtolower((string)$s['encryption']) !== 'none') ? $s['encryption'] : null, 'tls' => $tls, 'transport' => $tr, 'packet_encoding' => 'xudp']),
        'trojan' => $base + array_filter(['password' => (string)($s['password'] ?? ''), 'tls' => $tls ?: ['enabled' => true, 'server_name' => ($s['sni'] ?? '') ?: $addr], 'transport' => $tr]),
        'hysteria2' => $base + array_filter(['password' => (string)($s['password'] ?? ''), 'up_mbps' => (int)($s['up'] ?? 0) ?: null, 'down_mbps' => (int)($s['down'] ?? 0) ?: null,
            'obfs' => ($s['obfs_password'] ?? '') !== '' ? ['type' => 'salamander', 'password' => $s['obfs_password']] : null, 'tls' => $tls]),
        'tuic' => $base + ['uuid' => $s['uuid'] ?? '', 'password' => (string)($s['password'] ?? ''), 'congestion_control' => ($s['congestion'] ?? '') ?: 'bbr', 'udp_relay_mode' => 'native', 'tls' => $tls],
        'anytls' => $base + ['password' => (string)($s['password'] ?? ''), 'tls' => $tls],
        // Xboard-Node tự đổi secret_key → private_key, endpoint → address + port cho sing-box
        'wireguard' => array_filter(['secret_key' => $s['wg_secret'] ?? '', 'address' => $csv($s['wg_address'] ?? ''), 'mtu' => (int)($s['mtu'] ?? 0) ?: null,
            'peers' => [array_filter(['endpoint' => $addr . ':' . $port, 'public_key' => $s['wg_peer'] ?? '', 'pre_shared_key' => ($s['wg_psk'] ?? '') ?: null,
                'reserved' => ($r = $csv($s['wg_reserved'] ?? '')) ? array_map('intval', $r) : null, 'allowed_ips' => ['0.0.0.0/0', '::/0']])]]),
        default => $base,
    };
    // xích proxy: sing-box dùng "detour" (trường proxy_tag của Xboard-Node không phải trường của sing-box)
    if ($o['proxy_tag'] !== '') $set['detour'] = $o['proxy_tag'];
    return ['tag' => $o['tag'], 'protocol' => $p, 'settings' => $set];
}

/** Outbound + quy tắc đường ra cho cấu hình node: gom outbound được tham chiếu (mặc định, quy tắc "proxy", DNS qua đường ra, xích, balancer) theo thứ tự phụ thuộc */
function pxoForNode(array $node, array &$r): void {
    $isNative = pxoIsNativeNode($node);
    $kernel = $isNative ? 'native' : (($node['kernel'] ?? '') === 'xray' ? 'xray' : 'singbox');
    $r['kernel_type'] = $kernel;
    $dnsCfg = is_array($node['dns_cfg'] ?? null) ? $node['dns_cfg'] : (pxJ($node['dns_cfg'] ?? null, null));
    $byTag = pxoByTag();
    $def = strtolower(trim((string)($node['default_out'] ?? '')));
    if ($isNative) {
        $r['default_out'] = ($def !== '' && isset($byTag[$def])) ? (string)$byTag[$def]['tag'] : (string)($node['default_out'] ?? '');
        $r['block_quic'] = pxBlockQuic();
        if (is_array($dnsCfg)) {
            $dRaw = strtolower(trim((string)($dnsCfg['out'] ?? '')));
            if ($dRaw !== '' && isset($byTag[$dRaw])) $dnsCfg['out'] = (string)$byTag[$dRaw]['tag'];
            $r['dns_cfg'] = $dnsCfg;
        }
    }
    $rawRoutes = $r['routes'] ?? [];
    $allowRoutes = [];
    $otherRoutes = [];
    foreach ($rawRoutes as $x) {
        if (($x['action'] ?? '') === 'allow') {
            $allowRoutes[] = $x;
        } else {
            $otherRoutes[] = $x;
        }
    }
    $routes = array_merge($allowRoutes, $otherRoutes);
    // levals-node đọc whitelist_rules là Vec<RouteRule> (object). Ép đúng kiểu: match = mảng chuỗi, action_value = chuỗi
    // (route allow thường có action_value = null; RouteRule.action_value là String không-Option nên null sẽ làm hỏng cả config)
    if ($isNative && $allowRoutes) {
        $r['whitelist_rules'] = array_values(array_map(fn($x) => [
            'id' => (int)($x['id'] ?? 0),
            'match' => array_values(array_map('strval', (array)($x['match'] ?? []))),
            'action' => (string)($x['action'] ?? ''),
            'action_value' => (string)($x['action_value'] ?? ''),
        ], $allowRoutes));
    }
    $hasAllowRoute = (bool)$allowRoutes;
    if (!$byTag && empty($node['default_out']) && !($isNative && $hasAllowRoute)) return;
    $want = [];
    if ($def !== '' && isset($byTag[$def])) $want[] = $def;
    if ($isNative && is_array($dnsCfg) && ($dnsCfg['mode'] ?? '') === 'out') {
        $dTag = strtolower(trim((string)($dnsCfg['out'] ?? '')));
        if ($dTag !== '' && isset($byTag[$dTag])) $want[] = $dTag;
    }
    foreach ($routes as $x) if ($x['action'] === 'proxy' && isset($byTag[strtolower((string)$x['action_value'])])) $want[] = strtolower((string)$x['action_value']);
    $order = []; $seen = [];
    $visit = function (string $t) use (&$visit, &$order, &$seen, $byTag) {
        if (isset($seen[$t]) || !isset($byTag[$t])) return;
        $seen[$t] = 1;
        if ($byTag[$t]['protocol'] === 'balancer') {
            foreach ((array)($byTag[$t]['settings']['members'] ?? []) as $m) {
                $mt = strtolower(trim((string)$m));
                if ($mt !== '') $visit($mt);
            }
        }
        $pt = strtolower($byTag[$t]['proxy_tag']);
        if ($pt !== '') $visit($pt);
        $fb = strtolower(trim((string)($byTag[$t]['settings']['fallback'] ?? '')));   // 2.42: gửi kèm outbound dự phòng
        if ($fb !== '' && $fb !== 'direct') $visit($fb);
        $order[] = $t;
    };
    foreach ($want as $t) $visit($t);
    if ($isNative && $order) {
        $nativeOuts = [];
        foreach ($order as $t) {
            $o = $byTag[$t];
            $s = $o['settings'];
            if ($o['protocol'] === 'wireguard') $s['wg_address'] = pxoWgAddr((string)($s['wg_address'] ?? ''));
            $nativeOuts[] = [
                'id'        => (int)$o['id'],
                'tag'       => (string)$o['tag'],
                'protocol'  => (string)$o['protocol'],
                'proxy_tag' => (string)$o['proxy_tag'],
                'settings'  => $s,
            ];
        }
        $r['native_outbounds'] = $nativeOuts;
    }
    $outs = [];
    // 11.48: outbound WireGuard chạy bằng kernel cho Xboard-Node (chỉ áp dụng khi node chạy xray + xbn-kcfg, KHÔNG bỏ qua đối với levals-node native)
    $osTags = [];
    $osOk = !$isNative && $kernel === 'xray' && pxoNodeScriptOk($node);
    foreach ($order as $t) { $o = $byTag[$t];
        if ($osOk && pxoOsBlocker($o) === null) { $osTags[] = strtolower($o['tag']); continue; }
        if ($why = pxoUnsupported($o, $kernel)) { error_log("[vpn] px outbound {$o['tag']} skipped on node #{$node['id']}: $why"); continue; } $outs[] = pxoNative($o, $isNative ? 'singbox' : $kernel); }
    $ok = array_flip(array_merge(array_map(fn($o) => strtolower($o['tag']), $outs), $osTags));
    if ($outs) {
        $nonBalOuts = $isNative ? $outs : array_values(array_filter($outs, fn($o) => ($o['protocol'] ?? '') !== 'balancer'));
        if ($nonBalOuts) $r['custom_outbounds'] = array_merge($nonBalOuts, $r['custom_outbounds'] ?? []);
    }
    $hasProxyRoute = false;
    foreach ($routes as $x) if ($x['action'] === 'proxy' && isset($ok[strtolower((string)$x['action_value'])])) { $hasProxyRoute = true; break; }
    // 2.20.0 Levals SourceRoute: quy tắc có điều kiện nguồn (source:<CIDR> / sport:<cổng>) chỉ chạy được dạng custom_route_rules trên native
    $hasSrcRoute = false;
    if ($isNative) foreach ($routes as $x) foreach ((array)$x['match'] as $m) if (preg_match('/^(source|src|sport|source_port):/i', trim((string)$m))) { $hasSrcRoute = true; break 2; }
    if (($def === '' || !isset($ok[$def])) && !($isNative && ($hasProxyRoute || $hasAllowRoute || $hasSrcRoute))) return;
    // Có đường ra mặc định (hoặc rule proxy / allow trên native): chuyển quy tắc định tuyến sang custom_route_rules để giữ đúng thứ tự (allow → quy tắc → chặn IP nội bộ → mặc định)
    $rules = []; $keep = [];
    foreach ($routes as $x) {
        if ($x['action'] === 'dns') { $keep[] = $x; continue; }
        if (!$isNative && $x['action'] === 'allow') continue;
        $doms = []; $cidrs = []; $srcs = []; $sports = [];
        foreach ((array)$x['match'] as $m) {
            $m = trim((string)$m);
            if ($m === '') continue;
            if (preg_match('/^(source|src):(.+)$/iD', $m, $mm)) {
                $v = trim($mm[2]);
                if (filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $v .= '/32';
                elseif (filter_var($v, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) $v .= '/128';
                if ($v === 'private' || (str_contains($v, '/') && filter_var(explode('/', $v, 2)[0], FILTER_VALIDATE_IP))) $srcs[] = $v;
                continue;
            }
            if (preg_match('/^(sport|source_port):(\d{1,5}(-\d{1,5})?)$/iD', $m, $mm)) { $sports[] = $mm[2]; continue; }
            if (preg_match('/^(regexp|keyword|full|domain|geosite):/i', $m)) {
                $doms[] = $m;
            } elseif (str_starts_with($m, 'geoip:') || (str_contains($m, '/') && filter_var(explode('/', $m, 2)[0], FILTER_VALIDATE_IP))) {
                $cidrs[] = $m;
            } elseif (filter_var($m, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $cidrs[] = $m . '/32';
            } elseif (filter_var($m, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                $cidrs[] = $m . '/128';
            } else {
                $doms[] = preg_replace('/^\*\./', '', $m);
            }
        }
        $act = $x['action'] === 'proxy'
            ? (isset($ok[strtolower((string)$x['action_value'])]) ? ['type' => 'route', 'target' => $x['action_value']] : null)
            : ['type' => $x['action']];
        if (!$act || (!$doms && !$cidrs && !$srcs && !$sports)) continue;
        if (!$isNative && ($srcs || $sports) && !$doms && !$cidrs) continue;
        $rules[] = ['name' => 'r' . $x['id'], 'match' => array_filter(['domain_suffixes' => $doms ?: null, 'ip_cidrs' => $cidrs ?: null, 'source_cidrs' => $isNative ? ($srcs ?: null) : null, 'source_ports' => $isNative ? ($sports ?: null) : null]), 'action' => $act];
    }
    $rules[] = ['name' => 'private-block', 'match' => ['ip_cidrs' => ['10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.168.0.0/16', '198.18.0.0/15', 'fc00::/7', 'fe80::/10', '::1/128']], 'action' => ['type' => 'block']];
    if ($def !== '' && isset($ok[$def])) {
        $rules[] = ['name' => 'default-out', 'match' => ['networks' => ['tcp', 'udp']], 'action' => ['type' => 'route', 'target' => $node['default_out']]];
    }
    $r['custom_route_rules'] = $rules;
    if ($keep) $r['routes'] = $keep; else unset($r['routes']);
    // Dạng gốc của nhân (custom_routes) cho Xboard-Node cũ
    if (!$isNative) {
        $raw = [];
        foreach ($rules as $x) {
            $m = $x['match']; $doms = array_values(array_filter((array)($m['domain_suffixes'] ?? []), fn($d) => !str_contains($d, ':')));
            $ips = array_values(array_filter((array)($m['ip_cidrs'] ?? []), fn($d) => !str_contains($d, 'geo')));
            $net = (array)($m['networks'] ?? []); if (!$doms && !$ips && !$net) continue;
            $ports = (array)($m['ports'] ?? []);
            $to = $x['action']['type'] === 'route'
                ? (string)$x['action']['target']
                : ($x['action']['type'] === 'allow'
                    ? (($def !== '' && isset($ok[$def])) ? (string)$node['default_out'] : 'direct')
                    : ($x['action']['type'] === 'direct' ? 'direct' : 'block'));
            if ($kernel === 'xray') {
                if ($doms) $raw[] = ['type' => 'field', 'domain' => array_map(fn($d) => 'domain:' . $d, $doms), 'outboundTag' => $to];
                if ($ips) $raw[] = ['type' => 'field', 'ip' => $ips, 'outboundTag' => $to];
                if ($net) $raw[] = ['type' => 'field', 'network' => implode(',', $net), 'outboundTag' => $to] + ($ports ? ['port' => implode(',', $ports)] : []);
            } else {
                if ($doms) $raw[] = ['domain_suffix' => $doms, 'outbound' => $to];
                if ($ips) $raw[] = ['ip_cidr' => $ips, 'outbound' => $to];
                if ($net) $raw[] = ['network' => $net, 'outbound' => $to] + ($ports ? ['port' => array_map('intval', $ports)] : []);
            }
        }
        if ($raw) $r['custom_routes'] = array_merge((array)($r['custom_routes'] ?? []), $raw);
    }
}

/** Đăng ký Cloudflare WARP (như nút WARP của 3x-ui) → form WireGuard */
function pxoWarp(): array {
    $priv = random_bytes(32); $priv[0] = chr(ord($priv[0]) & 248); $priv[31] = chr((ord($priv[31]) & 127) | 64);
    $pub = sodium_crypto_scalarmult_base($priv);
    $body = json_encode(['key' => base64_encode($pub), 'install_id' => '', 'fcm_token' => '', 'tos' => gmdate('Y-m-d\TH:i:s.000\Z'), 'type' => 'Android', 'locale' => 'en_US']);
    $ch = curl_init('https://api.cloudflareclient.com/v0a2158/reg');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=UTF-8', 'User-Agent: okhttp/3.12.1', 'CF-Client-Version: a-6.11-2223']]);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = is_string($raw) ? json_decode($raw, true) : null;
    $cfg = $j['result']['config'] ?? $j['config'] ?? null;
    if ($code >= 300 || !is_array($cfg)) { error_log('[vpn] warp reg ' . $code . ' ' . mb_substr((string)$raw, 0, 200)); fail('Không đăng ký được WARP (Cloudflare trả lỗi ' . $code . ') — thử lại sau.', 502); }
    $peer = $cfg['peers'][0] ?? [];
    [$host, $port] = array_pad(explode(':', (string)($peer['endpoint']['host'] ?? 'engage.cloudflareclient.com:2408'), 2), 2, '2408');
    $res = array_map('ord', str_split((string)base64_decode((string)($cfg['client_id'] ?? '')))) ?: [];
    $v4 = $cfg['interface']['addresses']['v4'] ?? '172.16.0.2'; $v6 = $cfg['interface']['addresses']['v6'] ?? '';
    return ['address' => $host, 'port' => (int)$port ?: 2408, 'wg_secret' => base64_encode($priv), 'wg_peer' => (string)($peer['public_key'] ?? 'bmXOC+F1FxEMF9dyiK2H5/1SUtzH0JuVo51h2wPfgyo='),
        'wg_address' => trim($v4 . '/32' . ($v6 ? ', ' . $v6 . '/128' : ''), ', '), 'wg_reserved' => implode(',', array_slice($res, 0, 3)), 'mtu' => 1280];
}

function pxoClean(array $in, string $p = ''): array {
    if ($p === 'balancer') {
        $strategy = in_array($in['strategy'] ?? '', PXO_STRATEGIES, true) ? (string)$in['strategy'] : 'least-ping';
        $rawMembers = is_array($in['members'] ?? null) ? $in['members'] : explode(',', (string)($in['members'] ?? ''));
        $members = [];
        $seenM = [];
        foreach ($rawMembers as $m) {
            if (!is_scalar($m)) continue;
            $mt = trim((string)$m);
            $ml = strtolower($mt);
            if ($mt !== '' && !isset($seenM[$ml])) {
                $seenM[$ml] = true;
                $members[] = mb_substr($mt, 0, 40);
            }
        }
        $ivRaw = (int)($in['interval'] ?? 30);
        $interval = max(10, min(600, $ivRaw > 0 ? $ivRaw : 30));
        $tu = trim((string)($in['test_url'] ?? ''));
        if ($tu === '') $tu = 'http://www.gstatic.com/generate_204';
        if (!preg_match('#^https?://[^\s"\'<>]{3,250}$#iD', $tu)) fail('URL kiểm tra kết nối của Balancer không hợp lệ.');
        $bal = ['strategy' => $strategy, 'members' => $members, 'interval' => $interval, 'test_url' => $tu];
        if (isset($in['fallback_hold']) && is_numeric($in['fallback_hold'])) $bal['fallback_hold'] = max(0, min(3600, (int)$in['fallback_hold']));   // 2.43: thời gian giữ trước khi quay về thành viên gốc
        return $bal;
    }
    $keys = ['address', 'port', 'uuid', 'password', 'username', 'method', 'cipher', 'flow', 'encryption', 'network', 'path', 'host', 'service_name', 'tls', 'sni', 'fp', 'alpn', 'insecure', 'pbk', 'sid',
        'up', 'down', 'obfs_password', 'congestion', 'wg_secret', 'wg_peer', 'wg_psk', 'wg_address', 'wg_reserved', 'mtu', 'fallback'];   // 2.42: fallback = đường dự phòng (levals-node ≥ 0.49)
    $s = [];
    foreach ($keys as $k) if (array_key_exists($k, $in) && $in[$k] !== null && $in[$k] !== '') $s[$k] = is_bool($in[$k]) ? $in[$k] : (is_numeric($in[$k]) && in_array($k, ['port', 'up', 'down', 'mtu'], true) ? (int)$in[$k] : mb_substr(trim((string)$in[$k]), 0, $k === 'encryption' ? 4000 : 500));
    $s['insecure'] = !empty($in['insecure']);
    if (!empty($in['wg_os'])) $s['wg_os'] = true;   // 11.48: WireGuard chạy bằng kernel Linux trên node (card sgw<id>)
    elseif (!empty($in['wg_kernel'])) $s['wg_kernel'] = true;   // 11.41: chỉ dùng TUN kernel khi admin bật (mặc định gVisor để UDP chạy được)
    // 2.43 (levals-node ≥ 0.50): giữ cố định IP ra — không dự phòng, không đặt cược kép; rớt thì chờ tối đa sticky_wait_ms rồi báo lỗi
    if (!empty($in['sticky_exit'])) {
        $s['sticky_exit'] = true;
        unset($s['fallback']);
        if (isset($in['sticky_wait_ms']) && is_numeric($in['sticky_wait_ms'])) $s['sticky_wait_ms'] = max(0, min(15000, (int)$in['sticky_wait_ms']));
    } elseif (isset($s['fallback']) && isset($in['fallback_hold']) && is_numeric($in['fallback_hold'])) {
        $s['fallback_hold'] = max(0, min(3600, (int)$in['fallback_hold']));   // đường chính phải ổn định chừng này giây mới nhận lại khách
    }
    return $s;
}

/** Kiểm tra vòng lặp phụ thuộc (qua proxy_tag hoặc balancer members) bắt đầu từ $targetTag */
function pxoHasCycle(string $targetTag, array $graph): bool {
    $visited = [];
    $dfs = function (string $cur) use (&$dfs, &$visited, $targetTag, $graph): bool {
        if (!isset($graph[$cur])) return false;
        $node = $graph[$cur];
        $deps = [];
        $pt = strtolower(trim((string)($node['proxy_tag'] ?? '')));
        if ($pt !== '') $deps[] = $pt;
        if (($node['protocol'] ?? '') === 'balancer') {
            foreach ((array)($node['settings']['members'] ?? []) as $m) {
                $mt = strtolower(trim((string)$m));
                if ($mt !== '') $deps[] = $mt;
            }
        }
        foreach ($deps as $d) {
            if ($d === $targetTag) return true;
            if (!isset($visited[$d])) {
                $visited[$d] = true;
                if ($dfs($d)) return true;
            }
        }
        return false;
    };
    return $dfs($targetTag);
}

function proxyOutRoute(string $action): void {
    switch ($action) {
    case 'admin_px_outbound_save':
        requireAdmin(); requirePost();
        $in = input(); $id = (int)($in['id'] ?? 0);
        $tag = trim(lstr('tag', 40));
        if (!preg_match('/^[A-Za-z0-9_.-]{1,40}$/D', $tag)) fail('Tag chỉ gồm chữ, số, dấu chấm, gạch ngang, gạch dưới (tối đa 40).');
        if (in_array(strtolower($tag), PXO_RESERVED, true)) fail('Tag này là tên có sẵn của nhân (direct, block…) — chọn tên khác.');
        $p = (string)($in['protocol'] ?? ''); if (!in_array($p, PXO_PROTOCOLS, true)) fail('Giao thức không hỗ trợ.');
        $s = pxoClean(is_array($in['settings'] ?? null) ? $in['settings'] : [], $p);
        $all = pxoByTag();
        foreach ($all as $t => $o) if ($t === strtolower($tag) && $o['id'] !== $id) fail('Tag này đã có outbound khác dùng.');
        if ($p === 'balancer') {
            if (count($s['members']) < 2) fail('Nhóm cân bằng tải (Balancer) cần chọn ít nhất 2 outbound thành viên.');
            $canonMembers = [];
            foreach ($s['members'] as $m) {
                $ml = strtolower((string)$m);
                if ($ml === strtolower($tag)) fail('Balancer không thể chứa chính nó làm thành viên.');
                if (!isset($all[$ml])) fail("Outbound thành viên \"$m\" không tồn tại.");
                $canonMembers[] = (string)$all[$ml]['tag'];
            }
            $s['members'] = $canonMembers;
            $chain = '';
        } else {
            if (($s['address'] ?? '') === '' || ($s['port'] ?? 0) < 1 || $s['port'] > 65535) fail('Nhập địa chỉ và cổng máy chủ đích.');
            if (in_array($p, ['vless', 'vmess', 'tuic'], true) && !preg_match('/^[0-9a-f-]{36}$/iD', (string)($s['uuid'] ?? ''))) fail('UUID không hợp lệ.');
            if (in_array($p, ['trojan', 'shadowsocks', 'hysteria2', 'anytls'], true) && ($s['password'] ?? '') === '') fail('Nhập mật khẩu.');
            if (($fb = strtolower((string)($s['fallback'] ?? ''))) !== '') {   // 2.42: đường dự phòng phải là direct hoặc outbound có sẵn, không phải chính nó
                if ($fb === strtolower($tag)) fail('Đường dự phòng không thể là chính outbound này.');
                if ($fb !== 'direct' && !isset($all[$fb])) fail('Outbound dự phòng "' . $s['fallback'] . '" không tồn tại.');
                $s['fallback'] = $fb === 'direct' ? 'direct' : (string)$all[$fb]['tag'];
            }
            if ($p === 'wireguard' && (($s['wg_secret'] ?? '') === '' || ($s['wg_peer'] ?? '') === '' || ($s['wg_address'] ?? '') === '')) fail('WireGuard cần khoá riêng, khoá công khai của peer và địa chỉ nội bộ.');
            if ($p === 'wireguard') {
                $s['wg_address'] = pxoWgAddr((string)$s['wg_address']);
                if ($s['wg_address'] === '') fail('Địa chỉ nội bộ WireGuard không hợp lệ (vd 10.0.0.2).');
                if (!pxoValidWgKey(trim((string)($s['wg_secret'] ?? ''))) || !pxoValidWgKey(trim((string)($s['wg_peer'] ?? '')))) {
                    fail('Khoá riêng (PrivateKey) và khoá công khai (PublicKey) của WireGuard phải đúng chuẩn Base64 32-byte (44 ký tự).');
                }
                $s['wg_secret'] = trim((string)$s['wg_secret']);
                $s['wg_peer'] = trim((string)$s['wg_peer']);
                $psk = trim((string)($s['wg_psk'] ?? ''));
                if ($psk !== '' && !pxoValidWgKey($psk)) {
                    fail('PresharedKey của WireGuard phải đúng chuẩn Base64 32-byte (44 ký tự).');
                }
                $s['wg_psk'] = $psk;
            }
            if (($s['tls'] ?? '') === 'reality' && ($s['pbk'] ?? '') === '') fail('Reality cần public key (pbk).');
            $chain = trim(lstr('proxy_tag', 40));
            if ($chain !== '') {
                if (strtolower($chain) === strtolower($tag)) fail('Outbound không thể xích qua chính nó.');
                if (!isset($all[strtolower($chain)])) fail('Outbound xích qua không tồn tại.');
                $chain = (string)$all[strtolower($chain)]['tag'];
            }
        }
        $graph = $all;
        if ($id) {
            foreach ($graph as $gt => $go) if ($go['id'] === $id) unset($graph[$gt]);
        }
        $graph[strtolower($tag)] = ['id' => $id, 'tag' => $tag, 'protocol' => $p, 'settings' => $s, 'proxy_tag' => $chain];
        if (pxoHasCycle(strtolower($tag), $graph)) fail('Xích proxy hoặc nhóm cân bằng tải (Balancer) bị vòng lặp phụ thuộc.');
        $vals = [$tag, trim(lstr('remark', 80)) ?: null, $p, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $chain ?: null, lnow()];
        if ($id) {
            $old = db()->prepare('SELECT tag FROM px_outbounds WHERE id = ?'); $old->execute([$id]); $oldTag = (string)$old->fetchColumn();
            db()->prepare('UPDATE px_outbounds SET tag=?, remark=?, protocol=?, settings=?, proxy_tag=?, updated_at=? WHERE id = ?')->execute([...$vals, $id]);
            if ($oldTag !== '' && $oldTag !== $tag) {   // đổi tag: cập nhật nơi đang dùng (kể cả trong danh sách members của balancer)
                db()->prepare('UPDATE px_nodes SET default_out = ? WHERE default_out = ?')->execute([$tag, $oldTag]);
                db()->prepare("UPDATE px_routes SET action_value = ? WHERE action = 'proxy' AND action_value = ?")->execute([$tag, $oldTag]);
                db()->prepare('UPDATE px_outbounds SET proxy_tag = ? WHERE proxy_tag = ?')->execute([$tag, $oldTag]);
                foreach (pxoAll() as $bo) {
                    if ($bo['protocol'] === 'balancer' && !empty($bo['settings']['members']) && is_array($bo['settings']['members'])) {
                        $changedM = false;
                        $newM = array_map(function ($m) use ($oldTag, $tag, &$changedM) {
                            if (strcasecmp((string)$m, $oldTag) === 0) { $changedM = true; return $tag; }
                            return $m;
                        }, $bo['settings']['members']);
                        if ($changedM) {
                            $bs = $bo['settings'];
                            $bs['members'] = $newM;
                            db()->prepare('UPDATE px_outbounds SET settings = ?, updated_at = ? WHERE id = ?')
                                ->execute([json_encode($bs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), lnow(), $bo['id']]);
                        }
                    }
                }
            }
            adminLog('px_outbound', "sửa outbound $tag ($p)");
        } else { db()->prepare('INSERT INTO px_outbounds (tag, remark, protocol, settings, proxy_tag, updated_at, created_at) VALUES (?,?,?,?,?,?,?)')->execute([...$vals, lnow()]); adminLog('px_outbound', "thêm outbound $tag ($p)"); }
        out(['ok' => true, 'outbounds' => pxoAll()]);

    case 'admin_px_outbound_del':
        requireAdmin(); requirePost();
        $s = db()->prepare('SELECT * FROM px_outbounds WHERE id = ?'); $s->execute([int_in('id')]); $o = $s->fetch(); if (!$o) fail('Không có outbound này.', 404);
        $t = $o['tag']; $use = [];
        foreach (pxNodes() as $n) if (strcasecmp((string)($n['default_out'] ?? ''), $t) === 0) $use[] = 'node ' . $n['name'];
        $q = db()->prepare("SELECT remarks FROM px_routes WHERE action = 'proxy' AND action_value = ?"); $q->execute([$t]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $x) $use[] = 'quy tắc ' . $x;
        $q = db()->prepare('SELECT tag FROM px_outbounds WHERE proxy_tag = ?'); $q->execute([$t]); foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $x) $use[] = 'outbound ' . $x;
        foreach (pxoAll() as $bo) {
            if ($bo['protocol'] === 'balancer') {
                foreach ((array)($bo['settings']['members'] ?? []) as $m) {
                    if (strcasecmp((string)$m, $t) === 0) { $use[] = 'balancer ' . $bo['tag']; break; }
                }
            }
        }
        if ($use) fail('Outbound đang được dùng bởi: ' . implode(', ', $use) . '.');
        db()->prepare('DELETE FROM px_outbounds WHERE id = ?')->execute([$o['id']]);
        adminLog('px_outbound', "xoá outbound $t");
        out(['ok' => true, 'outbounds' => pxoAll()]);

    case 'admin_px_outbound_warp':
        requireAdmin(); requirePost();
        out(['settings' => pxoWarp()]);
    }
}

/* ======================= 11.48 · WireGuard chạy bằng kernel Linux trên máy node ======================= */
/* Xray (gVisor) xử lý WireGuard hoàn toàn bằng CPU → node 1 nhân bị nghẽn. Bật "WireGuard của hệ điều hành":
 *  - script xbn-kcfg (v2) trên node tải /api/v2/server/wgconf, dựng card sgw<id> bằng wg-quick (Table = off) + bảng định tuyến riêng theo oif
 *  - panel KHÔNG gửi outbound wireguard nữa mà thêm vào custom_config một outbound freedom gắn card đó (sockopt.interface) cùng tag
 *  → TCP lẫn UDP đi qua WireGuard của kernel, Xray chỉ còn việc chuyển tiếp. */
const PXO_KCFG_VER = 2;
function pxoIfName(array $o): string { return 'sgw' . (int)$o['id']; }
function pxoMark(array $o): int { return 51000 + (int)$o['id']; }
/** Outbound này có thể chạy bằng kernel không (lý do nếu không) */
function pxoOsBlocker(array $o): ?string {
    $s = $o['settings'];
    if ($o['protocol'] !== 'wireguard' || empty($s['wg_os'])) return 'off';
    if (($s['wg_reserved'] ?? '') !== '') return 'WireGuard của hệ điều hành không hỗ trợ "reserved" (WARP) — bỏ reserved hoặc tắt tuỳ chọn này.';
    if ($o['proxy_tag'] !== '') return 'Không xích proxy được khi chạy bằng WireGuard của hệ điều hành.';
    return null;
}
/** Node đã cài script v2 và còn chạy (lấy cấu hình trong 10 phút gần đây) */
function pxoNodeScriptOk(array $n): bool {
    $w = is_array($n['kcfg_wg'] ?? null) ? $n['kcfg_wg'] : (pxJ($n['kcfg_wg'] ?? null, []) ?: []);
    // 11.49.2: script v4 báo cc = instance của node đã gắn custom_config — chưa gắn thì chưa chuyển (node thiếu outbound sẽ không khởi động được)
    if ((int)($w['v'] ?? 0) >= 4 && empty($w['cc'])) return false;
    return (int)($w['v'] ?? 0) >= PXO_KCFG_VER && !empty($n['kcfg_at']) && strtotime($n['kcfg_at'] . ' UTC') > time() - 600;
}
/** Tag outbound mà node dùng (mặc định + quy tắc "proxy" + xích + balancer), theo thứ tự phụ thuộc */
function pxoNodeTags(array $node): array {
    $byTag = pxoByTag(); $want = [];
    $def = strtolower((string)($node['default_out'] ?? '')); if ($def !== '' && isset($byTag[$def])) $want[] = $def;
    $ids = is_array($node['route_ids'] ?? null) ? $node['route_ids'] : (pxJ($node['route_ids'] ?? null, []) ?: []);
    if ($ids) foreach (db()->query('SELECT action, action_value FROM px_routes WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')')->fetchAll() as $x)
        if ($x['action'] === 'proxy' && isset($byTag[strtolower((string)$x['action_value'])])) $want[] = strtolower((string)$x['action_value']);
    $order = []; $seen = [];
    $visit = function (string $t) use (&$visit, &$order, &$seen, $byTag) {
        if (isset($seen[$t]) || !isset($byTag[$t])) return;
        $seen[$t] = 1;
        if ($byTag[$t]['protocol'] === 'balancer') {
            foreach ((array)($byTag[$t]['settings']['members'] ?? []) as $m) {
                $mt = strtolower(trim((string)$m));
                if ($mt !== '') $visit($mt);
            }
        }
        $pt = strtolower($byTag[$t]['proxy_tag']);
        if ($pt !== '') $visit($pt);
        $order[] = $t;
    };
    foreach ($want as $t) $visit($t);
    return array_map(fn($t) => $byTag[$t], $order);
}
/** Outbound WireGuard-kernel mà node này cần dựng card (nhân xray) */
function pxoOsOutbounds(array $node): array {
    if (($node['kernel'] ?? '') !== 'xray') return [];
    return array_values(array_filter(pxoNodeTags($node), fn($o) => pxoOsBlocker($o) === null));
}
/** Nội dung cho script: mỗi card một khối "### IF sgw<id>" + cấu hình wg-quick (script chỉ nhận đúng các khoá an toàn, tự thêm Table = off) */
function pxoWgConfText(array $node): string {
    $out = "# sweetgram wg v" . PXO_KCFG_VER . "\n";
    foreach (pxoOsOutbounds($node) as $o) {
        $s = $o['settings']; $addr = (string)($s['address'] ?? ''); $port = (int)($s['port'] ?? 0);
        $ifa = pxoWgAddr((string)($s['wg_address'] ?? '')); $v6 = str_contains($ifa, ':');
        $out .= '### IF ' . pxoIfName($o) . "\n[Interface]\nPrivateKey = " . preg_replace('/[^A-Za-z0-9+\/=]/', '', (string)($s['wg_secret'] ?? '')) . "\nAddress = " . preg_replace('/[^0-9a-fA-F.:\/, ]/', '', $ifa)
            . "\nMTU = " . max(1200, min(1500, (int)($s['mtu'] ?? 0) ?: 1280)) . "\n[Peer]\nPublicKey = " . preg_replace('/[^A-Za-z0-9+\/=]/', '', (string)($s['wg_peer'] ?? ''))
            . (($s['wg_psk'] ?? '') !== '' ? "\nPresharedKey = " . preg_replace('/[^A-Za-z0-9+\/=]/', '', (string)$s['wg_psk']) : '')
            . "\nEndpoint = " . preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (str_contains($addr, ':') && !str_starts_with($addr, '[') ? '[' . $addr . ']' : $addr) . ':' . $port)
            . "\nAllowedIPs = 0.0.0.0/0" . ($v6 ? ', ::/0' : '') . "\nPersistentKeepalive = 25\n";
    }
    return $out;
}
/** Outbound freedom đi qua card kernel — đưa vào custom_config (xboard-node nối thêm outbound của custom_config, giữ nguyên streamSettings) */
function pxoOsXray(array $o): array {
    $v6 = str_contains(pxoWgAddr((string)($o['settings']['wg_address'] ?? '')), ':');
    // 2.0.2: TCP keepalive 30 s — giữ kết nối lâu (MQTT của Messenger, Zalo…) qua NAT của mạng đầu ra, không bị cắt âm thầm khi rảnh
    return ['tag' => $o['tag'], 'protocol' => 'freedom', 'settings' => ['domainStrategy' => $v6 ? 'UseIP' : 'UseIPv4'], 'streamSettings' => ['sockopt' => ['mark' => pxoMark($o)]]];   // 2.0.3: bỏ tcpKeepAlive (nghi làm node mất mạng)   // đánh dấu gói → bảng định tuyến riêng của card (card mất thì unreachable, không lọt ra IP node)
}
