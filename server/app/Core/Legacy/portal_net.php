<?php
/* 2.58 · Nhà mạng (ASN), bug host theo nhà mạng + kiểm tra, khách tự đo node */

/* ======================= 1. Nhận diện nhà mạng theo ASN ======================= */
/** Nhà mạng Việt Nam và ASN (nguồn: bgp.he.net / bgp.tools). Admin bổ sung ASN qua setting nx_asn_extra: "viettel:24086, fpt:131353" */
const NX_CARRIERS = [
    'viettel' => ['name' => 'Viettel', 'asn' => [7552, 38731]],
    'vinaphone' => ['name' => 'VNPT / Vinaphone', 'asn' => [45899, 7643, 135905]],
    'mobifone' => ['name' => 'Mobifone', 'asn' => [131429, 45896]],
    'vietnamobile' => ['name' => 'Vietnamobile', 'asn' => [38247]],
    'fpt' => ['name' => 'FPT', 'asn' => [18403]],
    'cmc' => ['name' => 'CMC', 'asn' => [45903]],
];
function nxCarriers(): array {
    $c = NX_CARRIERS;
    foreach (preg_split('/[\s,;]+/', strtolower((string)setting('nx_asn_extra', ''))) as $x) {
        if (preg_match('/^([a-z]+):(?:as)?(\d{1,10})$/D', $x, $m) && isset($c[$m[1]]) && !in_array((int)$m[2], $c[$m[1]]['asn'], true)) $c[$m[1]]['asn'][] = (int)$m[2];
    }
    return $c;
}
function nxCarrierName(?string $k): string { return $k ? (nxCarriers()[$k]['name'] ?? $k) : 'Khác'; }

/** Tải danh sách dải IP của từng ASN từ RIPEstat (miễn phí, không cần khoá) — chạy mỗi ngày, lưu cache 8 ngày */
function nxPrefixRefresh(bool $force = false): array {
    if (!$force && ($at = (int)setting('nx_pfx_at', '0')) && time() - $at < 86400) return [];
    $v4 = []; $v6 = []; $ok = 0; $err = [];
    foreach (nxCarriers() as $k => $c) foreach ($c['asn'] as $asn) {
        [$code, , $j] = ptHttp('https://stat.ripe.net/data/announced-prefixes/data.json?resource=AS' . $asn, 'GET', null, ['Accept: application/json'], 25);
        if ($code !== 200 || !is_array($j['data']['prefixes'] ?? null)) { $err[] = "AS$asn"; continue; }
        $ok++;
        foreach ($j['data']['prefixes'] as $p) {
            $px = (string)($p['prefix'] ?? ''); if (!preg_match('#^([0-9a-fA-F:.]+)/(\d{1,3})$#D', $px, $m)) continue;
            $bin = @inet_pton($m[1]); $len = (int)$m[2]; if ($bin === false) continue;
            if (strlen($bin) === 4) {
                if ($len < 8 || $len > 32) continue;
                $s = unpack('N', $bin)[1] & (0xFFFFFFFF << (32 - $len)) & 0xFFFFFFFF;
                $v4[] = [$s, $s + (1 << (32 - $len)) - 1, $k];
            } elseif ($len >= 16 && $len <= 64) $v6[] = [bin2hex(substr($bin, 0, 8)), $len, $k];
        }
    }
    if (!$ok) { error_log('[vpn] nx prefixes: RIPEstat lỗi ' . implode(',', $err)); return []; }
    usort($v4, fn($a, $b) => $a[0] <=> $b[0]);
    cache()->put('nx_pfx', ['v4' => $v4, 'v6' => $v6], 8 * 86400);
    setSetting('nx_pfx_at', (string)time()); setSetting('nx_pfx_n', (string)(count($v4) + count($v6)));
    return ['nx_prefixes:' . (count($v4) + count($v6))];
}
/** Nhà mạng của một IP (khoá trong NX_CARRIERS) hoặc null */
function nxCarrierOf(string $ip): ?string {
    static $memo = []; if (array_key_exists($ip, $memo)) return $memo[$ip];
    $db = cache()->get('nx_pfx'); if (!is_array($db)) return $memo[$ip] = null;
    $bin = @inet_pton($ip); if ($bin === false) return $memo[$ip] = null;
    if (strlen($bin) === 4) {
        $n = unpack('N', $bin)[1]; $a = $db['v4']; $lo = 0; $hi = count($a) - 1; $hit = null;
        while ($lo <= $hi) {   // dải lớn nhất có điểm đầu ≤ IP, rồi lùi vài bước phòng dải lồng nhau
            $mid = ($lo + $hi) >> 1;
            if ($a[$mid][0] <= $n) { $hit = $mid; $lo = $mid + 1; } else $hi = $mid - 1;
        }
        for ($i = $hit, $k = 0; $i !== null && $i >= 0 && $k < 64; $i--, $k++) if ($n >= $a[$i][0] && $n <= $a[$i][1]) return $memo[$ip] = $a[$i][2];
        return $memo[$ip] = null;
    }
    $h = bin2hex(substr($bin, 0, 8)); $best = null; $bl = -1;
    foreach ($db['v6'] as [$p, $len, $k]) {
        $nib = intdiv($len, 4); $rest = $len % 4;
        if (strncmp($h, $p, $nib) !== 0) continue;
        if ($rest) { $mask = (0xF << (4 - $rest)) & 0xF; if ((hexdec($h[$nib]) & $mask) !== (hexdec($p[$nib]) & $mask)) continue; }
        if ($len > $bl) { $best = $k; $bl = $len; }
    }
    return $memo[$ip] = $best;
}

/* ======================= 2. Thống kê theo nhà mạng + phát hiện nhà mạng đang chặn ======================= */
/** Mỗi 10 phút: đếm khách online theo nhà mạng × node (từ IP khách node báo), nhớ nhà mạng gần nhất của khách; so với 7 ngày trước để cảnh báo */
function nxCarrierTick(): array {
    $done = nxPrefixRefresh();
    $now = function_exists('auNow') ? auNow() : time();
    if ((int)gmdate('i', $now) % 10 !== 7 || !is_array(cache()->get('nx_pfx'))) return $done;
    $s = db()->prepare('SELECT node_id, user_id, ips FROM px_alive WHERE at > ?'); $s->execute([gmdate('Y-m-d H:i:s', $now - 600)]);
    $cnt = []; $users = []; $ucar = cache()->get('nx_ucar'); $ucar = is_array($ucar) ? $ucar : [];
    foreach ($s->fetchAll() as $r) {
        $uid = (int)$r['user_id']; $nid = (int)$r['node_id']; if ($uid <= 0) continue;
        $car = null; foreach (array_slice((array)json_decode((string)$r['ips'], true), 0, 4) as $ip) if (($car = nxCarrierOf((string)$ip)) !== null) break;
        $car = $car ?? 'other';
        if (!isset($users[$car][$uid])) { $users[$car][$uid] = 1; $cnt[$car]['_'] = ($cnt[$car]['_'] ?? 0) + 1; }
        $cnt[$car][$nid] = ($cnt[$car][$nid] ?? 0) + 1;
        if ($car !== 'other') $ucar[$uid] = $car;
    }
    if (count($ucar) > 100000) $ucar = array_slice($ucar, -100000, null, true);
    cache()->put('nx_ucar', $ucar, 30 * 86400);
    $hk = 'nx_cs:' . gmdate('YmdH', $now); $prev = cache()->get($hk);
    if (is_array($prev)) foreach ($prev as $c => $m) foreach ($m as $n => $v) $cnt[$c][$n] = max($cnt[$c][$n] ?? 0, $v);   // giữ đỉnh trong giờ
    cache()->put($hk, $cnt, 8 * 86400);
    return array_merge($done, nxCarrierAlerts($now, $cnt));
}
/** Nhà mạng tụt mạnh so với cùng giờ 7 ngày trước trong khi nhà mạng khác vẫn bình thường → có thể đang bị chặn */
function nxCarrierAlerts(int $now, array $cur): array {
    $base = []; $days = 0;
    for ($d = 1; $d <= 7; $d++) { $h = cache()->get('nx_cs:' . gmdate('YmdH', $now - $d * 86400)); if (!is_array($h)) continue; $days++; foreach ($h as $c => $m) foreach ($m as $n => $v) $base[$c][$n] = ($base[$c][$n] ?? 0) + $v; }
    if ($days < 3) return [];
    foreach ($base as $c => $m) foreach ($m as $n => $v) $base[$c][$n] = $v / $days;
    $ratio = fn($c, $n) => ($base[$c][$n] ?? 0) > 0 ? ($cur[$c][$n] ?? 0) / $base[$c][$n] : 1.0;
    $msgs = []; $blk = cache()->get('nx_blk'); $blk = is_array($blk) ? $blk : [];
    foreach ($blk as $c => $m) foreach ($m as $n => $until) if ($until <= $now) unset($blk[$c][$n]);
    $others = function (string $skip, $n) use ($base, $cur): float { $b = 0; $x = 0; foreach ($base as $c => $m) if ($c !== $skip && $c !== 'other') { $b += $m[$n] ?? 0; $x += $cur[$c][$n] ?? 0; } return $b > 0 ? $x / $b : 1.0; };
    $names = []; foreach (db()->query('SELECT id, name FROM px_nodes')->fetchAll() as $r) $names[(int)$r['id']] = $r['name'];
    foreach ($base as $c => $m) {
        if ($c === 'other') continue;
        if (($m['_'] ?? 0) >= 10 && $ratio($c, '_') < 0.4 && $others($c, '_') > 0.7) $msgs["$c:_"] = '📉 Khách ' . nxCarrierName($c) . ' online giảm còn ' . round($ratio($c, '_') * 100) . '% so với cùng giờ tuần trước, nhà mạng khác vẫn bình thường — có thể ' . nxCarrierName($c) . ' đang chặn.';
        foreach ($m as $n => $v) if ($n !== '_' && $v >= 5 && ($cur[$c][$n] ?? 0) === 0 && $others($c, $n) > 0.6 && ($blk[$c][(int)$n] = $now + 3 * 3600))   // 2.59: đánh dấu để link đăng ký né node này cho khách nhà mạng đó
            $msgs["$c:$n"] = '🚧 Không còn khách ' . nxCarrierName($c) . ' nào trên node ' . ($names[(int)$n] ?? "#$n") . ' (thường ~' . round($v) . ') trong khi nhà mạng khác vẫn vào được — có thể ' . nxCarrierName($c) . ' đang chặn node này.';
    }
    cache()->put('nx_blk', $blk, 6 * 3600);
    $sent = [];
    foreach ($msgs as $k => $t) if (cache()->add('nx_alert:' . $k, 1, 3 * 3600)) { $sent[] = $t; if (function_exists('opsEvent') && str_contains($k, ':') && ($n = (int)explode(':', $k)[1]) > 0) opsEvent($n, 'carrier', 'warn', $t); }
    if ($sent && function_exists('ptAdminTg')) ptAdminTg(implode("\n", $sent));
    $log = json_decode((string)setting('nx_alerts', ''), true) ?: [];
    foreach ($sent as $t) array_unshift($log, ['at' => gmdate('c', $now), 'text' => $t]);
    if ($sent) setSetting('nx_alerts', json_encode(array_slice($log, 0, 30), JSON_UNESCAPED_UNICODE));
    if ($sent && function_exists('flAiBlock')) try { flAiBlock(true); } catch (\Throwable $e) {}   // 2.59: AI nhận diện kiểu chặn (tối đa 6 giờ / lần)
    return $sent ? ['carrier_alert:' . count($sent)] : [];
}
/** Báo cáo cho admin: khách online theo nhà mạng (giờ hiện tại + 7 ngày), lưu lượng 7 ngày theo nhà mạng, theo node */
function nxCarrierReport(): array {
    $now = function_exists('auNow') ? auNow() : time();
    $series = []; $hours = [];
    for ($i = 167; $i >= 0; $i--) {
        $t = $now - $i * 3600; $hours[] = gmdate('c', $t - $t % 3600);
        $h = cache()->get('nx_cs:' . gmdate('YmdH', $t)); $h = is_array($h) ? $h : [];
        foreach (array_keys(nxCarriers()) + ['other' => 'other'] as $c) $series[$c][] = (int)($h[$c]['_'] ?? 0);
    }
    $cur = cache()->get('nx_cs:' . gmdate('YmdH', $now)) ?: cache()->get('nx_cs:' . gmdate('YmdH', $now - 3600)) ?: [];
    $names = []; foreach (db()->query('SELECT id, name FROM px_nodes WHERE parent_id IS NULL')->fetchAll() as $r) $names[(int)$r['id']] = $r['name'];
    $byNode = [];
    foreach ($cur as $c => $m) foreach ($m as $n => $v) if ($n !== '_' && isset($names[(int)$n])) $byNode[(int)$n][$c] = $v;
    // lưu lượng 7 ngày: gán mỗi khách vào nhà mạng gần nhất đã thấy
    $ucar = cache()->get('nx_ucar'); $ucar = is_array($ucar) ? $ucar : []; $traffic = [];
    $s = db()->prepare('SELECT user_id, SUM(u + d) b FROM px_stat WHERE day >= ? GROUP BY user_id'); $s->execute([gmdate('Y-m-d', $now - 7 * 86400)]);
    foreach ($s->fetchAll() as $r) { $c = $ucar[(int)$r['user_id']] ?? 'other'; $traffic[$c] = ($traffic[$c] ?? 0) + (int)$r['b']; }
    $out = [];
    foreach (nxCarriers() + ['other' => ['name' => 'Khác / không rõ', 'asn' => []]] as $k => $c) {
        $ser = $series[$k] ?? [];
        $out[] = ['key' => $k, 'name' => $c['name'], 'asn' => $c['asn'], 'now' => (int)($cur[$k]['_'] ?? 0), 'peak7' => $ser ? max($ser) : 0,
            'traffic7_gb' => round(($traffic[$k] ?? 0) / 1073741824, 2), 'series' => $ser];
    }
    $nodes = []; foreach ($byNode as $n => $m) { arsort($m); $nodes[] = ['id' => $n, 'name' => $names[$n], 'carriers' => $m]; }
    usort($nodes, fn($a, $b) => array_sum($b['carriers']) <=> array_sum($a['carriers']));
    return ['carriers' => $out, 'hours' => $hours, 'nodes' => $nodes, 'alerts' => json_decode((string)setting('nx_alerts', ''), true) ?: [],
        'prefixes' => (int)setting('nx_pfx_n', '0'), 'prefix_at' => ($t = (int)setting('nx_pfx_at', '0')) ? gmdate('c', $t) : null, 'extra' => (string)setting('nx_asn_extra', '')];
}

/* ======================= 3. Bug host theo nhà mạng + kiểm tra ======================= */
/** Danh sách tên miền gợi ý có gắn nhà mạng: [['host', 'carriers' => [...], 'note']]. Lưu ở px_custom_sni_tags (JSON) */
function nxSniTags(): array {
    $t = json_decode((string)setting('px_custom_sni_tags', ''), true); $t = is_array($t) ? $t : [];
    $out = []; $valid = array_keys(nxCarriers());
    foreach (pxCustomSniHosts() as $h) {
        $x = $t[$h] ?? [];
        $out[] = ['host' => $h, 'carriers' => array_values(array_intersect((array)($x['carriers'] ?? []), $valid)), 'note' => mb_substr((string)($x['note'] ?? ''), 0, 80)];
    }
    return $out;
}
function nxSniTagsSave(array $rows): void {
    $valid = array_keys(nxCarriers()); $t = []; $hosts = [];
    foreach (array_slice($rows, 0, 30) as $r) {
        $h = strtolower(trim((string)($r['host'] ?? ''))); if ($h === '') continue;
        if (!pxCustomSniValid($h)) fail("Tên miền gợi ý không hợp lệ: $h");
        if (in_array($h, $hosts, true)) continue;
        $hosts[] = $h; $t[$h] = ['carriers' => array_values(array_intersect((array)($r['carriers'] ?? []), $valid)), 'note' => mb_substr(trim((string)($r['note'] ?? '')), 0, 80)];
    }
    setSetting('px_custom_sni_hosts', implode(',', $hosts));
    setSetting('px_custom_sni_tags', json_encode($t, JSON_UNESCAPED_UNICODE));
}
/** Kiểm tra tên miền từ máy chủ: DNS, bắt tay TLS (1.3 cho REALITY), chứng chỉ khớp tên, thời gian. Cache 10 phút */
function nxSniCheck(string $host): array {
    if (!pxCustomSniValid($host)) fail('Tên miền không hợp lệ.');
    if (is_array($c = cache()->get('nx_snichk:' . $host))) return $c + ['cached' => true];
    $r = ['host' => $host, 'dns' => [], 'tls' => false, 'tls13' => false, 'cert_ok' => false, 'ms' => null, 'err' => ''];
    try { [, , $ip] = vpnAssertSafeExternalUrl("https://$host/"); $r['dns'] = [$ip]; }
    catch (\Throwable $e) { $r['err'] = 'Không phân giải được tên miền, hoặc tên miền trỏ về mạng nội bộ.'; cache()->put('nx_snichk:' . $host, $r, 600); return $r; }
    $try = function (int $method, bool $verify) use ($host, $ip): array {
        $ctx = stream_context_create(['ssl' => ['peer_name' => $host, 'SNI_enabled' => true, 'verify_peer' => $verify, 'verify_peer_name' => $verify, 'crypto_method' => $method,
            'cafile' => (function_exists('openssl_get_cert_locations') ? (openssl_get_cert_locations()['default_cert_file'] ?? null) : null)]]);
        $t0 = microtime(true); $addr = str_contains($ip, ':') ? "[$ip]" : $ip;
        $s = @stream_socket_client("ssl://$addr:443", $no, $str, 5, STREAM_CLIENT_CONNECT, $ctx);
        $ms = (int)round((microtime(true) - $t0) * 1000);
        if ($s) { fclose($s); return [true, $ms, '']; }
        return [false, $ms, (string)$str];
    };
    $t13 = defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0;
    $any = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | $t13;
    [$ok, $ms] = $try($any, true);
    if ($ok) { $r['tls'] = $r['cert_ok'] = true; $r['ms'] = $ms; }
    else { [$ok2, $ms2, $e2] = $try($any, false); $r['tls'] = $ok2; $r['ms'] = $ok2 ? $ms2 : null; if (!$ok2) $r['err'] = 'Không bắt tay TLS được' . ($e2 !== '' ? ': ' . mb_substr($e2, 0, 80) : ''); }
    if ($r['tls'] && $t13) { [$ok3] = $try($t13, false); $r['tls13'] = $ok3; }
    cache()->put('nx_snichk:' . $host, $r, 600);
    return $r;
}

/* ======================= 4. Khách tự đo node + ưu tiên ======================= */
/** Node khách đo được: tên, địa chỉ, cổng (đã có sẵn trong link đăng ký của khách) */
function nxProbeTargets(array $u): array {
    $out = [];
    foreach (pxUserServers($u) as $sv) {
        $host = (string)($sv['host'] ?? ''); $port = (int)($sv['port'] ?? 0); if ($host === '' || $port <= 0) continue;
        $id = (int)($sv['id'] ?? 0); if ($id <= 0) continue;
        $out[] = ['id' => $id, 'name' => (string)$sv['name'], 'host' => $host, 'port' => $port, 'type' => (string)($sv['type'] ?? '')];
        if (count($out) >= 40) break;
    }
    return $out;
}
function nxPrefNodes(int $pxUserId): array {
    if (!function_exists('insCol') || !insCol('px_users', 'pref_nodes')) return [];
    $s = db()->prepare('SELECT pref_nodes FROM px_users WHERE id = ?'); $s->execute([$pxUserId]);
    return array_values(array_filter(array_map('intval', explode(',', (string)$s->fetchColumn())), fn($x) => $x > 0));
}

/* ======================= Tick + route ======================= */
function nxTick(): array {
    $done = [];
    foreach (['nxCarrierTick'] as $f) { try { $done = array_merge($done, $f()); } catch (\Throwable $e) { if ($e instanceof \App\Core\ApiResponse) continue; error_log("[vpn] $f " . $e->getMessage()); } }
    return $done;
}
/** Cổng khách */
function nxPortalRoute(string $action): void {
    switch ($action) {
    case 'pt_sni_check':
        $a = ptRequire(); requirePost(); ptRate('snichk:' . $a['id'], 15);
        out(nxSniCheck(strtolower(trim((string)(input()['host'] ?? '')))));
    case 'pt_nodes_probe':
        $a = ptRequire(); session_write_close_compat(); $u = ptPx($a); if (!$u) out(['nodes' => [], 'pref' => []]);
        out(['nodes' => nxProbeTargets($u), 'pref' => nxPrefNodes((int)$u['id']), 'carrier' => nxCarrierName(nxCarrierOf(clientIp()))]);
    case 'pt_nodes_pref':
        $a = ptRequire(); requirePost(); ptRate('npref:' . $a['id'], 20); $u = ptPx($a); if (!$u) fail('Bạn chưa có gói nào.');
        $allowed = array_column(nxProbeTargets($u), 'id');
        $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)(input()['ids'] ?? [])), fn($x) => in_array($x, $allowed, true)))), 0, 3);
        db()->prepare('UPDATE px_users SET pref_nodes = ?, updated_at = ? WHERE id = ?')->execute([$ids ? implode(',', $ids) : null, lnow(), $u['id']]);
        out(['ok' => true, 'pref' => $ids]);
    }
}
/** Trang quản trị */
function nxOpsRoute(string $action, array $me): void {
    switch ($action) {
    case 'admin_ops_carriers':
        session_write_close_compat(); out(nxCarrierReport());
    case 'admin_ops_carriers_save':
        requirePost(); $in = input();
        if (array_key_exists('extra', $in)) {
            $ex = trim((string)$in['extra']);
            foreach (preg_split('/[\s,;]+/', strtolower($ex)) as $x) if ($x !== '' && !preg_match('/^([a-z]+):(?:as)?\d{1,10}$/D', $x, $m)) fail("Sai định dạng: $x (vd: viettel:24086)");
            setSetting('nx_asn_extra', mb_substr($ex, 0, 500));
        }
        if (!empty($in['refresh'])) { if (!cache()->add('nx_refresh_manual', 1, 60)) fail('Vừa cập nhật — đợi 1 phút.'); nxPrefixRefresh(true); }
        out(nxCarrierReport());
    }
}
