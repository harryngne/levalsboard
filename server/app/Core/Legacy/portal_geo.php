<?php
/* 2.60 · Chặn kết nối theo quốc gia (levals-node ≥ 0.66 GeoGate).
 *
 * Panel lấy dải IP của các quốc gia được phép từ RIPEstat (country-resource-list), gửi cho các node được chọn ở trường
 * `geo_allow`. Node từ chối khách kết nối từ IP ngoài các dải đó (TCP và UDP), trừ khách ngoại lệ (`geo_any` trong danh sách
 * người dùng), máy trung chuyển và IP nội bộ. Dùng để chặn link bị lộ / bán lại ra nước ngoài.
 *
 * setting geo_cfg = {countries: ["VN"], nodes: [id…], exempt: [px_user_id…]} · geo_pfx_<CC> = {at, v4: [...], v6: [...]} */

const GEO_COUNTRIES = ['VN' => 'Việt Nam', 'LA' => 'Lào', 'KH' => 'Campuchia', 'TH' => 'Thái Lan', 'SG' => 'Singapore', 'MY' => 'Malaysia', 'ID' => 'Indonesia', 'PH' => 'Philippines',
    'CN' => 'Trung Quốc', 'HK' => 'Hồng Kông', 'TW' => 'Đài Loan', 'JP' => 'Nhật Bản', 'KR' => 'Hàn Quốc', 'US' => 'Mỹ', 'AU' => 'Úc', 'DE' => 'Đức', 'FR' => 'Pháp', 'GB' => 'Anh', 'CA' => 'Canada'];
const GEO_NODE_MIN = '0.66.0';

function geoCfg(): array {
    $c = json_decode((string)setting('geo_cfg', ''), true); $c = is_array($c) ? $c : [];
    $cc = array_values(array_unique(array_filter(array_map(fn($x) => strtoupper(trim((string)$x)), (array)($c['countries'] ?? ['VN'])), fn($x) => (bool)preg_match('/^[A-Z]{2}$/D', $x))));
    return ['countries' => $cc ?: ['VN'], 'nodes' => array_values(array_unique(array_map('intval', (array)($c['nodes'] ?? [])))), 'exempt' => array_values(array_unique(array_map('intval', (array)($c['exempt'] ?? []))))];
}
function geoNow(): int { return function_exists('auNow') ? auNow() : time(); }

/** Dải IP của một quốc gia (đệm 7 ngày; RIPEstat lỗi thì giữ bản cũ) */
function geoPrefixes(string $cc, bool $refresh = false): ?array {
    $cc = strtoupper($cc); if (!preg_match('/^[A-Z]{2}$/D', $cc)) return null;
    $have = json_decode((string)setting('geo_pfx_' . $cc, ''), true); $have = is_array($have) ? $have : null;
    if (!$refresh && $have && geoNow() - (int)$have['at'] < 7 * 86400) return $have;
    [$code, , $j] = ptHttp('https://stat.ripe.net/data/country-resource-list/data.json?v4_format=prefix&resource=' . $cc, 'GET', null, ['Accept: application/json'], 30);
    $r = $j['data']['resources'] ?? null;
    if ($code !== 200 || !is_array($r)) { error_log("[vpn] geo prefixes $cc: RIPEstat HTTP $code"); return $have; }
    $ok = fn($p) => (bool)preg_match('#^[0-9a-fA-F:.]+/\d{1,3}$#D', (string)$p);
    $v4 = array_values(array_filter((array)($r['ipv4'] ?? []), fn($p) => $ok($p) && str_contains((string)$p, '.')));
    $v6 = array_values(array_filter((array)($r['ipv6'] ?? []), fn($p) => $ok($p) && str_contains((string)$p, ':')));
    if (!$v4 && !$v6) return $have;
    $out = ['at' => geoNow(), 'v4' => $v4, 'v6' => $v6];
    setSetting('geo_pfx_' . $cc, json_encode($out, JSON_UNESCAPED_SLASHES));
    return $out;
}

/** Danh sách dải IP gửi cho node (rỗng = node không bật / chưa có dữ liệu → node để tắt) */
function geoAllowFor(array $node): array {
    $c = geoCfg(); if (!in_array((int)$node['id'], $c['nodes'], true)) return [];
    $l = [];
    foreach ($c['countries'] as $cc) { $p = json_decode((string)setting('geo_pfx_' . $cc, ''), true); if (is_array($p)) $l = array_merge($l, (array)$p['v4'], (array)$p['v6']); }
    return array_values(array_unique($l));
}
function geoNodeConfig(array $node, array &$r): void { if ($l = geoAllowFor($node)) $r['geo_allow'] = $l; }
/** Khách ngoại lệ cho node (chỉ khi node đang bật) — map px_user_id → true */
function geoExemptFor(array $node): array {
    $c = geoCfg(); if (!$c['exempt'] || !in_array((int)$node['id'], $c['nodes'], true)) return [];
    return array_fill_keys($c['exempt'], true);
}

/** Đổi email / tên tài khoản → px_user_id */
function geoResolveUsers(array $names): array {
    $ids = []; $miss = [];
    foreach ($names as $n) {
        $n = trim((string)$n); if ($n === '') continue;
        $s = db()->prepare('SELECT px_user_id FROM pt_accounts WHERE email = ? AND px_user_id IS NOT NULL'); $s->execute([strtolower($n)]); $id = (int)$s->fetchColumn();
        if (!$id) { $s = db()->prepare('SELECT id FROM px_users WHERE name = ?'); $s->execute([$n]); $id = (int)$s->fetchColumn(); }
        if ($id) $ids[] = $id; else $miss[] = $n;
    }
    return [array_values(array_unique($ids)), $miss];
}
function geoUserNames(array $ids): array {
    $out = [];
    foreach ($ids as $id) {
        $s = db()->prepare('SELECT a.email FROM pt_accounts a WHERE a.px_user_id = ?'); $s->execute([$id]); $e = $s->fetchColumn();
        if (!$e) { $s = db()->prepare('SELECT name FROM px_users WHERE id = ?'); $s->execute([$id]); $e = $s->fetchColumn(); }
        if ($e) $out[] = (string)$e;
    }
    return $out;
}

function geoOut(): array {
    $c = geoCfg(); $pf = [];
    foreach ($c['countries'] as $cc) { $p = json_decode((string)setting('geo_pfx_' . $cc, ''), true); $pf[] = ['cc' => $cc, 'name' => GEO_COUNTRIES[$cc] ?? $cc, 'v4' => is_array($p) ? count((array)$p['v4']) : 0, 'v6' => is_array($p) ? count((array)$p['v6']) : 0, 'at' => is_array($p) ? gmdate('c', (int)$p['at']) : null]; }
    $nodes = [];
    foreach (pxNodes() as $n) {
        if (!empty($n['parent_id'])) continue;
        $m = is_array($n['metrics'] ?? null) ? $n['metrics'] : (json_decode((string)($n['metrics'] ?? ''), true) ?: []);
        $ver = (string)($n['node_ver'] ?? '');
        $nodes[] = ['id' => (int)$n['id'], 'name' => (string)$n['name'], 'on' => in_array((int)$n['id'], $c['nodes'], true), 'version' => $ver ?: null,
            'supported' => $ver !== '' && version_compare($ver, GEO_NODE_MIN, '>='), 'status' => $m['geo_block'] ?? null];
    }
    return ['countries' => $c['countries'], 'all' => array_map(fn($k, $v) => ['cc' => $k, 'name' => $v], array_keys(GEO_COUNTRIES), GEO_COUNTRIES), 'prefixes' => $pf,
        'nodes' => $nodes, 'exempt' => geoUserNames($c['exempt']), 'min' => GEO_NODE_MIN];
}

function geoSave(array $in): array {
    $cc = array_values(array_unique(array_filter(array_map(fn($x) => strtoupper(trim((string)$x)), (array)($in['countries'] ?? [])), fn($x) => (bool)preg_match('/^[A-Z]{2}$/D', $x))));
    if (!$cc) fail('Chọn ít nhất một quốc gia được phép.');
    if (count($cc) > 20) fail('Tối đa 20 quốc gia.');
    $valid = array_map(fn($n) => (int)$n['id'], array_filter(pxNodes(), fn($n) => empty($n['parent_id'])));
    $nodes = array_values(array_intersect(array_map('intval', (array)($in['nodes'] ?? [])), $valid));
    $names = is_array($in['exempt'] ?? null) ? $in['exempt'] : (preg_split('/[\s,;]+/', (string)($in['exempt'] ?? '')) ?: []);
    [$ex, $miss] = geoResolveUsers(array_slice($names, 0, 500));
    if ($miss) fail('Không tìm thấy khách: ' . implode(', ', array_slice($miss, 0, 5)) . (count($miss) > 5 ? '…' : ''));
    // bật cho node mà chưa có dữ liệu dải IP → tải ngay; không tải được thì không cho bật (tránh hiểu nhầm là đã chặn)
    if ($nodes) foreach ($cc as $c) if (!geoPrefixes($c)) fail("Chưa tải được dải IP của $c từ RIPEstat — thử lại sau.", 502);
    setSetting('geo_cfg', json_encode(['countries' => $cc, 'nodes' => $nodes, 'exempt' => $ex]));
    if (function_exists('pxUsersBump')) pxUsersBump();
    return geoOut();
}

/** Mỗi ngày: làm mới dải IP (mỗi quốc gia 7 ngày một lần) */
function geoTick(): array {
    $c = geoCfg(); if (!$c['nodes'] || !cache()->add('geo_tick', 1, 3600)) return [];
    $done = [];
    foreach ($c['countries'] as $cc) { $p = json_decode((string)setting('geo_pfx_' . $cc, ''), true); if (!is_array($p) || geoNow() - (int)$p['at'] >= 7 * 86400) { geoPrefixes($cc, true); $done[] = "geo:$cc"; } }
    return $done;
}

function geoOpsRoute(string $action, array $me): void {
    switch ($action) {
    case 'admin_ops_geo':
        session_write_close_compat(); out(geoOut());
    case 'admin_ops_geo_save':
        requirePost(); if (function_exists('vpnOwner') && !vpnOwner()) fail('Chỉ chủ trang đổi được chặn theo quốc gia.', 403);
        $r = geoSave(input()); adminLog('ops', 'chặn theo quốc gia: ' . implode(',', $r['countries']) . ' · ' . count(array_filter($r['nodes'], fn($n) => $n['on'])) . ' node'); out($r);
    }
}
