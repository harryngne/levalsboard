<?php
/**
 * 2.38 · Levals OpsCenter™
 *  1. Dashboard tổng quan (admin_ops_overview) — người dùng, lưu lượng, tốc độ hiện tại, node, tài nguyên, doanh thu, biểu đồ, cảnh báo
 *  2. Node Health — số liệu theo phút (px_node_metrics), sự cố (px_node_events), chế độ bảo trì, kiểm tra sức khoẻ
 *  3. Trung tâm Logs — gom mọi nhật ký, tìm / lọc / xuất
 *  4. AI Agent — phân tích dựa trên số liệu thật; hành động chỉ là đề xuất, admin bấm xác nhận mới chạy (và phải có quyền)
 *  5. Automation Engine — quy tắc "khi … thì …" chạy mỗi phút
 */

/* ======================= tiện ích chung ======================= */
function opsNodeState(array $n): string {
    $iv = pxIntervals();
    $chk = !empty($n['last_check_at']) ? strtotime($n['last_check_at'] . ' UTC') : 0; $push = !empty($n['last_push_at']) ? strtotime($n['last_push_at'] . ' UTC') : 0;
    return !$chk ? 'never' : (time() - $chk <= 3 * $iv['pull_interval'] + 30 ? (time() - $push <= 3 * $iv['push_interval'] + 30 ? 'online' : 'nopush') : 'offline');
}
function opsPct(array $st, string $k): float { $t = (float)($st[$k]['total'] ?? 0); return $t > 0 ? round((float)($st[$k]['used'] ?? 0) / $t * 100, 1) : 0.0; }
/** Node gốc (không phải trung chuyển) kèm trạng thái và tài nguyên đã chuẩn hoá */
function opsNodes(): array {
    $out = [];
    foreach (db()->query('SELECT * FROM px_nodes ORDER BY sort, id')->fetchAll() as $r) {
        $st = json_decode((string)($r['status'] ?? ''), true) ?: []; $m = json_decode((string)($r['metrics'] ?? ''), true) ?: [];
        $state = opsNodeState($r);
        $on = $state === 'online';
        $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'type' => (string)$r['type'], 'host' => (string)$r['host'], 'country' => $r['country'] ?? null,
            'parent_id' => $r['parent_id'] === null ? null : (int)$r['parent_id'], 'state' => $state, 'disabled' => !empty($r['disabled']),
            'maintenance' => !empty($r['maintenance']), 'maint_note' => $r['maint_note'] ?? null, 'maint_until' => iso($r['maint_until'] ?? null),
            'cpu' => (float)($st['cpu'] ?? 0), 'mem' => opsPct($st, 'mem'), 'disk' => opsPct($st, 'disk'),
            'up' => $on ? (int)($m['inbound_speed'] ?? 0) : 0, 'down' => $on ? (int)($m['outbound_speed'] ?? 0) : 0, 'conns' => $on ? (int)($m['active_connections'] ?? 0) : 0,
            'users' => $on ? (int)$r['online'] : 0, 'version' => $r['node_ver'] ?? null, 'kernel' => $r['kernel'] ?? null,
            'last_check_at' => iso($r['last_check_at']), 'last_push_at' => iso($r['last_push_at']), 'uptime' => (int)($m['uptime'] ?? 0)];
    }
    return $out;
}
function opsEvent(int $nodeId, string $kind, string $level, string $msg): void {
    try { db()->prepare('INSERT INTO px_node_events (node_id, kind, level, message, created_at) VALUES (?,?,?,?,?)')->execute([$nodeId, $kind, $level, mb_substr($msg, 0, 300), lnow()]); } catch (\Throwable $e) {}
}
function opsJson(string $k): array { return json_decode((string)setting($k, ''), true) ?: []; }

/* ======================= 1. Dashboard ======================= */
function opsOverview(): array {
    $pdo = db(); $now = lnow(); $day = gmdate('Y-m-d');
    $q1 = function (string $sql, array $a = []) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
    $since = gmdate('Y-m-d H:i:s', time() - 3 * pxIntervals()['push_interval'] - 60);
    $users = [
        'total' => (int)$q1('SELECT COUNT(*) FROM px_users'),
        'accounts' => (int)$q1('SELECT COUNT(*) FROM pt_accounts'),
        'online' => (int)$q1('SELECT COUNT(DISTINCT user_id) FROM px_alive WHERE at >= ?', [$since]),
        'active' => (int)$q1('SELECT COUNT(*) FROM px_users WHERE enabled = 1 AND (expired_at IS NULL OR expired_at > ?) AND (transfer_enable = 0 OR u + d < transfer_enable)', [$now]),
        'expired' => (int)$q1('SELECT COUNT(*) FROM px_users WHERE expired_at IS NOT NULL AND expired_at <= ?', [$now]),
        'over' => (int)$q1('SELECT COUNT(*) FROM px_users WHERE transfer_enable > 0 AND u + d >= transfer_enable'),
        'disabled' => (int)$q1('SELECT COUNT(*) FROM px_users WHERE enabled = 0'),
        'new_today' => (int)$q1('SELECT COUNT(*) FROM pt_accounts WHERE created_at >= ?', [$day . ' 00:00:00']),
        'expiring' => (int)$q1('SELECT COUNT(*) FROM px_users WHERE expired_at > ? AND expired_at <= ?', [$now, gmdate('Y-m-d H:i:s', time() + 3 * 86400)]),
    ];
    try { $users['suspended'] = (int)$q1('SELECT COUNT(*) FROM pt_accounts WHERE susp_since IS NOT NULL'); } catch (\Throwable $e) { $users['suspended'] = 0; }
    $tot = $pdo->query('SELECT COALESCE(SUM(u), 0) AS u, COALESCE(SUM(d), 0) AS d FROM px_stat')->fetch() ?: ['u' => 0, 'd' => 0];
    $tod = $pdo->prepare('SELECT COALESCE(SUM(u), 0) AS u, COALESCE(SUM(d), 0) AS d FROM px_stat WHERE day = ?'); $tod->execute([$day]); $tod = $tod->fetch() ?: ['u' => 0, 'd' => 0];
    $nodes = opsNodes(); $roots = array_values(array_filter($nodes, fn($n) => $n['parent_id'] === null));
    $cnt = fn(string $s) => count(array_filter($roots, fn($n) => $n['state'] === $s && !$n['disabled']));
    $nodeSum = ['total' => count($roots), 'online' => $cnt('online'), 'offline' => $cnt('offline'), 'nopush' => $cnt('nopush'), 'never' => $cnt('never'),
        'disabled' => count(array_filter($roots, fn($n) => $n['disabled'])), 'maintenance' => count(array_filter($roots, fn($n) => $n['maintenance'])), 'relays' => count($nodes) - count($roots)];
    $speed = ['up' => array_sum(array_column($roots, 'up')), 'down' => array_sum(array_column($roots, 'down')), 'conns' => array_sum(array_column($roots, 'conns'))];
    $money = ['currency' => ptCur(), 'decimals' => PT_DEC[ptCur()],
        'today' => (int)$q1("SELECT COALESCE(SUM(paid), 0) FROM pt_topups WHERE status = 'paid' AND paid_at >= ?", [$day . ' 00:00:00']),
        'd30' => (int)$q1("SELECT COALESCE(SUM(paid), 0) FROM pt_topups WHERE status = 'paid' AND paid_at >= ?", [gmdate('Y-m-d', time() - 29 * 86400) . ' 00:00:00']),
        'orders_today' => (int)$q1('SELECT COUNT(*) FROM pt_orders WHERE created_at >= ?', [$day . ' 00:00:00']),
        'orders30' => (int)$q1('SELECT COUNT(*) FROM pt_orders WHERE created_at >= ?', [gmdate('Y-m-d', time() - 29 * 86400) . ' 00:00:00']),
        'pending' => (int)$q1("SELECT COUNT(*) FROM pt_topups WHERE status = 'pending'")];
    return ['at' => gmdate('c'), 'users' => $users, 'traffic' => ['u' => (int)$tot['u'], 'd' => (int)$tot['d'], 'today_u' => (int)$tod['u'], 'today_d' => (int)$tod['d']],
        'speed' => $speed, 'nodes' => $nodeSum, 'servers' => $roots, 'money' => $money, 'alerts' => opsAlerts($roots), 'live' => opsLive(60),
        'events' => opsEventsList(['limit' => 8]), 'thresholds' => opsThresholds()];
}
/** Tốc độ toàn hệ thống theo phút (N phút gần nhất) */
function opsLive(int $mins): array {
    $out = []; for ($i = $mins - 1; $i >= 0; $i--) $out[gmdate('Y-m-d H:i', time() - $i * 60)] = ['up' => 0, 'down' => 0, 'conns' => 0];
    try {
        $s = db()->prepare('SELECT at, SUM(up) AS up, SUM(down) AS down, SUM(conns) AS conns FROM px_node_metrics WHERE at >= ? GROUP BY at'); $s->execute([array_key_first($out)]);
        foreach ($s->fetchAll() as $r) if (isset($out[$r['at']])) $out[$r['at']] = ['up' => (int)$r['up'], 'down' => (int)$r['down'], 'conns' => (int)$r['conns']];
    } catch (\Throwable $e) {}
    return array_map(fn($k, $v) => ['at' => $k] + $v, array_keys($out), $out);
}
/** Biểu đồ lưu lượng: 24h (theo giờ), 7d / 30d (theo ngày) */
function opsTrafficChart(string $range): array {
    $pdo = db();
    if ($range === '24h') {
        $h = []; for ($i = 23; $i >= 0; $i--) $h[gmdate('Y-m-d H', time() - $i * 3600)] = ['u' => 0, 'd' => 0];
        try { $s = $pdo->prepare('SELECT hour, SUM(u) AS u, SUM(d) AS d FROM px_stat_hour WHERE hour >= ? GROUP BY hour'); $s->execute([array_key_first($h)]);
            foreach ($s->fetchAll() as $r) if (isset($h[$r['hour']])) $h[$r['hour']] = ['u' => (int)$r['u'], 'd' => (int)$r['d']]; } catch (\Throwable $e) {}
        return array_map(fn($k, $v) => ['t' => $k] + $v, array_keys($h), $h);
    }
    $n = $range === '30d' ? 30 : 7;
    $d = []; for ($i = $n - 1; $i >= 0; $i--) $d[gmdate('Y-m-d', time() - $i * 86400)] = ['u' => 0, 'd' => 0];
    $s = $pdo->prepare('SELECT day, SUM(u) AS u, SUM(d) AS d FROM px_stat WHERE day >= ? GROUP BY day'); $s->execute([array_key_first($d)]);
    foreach ($s->fetchAll() as $r) { $k = substr((string)$r['day'], 0, 10); if (isset($d[$k])) $d[$k] = ['u' => (int)$r['u'], 'd' => (int)$r['d']]; }
    return array_map(fn($k, $v) => ['t' => $k] + $v, array_keys($d), $d);
}
/** Cảnh báo bất thường đang diễn ra */
function opsAlerts(array $roots): array {
    $a = []; $cfg = opsThresholds();
    foreach ($roots as $n) {
        if ($n['disabled']) continue;
        if ($n['maintenance']) { $a[] = ['level' => 'info', 'kind' => 'maintenance', 'node_id' => $n['id'], 'text' => "Node {$n['name']} đang bảo trì" . ($n['maint_note'] ? ": {$n['maint_note']}" : '')]; continue; }
        if ($n['state'] === 'offline') $a[] = ['level' => 'error', 'kind' => 'offline', 'node_id' => $n['id'], 'text' => "Node {$n['name']} mất kết nối"];
        elseif ($n['state'] === 'nopush') $a[] = ['level' => 'warn', 'kind' => 'nopush', 'node_id' => $n['id'], 'text' => "Node {$n['name']} không gửi lưu lượng"];
        if ($n['state'] !== 'online') continue;
        foreach (['cpu' => 'CPU', 'mem' => 'RAM', 'disk' => 'Ổ đĩa'] as $k => $t) if ($n[$k] >= $cfg[$k]) $a[] = ['level' => 'warn', 'kind' => $k, 'node_id' => $n['id'], 'text' => "$t node {$n['name']} ở mức {$n[$k]}%"];
    }
    $pdo = db(); $h = gmdate('Y-m-d H:i:s', time() - 3600);
    try { $c = $pdo->prepare('SELECT COUNT(*) FROM pt_login_log WHERE ok = 0 AND created_at >= ?'); $c->execute([$h]); if (($n = (int)$c->fetchColumn()) >= 20) $a[] = ['level' => 'warn', 'kind' => 'login', 'text' => "$n lần đăng nhập sai trong 1 giờ qua"]; } catch (\Throwable $e) {}
    try { $c = $pdo->prepare('SELECT COUNT(*) FROM px_audit_logs WHERE created_at >= ?'); $c->execute([$h]); if (($n = (int)$c->fetchColumn()) >= 50) $a[] = ['level' => 'warn', 'kind' => 'audit', 'text' => "$n lần vi phạm luật kiểm duyệt trong 1 giờ qua"]; } catch (\Throwable $e) {}
    try { $c = (int)$pdo->query("SELECT COUNT(*) FROM pt_mail_queue WHERE status = 'failed'")->fetchColumn(); if ($c > 0) $a[] = ['level' => 'warn', 'kind' => 'mail', 'text' => "$c email gửi thất bại"]; } catch (\Throwable $e) {}
    $pend = (int)$pdo->query("SELECT COUNT(*) FROM pt_tickets WHERE status = 'open'")->fetchColumn();
    if ($pend >= 10) $a[] = ['level' => 'info', 'kind' => 'tickets', 'text' => "$pend ticket đang chờ trả lời"];
    return $a;
}
function opsThresholds(): array {
    return ['cpu' => max(10, min(100, (int)setting('ops_cpu_warn', '90'))), 'mem' => max(10, min(100, (int)setting('ops_mem_warn', '90'))), 'disk' => max(10, min(100, (int)setting('ops_disk_warn', '90')))];
}

/* ======================= 2. Node Health ======================= */
/** Mỗi phút (vpnTick): lấy mẫu tài nguyên, ghi sự cố khi đổi trạng thái / vượt ngưỡng, hết hạn bảo trì, chạy Automation */
function opsTick(): array {
    $done = [];
    try {
        $min = gmdate('Y-m-d H:i');
        if (setting('ops_tick_min', '') === $min) return [];
        setSetting('ops_tick_min', $min);
        $pdo = db(); $nodes = array_values(array_filter(opsNodes(), fn($n) => $n['parent_id'] === null));
        $ins = $pdo->prepare(isMysql()
            ? 'INSERT IGNORE INTO px_node_metrics (node_id, at, cpu, mem, disk, up, down, conns, users) VALUES (?,?,?,?,?,?,?,?,?)'
            : 'INSERT OR IGNORE INTO px_node_metrics (node_id, at, cpu, mem, disk, up, down, conns, users) VALUES (?,?,?,?,?,?,?,?,?)');
        $prev = opsJson('ops_node_flags'); $flags = []; $th = opsThresholds();
        foreach ($nodes as $n) {
            $id = $n['id']; $p = $prev[$id] ?? [];
            if ($n['state'] === 'online') $ins->execute([$id, $min, $n['cpu'], $n['mem'], $n['disk'], $n['up'], $n['down'], $n['conns'], $n['users']]);
            $f = ['state' => $n['state']];
            if (isset($p['state']) && $p['state'] !== $n['state'] && !$n['disabled'] && !$n['maintenance']) {
                [$lv, $msg] = match ($n['state']) { 'online' => ['info', 'Node hoạt động lại'], 'offline' => ['error', 'Node mất kết nối (không hỏi cấu hình)'], 'nopush' => ['warn', 'Node ngừng gửi lưu lượng'], default => ['info', 'Trạng thái: ' . $n['state']] };
                opsEvent($id, $n['state'], $lv, $msg); $done[] = "node_{$n['state']}:$id";
            }
            foreach (['cpu' => 'CPU', 'mem' => 'RAM', 'disk' => 'Ổ đĩa'] as $k => $t) {
                $hi = $n['state'] === 'online' && $n[$k] >= $th[$k]; $was = !empty($p[$k]);
                if ($hi && !$was) opsEvent($id, $k, 'warn', "$t vượt {$th[$k]}% ({$n[$k]}%)");
                elseif (!$hi && $was && $n['state'] === 'online') opsEvent($id, $k, 'info', "$t về mức bình thường ({$n[$k]}%)");
                $f[$k] = $hi ? 1 : 0;
            }
            $flags[$id] = $f;
        }
        setSetting('ops_node_flags', json_encode($flags));
        // hết hạn bảo trì → tự tắt
        $s = $pdo->prepare('SELECT id, name FROM px_nodes WHERE maintenance = 1 AND maint_until IS NOT NULL AND maint_until <= ?'); $s->execute([lnow()]);
        foreach ($s->fetchAll() as $r) { opsMaintenance((int)$r['id'], false, '', null, 'tự động (hết giờ bảo trì)'); $done[] = 'maint_end:' . $r['id']; }
        $done = array_merge($done, opsAutoRun($nodes));
        if (function_exists('mindTick')) $done = array_merge($done, mindTick());   // 2.46: AI tự phân tích sự cố NodeMind
        if (function_exists('mindTgFlush')) $done = array_merge($done, mindTgFlush());   // 2.47: tin Telegram NodeMind đã dồn
        if (function_exists('insAnomTick')) $done = array_merge($done, insAnomTick());   // 2.47: khách dùng bất thường (mỗi giờ)
        if (function_exists('insWeeklyTick')) $done = array_merge($done, insWeeklyTick());   // 2.48: báo cáo tuần qua Telegram
        if (function_exists('insMaintTick')) $done = array_merge($done, insMaintTick());   // 2.49: lịch bảo trì
        if (function_exists('insFamilyTick')) $done = array_merge($done, insFamilyTick());   // 2.52: gói gia đình
        if (function_exists('auTick')) $done = array_merge($done, auTick());   // 2.54: Autopilot, tự thuê VPS, giữ chân khách
        if (function_exists('nxTick')) $done = array_merge($done, nxTick());   // 2.58: nhà mạng
        if (function_exists('flTick')) $done = array_merge($done, flTick());   // 2.59: tự động cho node
        if (function_exists('geoTick')) { try { $done = array_merge($done, geoTick()); } catch (\Throwable $e) { error_log('[vpn] geo tick: ' . $e->getMessage()); } }   // 2.60
        if ((int)gmdate('i') === 7) {   // dọn mỗi giờ
            $pdo->prepare('DELETE FROM px_node_metrics WHERE at < ?')->execute([gmdate('Y-m-d H:i', time() - 3 * 86400)]);
            $pdo->prepare('DELETE FROM px_node_events WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 90 * 86400)]);
            $pdo->prepare('DELETE FROM px_auto_log WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
            $pdo->prepare('DELETE FROM pt_ai_actions WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 90 * 86400)]);
        }
    } catch (\Throwable $e) { error_log('[vpn] opsTick ' . $e->getMessage()); }
    return $done;
}
/** Bật / tắt bảo trì: ẩn node khỏi link đăng ký, không báo offline, Automation bỏ qua; người đang kết nối không bị ngắt */
function opsMaintenance(int $id, bool $on, string $note, ?int $until, string $by): void {
    $n = db()->prepare('SELECT id, name FROM px_nodes WHERE id = ?'); $n->execute([$id]); $n = $n->fetch();
    if (!$n) fail('Không có node này.', 404);
    db()->prepare('UPDATE px_nodes SET maintenance = ?, maint_note = ?, maint_until = ?, updated_at = ? WHERE id = ?')
        ->execute([$on ? 1 : 0, $on ? (mb_substr($note, 0, 200) ?: null) : null, $on && $until ? gmdate('Y-m-d H:i:s', $until) : null, lnow(), $id]);
    opsEvent($id, 'maintenance', 'info', $on ? 'Bật bảo trì' . ($note ? ": $note" : '') . ($until ? ' đến ' . gmdate('H:i d/m/Y', $until) . ' UTC' : '') . " · $by" : "Tắt bảo trì · $by");
    $GLOBALS['ADMIN_ACTOR'] ??= $by;
    adminLog('px_node', ($on ? 'bật' : 'tắt') . " bảo trì node #$id {$n['name']}");
    if (function_exists('pxUsersBump')) pxUsersBump();
}
function opsMaintSet(): array {   // node id đang bảo trì (dùng khi dựng link đăng ký)
    $rq = &rq();   // nhớ trong 1 yêu cầu (Octane giữ biến static giữa các yêu cầu nên không dùng static)
    if (!array_key_exists('ops_maint', $rq)) { try { $rq['ops_maint'] = array_flip(array_map('intval', db()->query('SELECT id FROM px_nodes WHERE maintenance = 1')->fetchAll(PDO::FETCH_COLUMN))); } catch (\Throwable $e) { $rq['ops_maint'] = []; } }
    return $rq['ops_maint'];
}
function opsEventsList(array $f): array {
    $w = []; $a = [];
    if (!empty($f['node_id'])) { $w[] = 'e.node_id = ?'; $a[] = (int)$f['node_id']; }
    if (!empty($f['level'])) { $w[] = 'e.level = ?'; $a[] = (string)$f['level']; }
    try {
        $s = db()->prepare('SELECT e.*, n.name FROM px_node_events e LEFT JOIN px_nodes n ON n.id = e.node_id' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY e.id DESC LIMIT ' . max(1, min(500, (int)($f['limit'] ?? 100))));
        $s->execute($a);
        return array_map(fn($r) => ['id' => (int)$r['id'], 'node_id' => (int)$r['node_id'], 'node' => $r['name'] ?? ('#' . $r['node_id']), 'kind' => $r['kind'], 'level' => $r['level'], 'message' => $r['message'], 'at' => iso($r['created_at'])], $s->fetchAll());
    } catch (\Throwable $e) { return []; }
}
/** Kiểm tra sức khoẻ một node: danh sách mục đạt / cảnh báo / lỗi */
function opsHealth(int $id): array {
    $all = opsNodes(); $n = null; foreach ($all as $x) if ($x['id'] === $id) $n = $x;
    if (!$n) fail('Không có node này.', 404);
    $c = []; $add = function (string $k, string $lv, string $t) use (&$c) { $c[] = ['key' => $k, 'level' => $lv, 'text' => $t]; };
    $iv = pxIntervals(); $age = fn(?string $t) => $t ? time() - strtotime($t) : null;
    $ac = $age($n['last_check_at']); $ap = $age($n['last_push_at']);
    $add('api', $ac === null ? 'error' : ($ac <= 3 * $iv['pull_interval'] + 30 ? 'ok' : 'error'), $ac === null ? 'Node chưa từng gọi API panel' : 'Gọi API panel lần cuối ' . secDur($ac) . ' trước');
    $add('push', $ap === null ? 'warn' : ($ap <= 3 * $iv['push_interval'] + 30 ? 'ok' : 'warn'), $ap === null ? 'Chưa gửi lưu lượng lần nào' : 'Gửi lưu lượng lần cuối ' . secDur($ap) . ' trước');
    $ws = false; try { $ws = \App\Services\NodeSyncService::isNodeOnline($id); } catch (\Throwable $e) {}
    $add('ws', $ws ? 'ok' : 'info', $ws ? 'Đang nối WebSocket (đồng bộ tức thì)' : 'Không nối WebSocket — đồng bộ theo chu kỳ ' . $iv['pull_interval'] . ' giây');
    $th = opsThresholds();
    foreach (['cpu' => 'CPU', 'mem' => 'RAM', 'disk' => 'Ổ đĩa'] as $k => $t) $add($k, $n[$k] >= $th[$k] ? 'warn' : 'ok', "$t {$n[$k]}%");
    $vers = array_filter(array_column(array_filter($all, fn($x) => $x['kernel'] === $n['kernel'] || !$x['kernel']), 'version'));
    usort($vers, 'version_compare'); $latest = $vers ? end($vers) : null;
    if ($n['version']) $add('version', $latest && version_compare($n['version'], $latest, '<') ? 'warn' : 'ok', 'Phiên bản ' . $n['version'] . ($latest && version_compare($n['version'], $latest, '<') ? " — cũ hơn bản mới nhất đang chạy ($latest)" : ''));
    else $add('version', 'info', 'Node không báo phiên bản');
    $t0 = microtime(true); $errno = 0; $err = '';
    $port = (int)preg_replace('/\D.*/', '', (string)(db()->query('SELECT port FROM px_nodes WHERE id = ' . $id)->fetchColumn() ?: '0'));
    $host = $n['host'];
    if ($host !== '' && $port > 0 && !in_array($n['type'], ['hysteria', 'hysteria2', 'tuic', 'wireguard'], true)) {
        $fp = @stream_socket_client("tcp://$host:$port", $errno, $err, 4);
        $ms = (int)round((microtime(true) - $t0) * 1000);
        if ($fp) { fclose($fp); $add('tcp', $ms > 800 ? 'warn' : 'ok', "Cổng $port mở từ panel · độ trễ $ms ms"); }
        else $add('tcp', 'error', "Không kết nối được $host:$port từ panel ($err)");
    } else $add('tcp', 'info', 'Giao thức UDP — bỏ qua kiểm tra cổng TCP');
    $e = db()->prepare("SELECT COUNT(*) FROM px_node_events WHERE node_id = ? AND level = 'error' AND created_at >= ?"); $e->execute([$id, gmdate('Y-m-d H:i:s', time() - 86400)]);
    $ne = (int)$e->fetchColumn(); $add('events', $ne ? 'warn' : 'ok', $ne ? "$ne sự cố nghiêm trọng trong 24 giờ" : 'Không có sự cố nghiêm trọng trong 24 giờ');
    if ($n['maintenance']) $add('maintenance', 'info', 'Đang bảo trì');
    opsEvent($id, 'health', in_array('error', array_column($c, 'level'), true) ? 'warn' : 'info', 'Kiểm tra sức khoẻ: ' . count(array_filter($c, fn($x) => $x['level'] === 'ok')) . '/' . count($c) . ' mục đạt');
    $hist = [];
    try { $s = db()->prepare('SELECT at, cpu, mem, disk, up, down, conns FROM px_node_metrics WHERE node_id = ? AND at >= ? ORDER BY at'); $s->execute([$id, gmdate('Y-m-d H:i', time() - 6 * 3600)]);
        $hist = array_map(fn($r) => ['at' => $r['at'], 'cpu' => (float)$r['cpu'], 'mem' => (float)$r['mem'], 'disk' => (float)$r['disk'], 'up' => (int)$r['up'], 'down' => (int)$r['down'], 'conns' => (int)$r['conns']], $s->fetchAll()); } catch (\Throwable $e) {}
    return ['node' => $n, 'checks' => $c, 'history' => $hist, 'events' => opsEventsList(['node_id' => $id, 'limit' => 30])];
}
function opsSync(int $id, string $by): void {
    if (function_exists('pxUsersBump')) pxUsersBump();
    try { \App\Services\NodeSyncService::notifyFullSync($id); } catch (\Throwable $e) {}
    opsEvent($id, 'sync', 'info', "Yêu cầu đồng bộ cấu hình · $by");
}

/* ======================= 3. Trung tâm Logs ======================= */
const OPS_LOG_SRC = ['admin' => 'Quản trị', 'auth' => 'Đăng nhập', 'security' => 'Kiểm duyệt', 'node' => 'Node', 'api' => 'Webhook / API', 'mail' => 'Email', 'sub' => 'Link đăng ký', 'auto' => 'Tự động hoá', 'ai' => 'AI Agent', 'error' => 'Lỗi hệ thống'];
/** Tên dễ đọc cho mã thao tác trong nhật ký quản trị (gộp từ trang Nhật ký quản trị cũ) */
const OPS_ADMIN_ACT = ['portal' => 'Cổng khách', 'px_node' => 'Node', 'px_user' => 'Người dùng proxy', 'px_audit' => 'Kiểm duyệt', 'px_ssh' => 'SSH', 'suspend' => 'Tạm ngưng', 'backup' => 'Sao lưu',
    'guard' => 'Bảo mật quản trị', 'approval' => 'Duyệt thao tác', 'auto' => 'Tự động hoá', 'sched' => 'Phân bổ thông minh', 'ai' => 'AI Agent', 'site_lock' => 'Bảo trì / khoá trang', 'admin_set' => 'Quyền quản trị',
    'admin_path' => 'Đổi đường dẫn quản trị', 'revoke' => 'Đăng xuất thiết bị', 'unlock' => 'Gỡ khoá đăng nhập', 'password_reset' => 'Đặt mật khẩu tạm', '2fa_off' => 'Tắt 2FA', 'ban' => 'Cấm tài khoản',
    'unban' => 'Mở khoá tài khoản', 'pt_comm_review' => 'Duyệt hoa hồng'];
function opsLogs(array $f): array {
    $src = array_values(array_intersect(array_keys(OPS_LOG_SRC), (array)($f['src'] ?? []))) ?: array_keys(OPS_LOG_SRC);
    $from = !empty($f['from']) ? gmdate('Y-m-d H:i:s', strtotime((string)$f['from'])) : gmdate('Y-m-d H:i:s', time() - 7 * 86400);
    $to = !empty($f['to']) ? gmdate('Y-m-d H:i:s', strtotime((string)$f['to'])) : gmdate('Y-m-d H:i:s', time() + 60);
    $lim = max(10, min(2000, (int)($f['limit'] ?? 300))); $q = trim((string)($f['q'] ?? '')); $lv = (string)($f['level'] ?? ''); $node = (int)($f['node_id'] ?? 0);
    $pdo = db(); $rows = [];
    $run = function (string $s, string $sql, callable $map) use ($pdo, $from, $to, $lim, &$rows) {
        try { $st = $pdo->prepare($sql . " LIMIT $lim"); $st->execute([$from, $to]); foreach ($st->fetchAll() as $r) $rows[] = ['src' => $s] + $map($r); } catch (\Throwable $e) { /* bảng chưa có */ }
    };
    $owner = vpnOwner();
    if (in_array('admin', $src, true) && !$node) $run('admin', 'SELECT * FROM admin_log WHERE at >= ? AND at <= ? ORDER BY id DESC', fn($r) => ['level' => in_array($r['action'], ['ban', 'admin_set', 'admin_path', 'backup', 'guard', 'approval'], true) ? 'warn' : 'info', 'at' => $r['at'], 'actor' => preg_replace('/^khách:/', '', (string)($r['actor'] ?: $r['user'])), 'node' => null, 'ip' => $r['ip'], 'msg' => trim((OPS_ADMIN_ACT[$r['action']] ?? $r['action']) . ' · ' . $r['detail'], ' ·')]);
    if (in_array('auth', $src, true) && !$node) $run('auth', 'SELECT * FROM pt_login_log WHERE created_at >= ? AND created_at <= ?' . ($owner ? '' : ' AND admin = 0') . ' ORDER BY id DESC', fn($r) => ['level' => $r['ok'] ? ($r['new_place'] ? 'warn' : 'info') : 'warn', 'at' => $r['created_at'], 'actor' => $r['email'], 'node' => null, 'ip' => $r['ip'], 'msg' => ($r['ok'] ? 'Đăng nhập' : 'Sai mật khẩu') . ($r['via'] ? " ({$r['via']})" : '') . ($r['place'] ? " · {$r['place']}" : '') . ($r['new_place'] ? ' · nơi mới' : '')]);
    if (in_array('security', $src, true)) $run('security', 'SELECT l.*, n.name AS nname, x.name AS uname, r.name AS rname FROM px_audit_logs l LEFT JOIN px_nodes n ON n.id = l.node_id LEFT JOIN px_users x ON x.id = l.user_id LEFT JOIN px_audit_rules r ON r.id = l.rule_id WHERE l.created_at >= ? AND l.created_at <= ?' . ($node ? " AND l.node_id = $node" : '') . ' ORDER BY l.id DESC', fn($r) => ['level' => $r['blocked'] ? 'warn' : 'info', 'at' => $r['created_at'], 'actor' => $r['uname'], 'node' => $r['nname'], 'ip' => $r['ip'], 'msg' => ($r['blocked'] ? 'Chặn ' : 'Ghi nhận ') . $r['target'] . ' · luật ' . $r['rname']]);
    if (in_array('node', $src, true)) $run('node', 'SELECT e.*, n.name FROM px_node_events e LEFT JOIN px_nodes n ON n.id = e.node_id WHERE e.created_at >= ? AND e.created_at <= ?' . ($node ? " AND e.node_id = $node" : '') . ' ORDER BY e.id DESC', fn($r) => ['level' => $r['level'], 'at' => $r['created_at'], 'actor' => null, 'node' => $r['name'], 'ip' => null, 'msg' => $r['message']]);
    if (in_array('api', $src, true) && !$node) $run('api', 'SELECT * FROM pt_hooklog WHERE created_at >= ? AND created_at <= ? ORDER BY id DESC', fn($r) => ['level' => (int)$r['status'] >= 400 ? 'error' : 'info', 'at' => $r['created_at'], 'actor' => $r['gw'], 'node' => null, 'ip' => $r['ip'], 'msg' => "{$r['method']} · HTTP {$r['status']}" . ($r['reason'] ? " · {$r['reason']}" : '')]);
    if (in_array('mail', $src, true) && !$node) $run('mail', 'SELECT id, to_email, subject, status, attempts, last_error, created_at FROM pt_mail_queue WHERE created_at >= ? AND created_at <= ? ORDER BY id DESC', fn($r) => ['level' => $r['status'] === 'failed' ? 'error' : ($r['last_error'] ? 'warn' : 'info'), 'at' => $r['created_at'], 'actor' => $r['to_email'], 'node' => null, 'ip' => null, 'msg' => "{$r['subject']} · {$r['status']}" . ($r['last_error'] ? ' · ' . mb_substr((string)$r['last_error'], 0, 160) : '')]);
    if (in_array('sub', $src, true) && !$node) $run('sub', 'SELECT s.*, x.name FROM px_sub_log s LEFT JOIN px_users x ON x.id = s.user_id WHERE s.last_at >= ? AND s.last_at <= ? ORDER BY s.last_at DESC', fn($r) => ['level' => 'info', 'at' => $r['last_at'], 'actor' => $r['name'], 'node' => null, 'ip' => $r['ip'], 'msg' => 'Tải link đăng ký · ' . trim(($r['app'] ?? '') . ' ' . ($r['os'] ?? '')) . " · {$r['hits']} lần"]);
    if (in_array('auto', $src, true) && !$node) $run('auto', 'SELECT l.*, r.name FROM px_auto_log l LEFT JOIN px_auto_rules r ON r.id = l.rule_id WHERE l.created_at >= ? AND l.created_at <= ? ORDER BY l.id DESC', fn($r) => ['level' => 'warn', 'at' => $r['created_at'], 'actor' => $r['name'], 'node' => null, 'ip' => null, 'msg' => "{$r['target']} · {$r['message']}"]);
    if (in_array('ai', $src, true) && !$node) $run('ai', 'SELECT l.*, a.email FROM pt_ai_actions l LEFT JOIN pt_accounts a ON a.id = l.account_id WHERE l.created_at >= ? AND l.created_at <= ? ORDER BY l.id DESC', fn($r) => ['level' => 'info', 'at' => $r['created_at'], 'actor' => $r['email'], 'node' => null, 'ip' => null, 'msg' => "[{$r['agent']}] {$r['question']}" . ($r['results'] ? ' · đã chạy ' . count(json_decode((string)$r['results'], true) ?: []) . ' hành động' : '')]);
    if (in_array('error', $src, true) && !$node) foreach (opsErrorLog($lim) as $r) if ($r['at'] >= $from && $r['at'] <= $to) $rows[] = ['src' => 'error'] + $r;
    if ($lv !== '') $rows = array_values(array_filter($rows, fn($r) => $r['level'] === $lv));
    if ($q !== '') { $qq = mb_strtolower($q); $rows = array_values(array_filter($rows, fn($r) => str_contains(mb_strtolower($r['msg'] . ' ' . $r['actor'] . ' ' . $r['ip'] . ' ' . $r['node']), $qq))); }
    usort($rows, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
    $rows = array_slice($rows, 0, $lim);
    return array_map(fn($r) => ['src' => $r['src'], 'level' => $r['level'], 'at' => iso((string)$r['at']), 'actor' => $r['actor'] ?? null, 'node' => $r['node'] ?? null, 'ip' => $r['ip'] ?? null, 'msg' => mb_substr((string)$r['msg'], 0, 500)], $rows);
}
/** Đọc phần cuối nhật ký lỗi Laravel (storage/logs/laravel*.log) */
function opsErrorLog(int $lim): array {
    if (!function_exists('storage_path')) return [];
    $files = glob(storage_path('logs') . '/laravel*.log') ?: []; rsort($files);
    $out = [];
    foreach (array_slice($files, 0, 2) as $f) {
        $sz = @filesize($f); if (!$sz) continue;
        $fh = @fopen($f, 'r'); if (!$fh) continue;
        fseek($fh, max(0, $sz - 512 * 1024)); $buf = (string)fread($fh, 512 * 1024); fclose($fh);
        if (preg_match_all('/^\[(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2})[^\]]*\] \w+\.(\w+): (.*)$/m', $buf, $m, PREG_SET_ORDER)) {
            foreach (array_reverse($m) as $x) {
                $lvl = strtolower($x[2]); if (!in_array($lvl, ['error', 'critical', 'alert', 'emergency', 'warning'], true)) continue;
                $out[] = ['level' => $lvl === 'warning' ? 'warn' : 'error', 'at' => gmdate('Y-m-d H:i:s', strtotime($x[1])), 'actor' => null, 'node' => null, 'ip' => null, 'msg' => mb_substr(preg_replace('/\s+/', ' ', $x[3]), 0, 400)];
                if (count($out) >= $lim) break 2;
            }
        }
    }
    return $out;
}

/* ======================= 4. AI Agent ======================= */
const OPS_AGENTS = [
    'system' => ['Phân tích tình trạng hệ thống', ['nodes', 'users', 'alerts', 'events']],
    'node' => ['Phát hiện node bất thường', ['nodes', 'events', 'metrics', 'mind']],
    'traffic' => ['Phát hiện lưu lượng bất thường', ['traffic', 'top_users', 'nodes']],
    'security' => ['Phát hiện hành vi đáng ngờ', ['logins', 'audit', 'top_users', 'mind']],
    'support' => ['Phân tích lỗi người dùng', ['tickets', 'errors', 'events']],
    'config' => ['Phân tích cấu hình node', ['configs', 'nodes']],
    'performance' => ['Đề xuất tối ưu tài nguyên', ['nodes', 'metrics', 'traffic']],
];
/** Hành động AI được phép đề xuất → quyền cần có để xác nhận */
const OPS_AI_ACTIONS = [
    'node_maintenance' => ['nodes', 'Bật / tắt bảo trì node'],
    'node_sync' => ['nodes', 'Đồng bộ lại cấu hình node'],
    'node_disable' => ['nodes', 'Tắt node'],
    'node_flush_dns' => ['nodes', 'Xoá bộ nhớ đệm DNS trên node'],   // 2.46: lệnh NodeMind (levals-node ≥ 0.53)
    'node_reprobe' => ['nodes', 'Đo lại ngay các outbound đang rớt trên node'],
    'node_restart' => ['nodes', 'Khởi động lại node'],
    'user_suspend' => ['customers', 'Tạm ngưng khách'],
    'user_resume' => ['customers', 'Mở lại khách'],
    'notify_admin' => ['settings', 'Gửi cảnh báo Telegram cho quản trị'],
    'node_evade_port' => ['nodes', 'Đổi node sang cổng dự phòng (né chặn)'],   // 2.54 (levals-node ≥ 0.63)
    'cloud_scale_up' => ['nodes', 'Thuê thêm VPS và tự cài node'],   // 2.54
];
/** Ảnh chụp dữ liệu cho AI (đã lược bớt thông tin nhạy cảm: không token, không mật khẩu, IP khách che bớt) */
function opsAiContext(array $parts, string $question = ''): array {
    $pdo = db(); $c = [];
    $mask = fn(?string $ip) => $ip ? preg_replace('/(\d+\.\d+)\.\d+\.\d+$/', '$1.x.x', $ip) : null;
    $nodes = array_values(array_filter(opsNodes(), fn($n) => $n['parent_id'] === null));
    if (array_intersect($parts, ['nodes', 'configs'])) $c['nodes'] = array_map(fn($n) => array_intersect_key($n, array_flip(['id', 'name', 'type', 'country', 'state', 'disabled', 'maintenance', 'cpu', 'mem', 'disk', 'up', 'down', 'conns', 'users', 'version', 'kernel', 'uptime'])), $nodes);
    if (in_array('users', $parts, true) || in_array('alerts', $parts, true)) { $o = opsOverview(); $c['users'] = $o['users']; $c['alerts'] = $o['alerts']; $c['speed'] = $o['speed']; }
    if (in_array('events', $parts, true)) $c['node_events_24h'] = array_map(fn($e) => [$e['at'], $e['node'], $e['level'], $e['message']], array_filter(opsEventsList(['limit' => 80]), fn($e) => strtotime($e['at']) >= time() - 86400));
    if (in_array('metrics', $parts, true)) {
        try { $s = $pdo->prepare('SELECT node_id, MAX(cpu) AS cpu_max, AVG(cpu) AS cpu_avg, MAX(mem) AS mem_max, AVG(mem) AS mem_avg, MAX(up + down) AS bw_max, AVG(conns) AS conns_avg FROM px_node_metrics WHERE at >= ? GROUP BY node_id'); $s->execute([gmdate('Y-m-d H:i', time() - 6 * 3600)]);
            $c['metrics_6h'] = array_map(fn($r) => array_map(fn($v) => is_numeric($v) ? round((float)$v, 1) : $v, $r), $s->fetchAll()); } catch (\Throwable $e) {}
    }
    if (in_array('mind', $parts, true)) {   // 2.46: chẩn đoán NodeMind + lạm dụng 24h
        try { foreach ($pdo->query('SELECT id, name, metrics FROM px_nodes WHERE parent_id IS NULL')->fetchAll() as $r) { $m = json_decode((string)$r['metrics'], true) ?: []; if (!empty($m['mind'])) $c['nodemind'][] = ['node_id' => (int)$r['id'], 'node' => $r['name'], 'checks' => $m['mind']['checks'] ?? [], 'actions' => array_slice($m['mind']['actions'] ?? [], 0, 5)]; } } catch (\Throwable $e) {}
        $c['abuse_24h'] = array_map(fn($e) => [$e['at'], $e['node'], $e['message']], array_values(array_filter(opsEventsList(['limit' => 200]), fn($e) => $e['kind'] === 'abuse' && strtotime($e['at']) >= time() - 86400)));
    }
    if (in_array('traffic', $parts, true)) { $c['traffic_7d'] = opsTrafficChart('7d'); $c['traffic_24h'] = opsTrafficChart('24h'); }
    if (in_array('top_users', $parts, true)) {
        $d = gmdate('Y-m-d'); $p = gmdate('Y-m-d', time() - 7 * 86400);
        $s = $pdo->prepare('SELECT s.user_id, x.name, SUM(CASE WHEN s.day = ? THEN s.u + s.d ELSE 0 END) AS today, SUM(CASE WHEN s.day < ? THEN s.u + s.d ELSE 0 END) / 7 AS avg7, COUNT(DISTINCT s.node_id) AS nodes FROM px_stat s LEFT JOIN px_users x ON x.id = s.user_id WHERE s.day >= ? GROUP BY s.user_id, x.name ORDER BY today DESC LIMIT 25');
        $s->execute([$d, $d, $p]);
        $c['top_users_today_vs_avg7_bytes'] = array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'name' => $r['name'], 'today' => (int)$r['today'], 'avg7' => (int)$r['avg7'], 'nodes' => (int)$r['nodes']], $s->fetchAll());
    }
    if (in_array('logins', $parts, true)) {
        try { $s = $pdo->prepare('SELECT email, ip, country, ok, new_place, created_at FROM pt_login_log WHERE created_at >= ? ORDER BY id DESC LIMIT 80'); $s->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
            $c['logins_24h'] = array_map(fn($r) => [$r['created_at'], $r['email'], $mask($r['ip']), $r['country'], $r['ok'] ? 'ok' : 'fail', $r['new_place'] ? 'new_place' : ''], $s->fetchAll()); } catch (\Throwable $e) {}
    }
    if (in_array('audit', $parts, true)) {
        try { $s = $pdo->prepare('SELECT l.user_id, x.name, COUNT(*) AS n, SUM(l.blocked) AS blocked FROM px_audit_logs l LEFT JOIN px_users x ON x.id = l.user_id WHERE l.created_at >= ? GROUP BY l.user_id, x.name ORDER BY n DESC LIMIT 20'); $s->execute([gmdate('Y-m-d H:i:s', time() - 86400)]);
            $c['audit_24h_by_user'] = $s->fetchAll(); } catch (\Throwable $e) {}
    }
    if (in_array('tickets', $parts, true)) {
        $s = $pdo->query("SELECT t.id, t.subject, t.status, t.updated_at, (SELECT body FROM pt_ticket_msgs m WHERE m.ticket_id = t.id ORDER BY m.id DESC LIMIT 1) AS last FROM pt_tickets t ORDER BY t.updated_at DESC LIMIT 15");
        $c['tickets_recent'] = array_map(fn($r) => ['id' => (int)$r['id'], 'subject' => $r['subject'], 'status' => $r['status'], 'last' => mb_substr((string)$r['last'], 0, 300)], $s->fetchAll());
    }
    if (in_array('errors', $parts, true)) $c['error_log'] = array_map(fn($r) => [$r['at'], $r['msg']], array_slice(opsErrorLog(30), 0, 30));
    if (in_array('configs', $parts, true)) {
        $cfg = [];
        foreach ($pdo->query('SELECT id, name, type, port, protocol_settings FROM px_nodes WHERE parent_id IS NULL ORDER BY id LIMIT 40')->fetchAll() as $r) {
            $ps = json_decode((string)$r['protocol_settings'], true) ?: [];
            array_walk_recursive($ps, function (&$v, $k) { if (is_string($k) && preg_match('/key|password|psk|secret|uuid|private|short_id|token/i', $k)) $v = '***'; });
            $cfg[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'type' => $r['type'], 'port' => $r['port'], 'settings' => $ps];
        }
        $c['node_configs'] = $cfg;
    }
    return $c;
}
function opsAiAsk(array $me, string $agent, string $question, array $history): array {
    if (!isset(OPS_AGENTS[$agent])) $agent = 'system';
    $question = trim(mb_substr($question, 0, 500));
    if ($question === '') fail('Nhập câu hỏi cho AI.');
    if (!function_exists('ptAiOn') || !ptAiOn()) fail('Chưa cấu hình AI — vào Cài đặt hệ thống → AI để nhập nhà cung cấp và API Key.');
    $ctx = opsAiContext(OPS_AGENTS[$agent][1], $question);
    $allowed = array_filter(json_decode((string)setting('ops_ai_actions', ''), true) ?: array_keys(OPS_AI_ACTIONS), fn($k) => isset(OPS_AI_ACTIONS[$k]));
    $acts = implode("\n", array_map(fn($k) => "- $k: " . OPS_AI_ACTIONS[$k][1], $allowed));
    $sys = "Bạn là \"{$agent} agent\" trong trang quản trị VPN Levals (vai trò: " . OPS_AGENTS[$agent][0] . ").\n"
        . "Chỉ dựa trên DỮ LIỆU JSON bên dưới (số liệu thật, thời gian UTC, lưu lượng tính bằng byte, tốc độ byte/giây, cpu/mem/disk là %). Không bịa số liệu; thiếu dữ liệu thì nói rõ cần kiểm tra gì thêm.\n"
        . "Trả lời bằng tiếng Việt, ngắn gọn, có gạch đầu dòng, nêu nguyên nhân khả dĩ và bước xử lý cụ thể.\n"
        . "Bạn KHÔNG tự thực hiện được hành động nào. Nếu nên làm gì đó trong danh sách dưới, thêm ở CUỐI câu trả lời một khối:\n```actions\n[{\"type\":\"node_maintenance\",\"node_id\":1,\"on\":true,\"reason\":\"...\"}]\n```\n"
        . "Kiểu hành động được phép (tham số: node_id; user_id; on true/false cho bảo trì; amount + unit (minute|hour|day) cho tạm ngưng; text cho notify_admin; reason luôn có):\n$acts\n"
        . "Chỉ đề xuất khi thật sự có căn cứ trong dữ liệu. Quản trị viên sẽ xem và bấm xác nhận.\n\nDỮ LIỆU:\n" . json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (strlen($sys) > 60000) $sys = mb_substr($sys, 0, 60000) . "\n…(cắt bớt)";
    $msgs = [];
    foreach (array_slice($history, -6) as $h) if (is_array($h) && isset($h['role'], $h['content'])) $msgs[] = ['role' => $h['role'] === 'assistant' ? 'assistant' : 'user', 'content' => mb_substr((string)$h['content'], 0, 4000)];
    $msgs[] = ['role' => 'user', 'content' => $question];
    try { $ans = ptAiChat($sys, $msgs, 1500); } catch (\Throwable $e) { fail('AI lỗi: ' . $e->getMessage(), 502); }
    $actions = [];
    if (preg_match('/```actions\s*(\[.*?\])\s*```/s', $ans, $m)) {
        $ans = trim(str_replace($m[0], '', $ans));
        foreach (array_slice(json_decode($m[1], true) ?: [], 0, 5) as $a) if (is_array($a) && in_array($a['type'] ?? '', $allowed, true)) $actions[] = opsAiNormAction($a);
    }
    $actions = array_values(array_filter($actions));
    db()->prepare('INSERT INTO pt_ai_actions (account_id, agent, question, answer, actions, created_at) VALUES (?,?,?,?,?,?)')->execute([$me['id'], $agent, $question, $ans, $actions ? json_encode($actions, JSON_UNESCAPED_UNICODE) : null, lnow()]);
    $id = (int)db()->lastInsertId();
    $perms = secPermsOf($me);
    return ['id' => $id, 'answer' => $ans, 'actions' => array_map(fn($a, $i) => $a + ['i' => $i, 'allowed' => $perms === null || in_array(OPS_AI_ACTIONS[$a['type']][0], $perms, true), 'label' => OPS_AI_ACTIONS[$a['type']][1]], $actions, array_keys($actions))];
}
function opsAiNormAction(array $a): ?array {
    $t = (string)$a['type']; $r = ['type' => $t, 'reason' => mb_substr((string)($a['reason'] ?? ''), 0, 200)];
    if (str_starts_with($t, 'node_')) {
        $n = db()->prepare('SELECT id, name FROM px_nodes WHERE id = ?'); $n->execute([(int)($a['node_id'] ?? 0)]); $n = $n->fetch(); if (!$n) return null;
        $r += ['node_id' => (int)$n['id'], 'node' => $n['name']]; if ($t === 'node_maintenance') $r['on'] = !isset($a['on']) || !empty($a['on']);
    } elseif (str_starts_with($t, 'user_')) {
        $s = db()->prepare('SELECT a.id, a.email FROM pt_accounts a WHERE a.px_user_id = ? OR a.id = ? ORDER BY (a.px_user_id = ?) DESC LIMIT 1'); $uid = (int)($a['user_id'] ?? 0); $s->execute([$uid, $uid, $uid]); $u = $s->fetch(); if (!$u) return null;
        $r += ['account_id' => (int)$u['id'], 'user' => $u['email']];
        if ($t === 'user_suspend') { $r['amount'] = max(1, min(720, (int)($a['amount'] ?? 1))); $r['unit'] = in_array($a['unit'] ?? '', ['minute', 'hour', 'day'], true) ? $a['unit'] : 'hour'; }
    } elseif ($t === 'notify_admin') $r['text'] = mb_substr((string)($a['text'] ?? $r['reason']), 0, 500);
    if ($t === 'node_evade_port') { $p = (int)($a['port'] ?? 0); if ($p < 1 || $p > 65535) return null; $r['port'] = $p; }
    return $r;
}
/** Admin xác nhận chạy một hành động AI đã đề xuất */
function opsAiExec(array $me, int $id, int $i): array {
    $s = db()->prepare('SELECT * FROM pt_ai_actions WHERE id = ?'); $s->execute([$id]); $row = $s->fetch();
    if (!$row || (int)$row['account_id'] !== (int)$me['id']) fail('Không có đề xuất này.', 404);
    $acts = json_decode((string)$row['actions'], true) ?: []; $res = json_decode((string)$row['results'], true) ?: [];
    $a = $acts[$i] ?? null; if (!$a) fail('Không có hành động này.', 404);
    if (isset($res[$i])) fail('Hành động này đã chạy rồi.');
    if (strtotime($row['created_at'] . ' UTC') < time() - 3600) fail('Đề xuất đã quá 1 giờ — hãy hỏi lại AI với số liệu mới.');
    $need = OPS_AI_ACTIONS[$a['type']][0] ?? null; $perms = secPermsOf($me);
    if (!$need || ($perms !== null && !in_array($need, $perms, true))) fail('Bạn chưa được cấp quyền cho hành động này.', 403);
    $msg = opsAiRun($a, 'AI Agent · xác nhận bởi ' . $me['email']);
    $res[$i] = ['ok' => true, 'msg' => $msg, 'by' => $me['email'], 'at' => gmdate('c')];
    db()->prepare('UPDATE pt_ai_actions SET results = ? WHERE id = ?')->execute([json_encode($res, JSON_UNESCAPED_UNICODE), $id]);
    return ['ok' => true, 'msg' => $msg];
}
/** Chạy một hành động AI đã chuẩn hoá (dùng cho xác nhận tay, tự chạy việc an toàn, và yêu cầu đã được duyệt) */
function opsAiRun(array $a, string $by): string {
    $GLOBALS['ADMIN_ACTOR'] = $by;
    switch ($a['type']) {
        case 'node_maintenance': opsMaintenance((int)$a['node_id'], !empty($a['on']), $a['reason'], null, $by); $msg = (!empty($a['on']) ? 'Đã bật' : 'Đã tắt') . " bảo trì {$a['node']}"; break;
        case 'node_sync': opsSync((int)$a['node_id'], $by); $msg = "Đã yêu cầu đồng bộ {$a['node']}"; break;
        case 'node_disable': db()->prepare('UPDATE px_nodes SET disabled = 1, updated_at = ? WHERE id = ?')->execute([lnow(), $a['node_id']]); opsEvent((int)$a['node_id'], 'auto', 'warn', "Tắt node · $by"); adminLog('px_node', "tắt node #{$a['node_id']} (AI)"); $msg = "Đã tắt {$a['node']}"; break;
        case 'user_suspend': $acc = ptAcc((int)$a['account_id']); if (!$acc) fail('Không còn khách này.', 404);
            secSuspend($acc, secSuspendUntil(['amount' => $a['amount'], 'unit' => $a['unit']]), 'service', $a['reason'], 'Đề xuất của AI Agent', true, false, $by); $msg = "Đã tạm ngưng {$a['user']} {$a['amount']} " . SEC_SUSP_UNITS[$a['unit']]; break;
        case 'user_resume': $acc = ptAcc((int)$a['account_id']); if (!$acc) fail('Không còn khách này.', 404); secResume($acc, $by); $msg = "Đã mở lại {$a['user']}"; break;
        case 'notify_admin': ptAdminTg("🤖 AI Agent: {$a['text']}"); $msg = 'Đã gửi cảnh báo'; break;
        case 'node_flush_dns': case 'node_reprobe':   // 2.46: lệnh an toàn gửi xuống node qua X-Levals-Cmd
            $cmd = $a['type'] === 'node_flush_dns' ? 'flush_dns' : 'reprobe'; guardNodeCmd((int)$a['node_id'], $cmd);
            opsEvent((int)$a['node_id'], 'ai', 'info', OPS_AI_ACTIONS[$a['type']][1] . " · $by" . ($a['reason'] ? " — {$a['reason']}" : '')); adminLog('px_node', "$cmd node #{$a['node_id']} (AI)");
            $msg = "Đã gửi lệnh $cmd tới {$a['node']}"; break;
        case 'node_restart': $r = guardRestart((int)$a['node_id'], 'agent', $by); $msg = $r['message'] ?? "Đã gửi lệnh khởi động lại {$a['node']}"; break;
        case 'node_evade_port': $old = auEvadeApply((int)$a['node_id'], (int)$a['port'], $by); $msg = "Đã đổi {$a['node']} cổng $old → {$a['port']}"; break;   // 2.54
        case 'cloud_scale_up': $r = auCloudCreate($a['reason'] ?: 'AI đề xuất', $by); $msg = "Đã thuê VPS #{$r['id']}"; break;   // 2.54
        default: fail('Hành động không hợp lệ.');
    }
    return $msg;
}
/** Phát hiện nhanh không cần AI (luôn có, kể cả khi chưa cấu hình AI) */
function opsFindings(): array {
    $f = []; $roots = array_values(array_filter(opsNodes(), fn($n) => $n['parent_id'] === null));
    foreach (opsAlerts($roots) as $a) $f[] = $a;
    $ctx = opsAiContext(['top_users']);
    foreach ($ctx['top_users_today_vs_avg7_bytes'] ?? [] as $u) if ($u['today'] > 5 * 1073741824 && $u['avg7'] > 0 && $u['today'] > 4 * $u['avg7']) $f[] = ['level' => 'warn', 'kind' => 'traffic', 'user_id' => $u['user_id'], 'text' => "Khách {$u['name']} dùng " . round($u['today'] / 1073741824, 1) . ' GB hôm nay, gấp ' . round($u['today'] / $u['avg7'], 1) . ' lần trung bình 7 ngày'];
    $online = array_filter($roots, fn($n) => $n['state'] === 'online' && !$n['maintenance'] && !$n['disabled']);
    if (count($online) >= 2) {
        $loads = array_map(fn($n) => $n['users'], $online); $avg = array_sum($loads) / count($loads);
        foreach ($online as $n) if ($avg >= 5 && $n['users'] > 2.5 * $avg) $f[] = ['level' => 'info', 'kind' => 'balance', 'node_id' => $n['id'], 'text' => "Node {$n['name']} gánh {$n['users']} người online, gấp " . round($n['users'] / $avg, 1) . ' lần trung bình — nên chuyển bớt khách sang node khác'];
    }
    return $f;
}

/* ======================= 5. Automation Engine ======================= */
const OPS_TRIGGERS = ['node_offline' => 'Node mất kết nối quá N phút', 'node_cpu' => 'CPU node vượt ngưỡng', 'node_mem' => 'RAM node vượt ngưỡng', 'node_disk' => 'Ổ đĩa node vượt ngưỡng',
    'user_traffic' => 'Khách dùng quá X GB trong ngày', 'audit_hits' => 'Khách vi phạm kiểm duyệt N lần / giờ', 'login_fail' => 'Đăng nhập sai N lần / 15 phút (toàn hệ thống)',
    'out_down' => 'Outbound rớt quá N phút', 'exit_change' => 'IP ra của outbound bị đổi'];
const OPS_ACTIONS = ['notify' => 'Báo Telegram quản trị', 'node_maintenance' => 'Bật bảo trì node', 'user_suspend' => 'Tạm ngưng khách'];
function opsAutoRun(array $nodes): array {
    try { $rules = db()->query('SELECT * FROM px_auto_rules WHERE enabled = 1')->fetchAll(); } catch (\Throwable $e) { return []; }
    $done = []; $pdo = db();
    foreach ($rules as $r) {
        $p = json_decode((string)$r['params'], true) ?: []; $ap = json_decode((string)$r['action_params'], true) ?: [];
        $hits = [];   // [target_key, label, node_id?, account?]
        $onlyNode = (int)($p['node_id'] ?? 0);
        switch ($r['trig']) {
            case 'node_offline':
                $mins = max(1, (int)($p['minutes'] ?? 10));
                foreach ($nodes as $n) if (!$n['disabled'] && !$n['maintenance'] && (!$onlyNode || $onlyNode === $n['id']) && $n['state'] === 'offline' && $n['last_check_at'] && time() - strtotime($n['last_check_at']) >= $mins * 60) $hits[] = ['node:' . $n['id'], "node {$n['name']} mất kết nối ≥ $mins phút", $n['id'], null];
                break;
            case 'node_cpu': case 'node_mem': case 'node_disk':
                $k = substr($r['trig'], 5); $th = max(1, min(100, (int)($p['threshold'] ?? 90))); $mins = max(1, min(60, (int)($p['minutes'] ?? 5)));
                foreach ($nodes as $n) {
                    if ($n['disabled'] || $n['maintenance'] || $n['state'] !== 'online' || ($onlyNode && $onlyNode !== $n['id'])) continue;
                    $s = $pdo->prepare("SELECT COUNT(*) AS c, MIN($k) AS lo FROM px_node_metrics WHERE node_id = ? AND at >= ?"); $s->execute([$n['id'], gmdate('Y-m-d H:i', time() - ($mins - 1) * 60)]); $x = $s->fetch();
                    if ((int)$x['c'] >= max(1, $mins - 1) && (float)$x['lo'] >= $th) $hits[] = ['node:' . $n['id'], strtoupper($k) . " node {$n['name']} ≥ $th% suốt $mins phút", $n['id'], null];
                }
                break;
            case 'user_traffic':
                $gb = max(1, (float)($p['gb'] ?? 50));
                $s = $pdo->prepare('SELECT s.user_id, x.name, SUM(s.u + s.d) AS t FROM px_stat s LEFT JOIN px_users x ON x.id = s.user_id WHERE s.day = ? GROUP BY s.user_id, x.name HAVING SUM(s.u + s.d) >= ' . (int)($gb * 1073741824)); $s->execute([gmdate('Y-m-d')]);
                foreach ($s->fetchAll() as $u) $hits[] = ['user:' . $u['user_id'] . ':' . gmdate('Ymd'), "khách {$u['name']} dùng " . round($u['t'] / 1073741824, 1) . " GB hôm nay (ngưỡng $gb GB)", null, (int)$u['user_id']];
                break;
            case 'audit_hits':
                $nmin = max(1, (int)($p['count'] ?? 20));
                try { $s = $pdo->prepare('SELECT l.user_id, x.name, COUNT(*) AS n FROM px_audit_logs l LEFT JOIN px_users x ON x.id = l.user_id WHERE l.created_at >= ? GROUP BY l.user_id, x.name HAVING COUNT(*) >= ' . (int)$nmin); $s->execute([gmdate('Y-m-d H:i:s', time() - 3600)]);
                    foreach ($s->fetchAll() as $u) $hits[] = ['user:' . $u['user_id'], "khách {$u['name']} vi phạm kiểm duyệt {$u['n']} lần trong 1 giờ", null, (int)$u['user_id']]; } catch (\Throwable $e) {}
                break;
            case 'out_down':   // 2.44: cầu dao SeamlessOut của outbound mở liên tục ≥ N phút
                $mins = max(1, (int)($p['minutes'] ?? 3));
                try { $rows = $pdo->query('SELECT id, name, metrics, disabled, maintenance FROM px_nodes WHERE parent_id IS NULL')->fetchAll(); } catch (\Throwable $e) { $rows = []; }
                foreach ($rows as $nr) {
                    if (!empty($nr['disabled']) || !empty($nr['maintenance']) || ($onlyNode && $onlyNode !== (int)$nr['id'])) continue;
                    $mx = json_decode((string)$nr['metrics'], true) ?: [];
                    foreach ((array)($mx['outbounds'] ?? []) as $tag => $o) {
                        if (!is_array($o) || empty($o['seamless']['open']) || empty($o['down_since']) || time() - (int)$o['down_since'] < $mins * 60) continue;
                        if (!empty($p['tag']) && strcasecmp((string)$p['tag'], (string)$tag) !== 0) continue;
                        $hits[] = ['out:' . $nr['id'] . ':' . $tag . ':' . (int)$o['down_since'], "outbound $tag trên node {$nr['name']} rớt ≥ $mins phút" . (!empty($o['seamless']['sticky']) ? ' (giữ cố định IP ra — khách đang lỗi kết nối)' : ''), (int)$nr['id'], null];
                    }
                }
                break;
            case 'exit_change':   // 2.45: IP ra của outbound đổi (tuỳ chọn: chỉ khi đổi quốc gia)
                try { $rows = $pdo->query('SELECT id, name, metrics, disabled, maintenance FROM px_nodes WHERE parent_id IS NULL')->fetchAll(); } catch (\Throwable $e) { $rows = []; }
                foreach ($rows as $nr) {
                    if (!empty($nr['disabled']) || !empty($nr['maintenance']) || ($onlyNode && $onlyNode !== (int)$nr['id'])) continue;
                    $mx = json_decode((string)$nr['metrics'], true) ?: [];
                    foreach ((array)($mx['outbounds'] ?? []) as $tag => $o) {
                        $c = is_array($o) ? ($o['exit_change'] ?? null) : null;
                        if (!is_array($c) || time() - (int)($c['at'] ?? 0) > 900) continue;
                        if (!empty($p['tag']) && strcasecmp((string)$p['tag'], (string)$tag) !== 0) continue;
                        $cc = !empty($c['from_loc']) && !empty($c['to_loc']) && $c['from_loc'] !== $c['to_loc'];
                        if (!empty($p['country_only']) && !$cc) continue;
                        $hits[] = ['exit:' . $nr['id'] . ':' . $tag . ':' . (int)$c['at'], "IP ra của outbound $tag trên node {$nr['name']} đổi {$c['from']} → {$c['to']}" . ($cc ? " (quốc gia {$c['from_loc']} → {$c['to_loc']})" : ''), (int)$nr['id'], null];
                    }
                }
                break;
            case 'login_fail':
                $nmin = max(1, (int)($p['count'] ?? 30));
                try { $s = $pdo->prepare('SELECT COUNT(*) FROM pt_login_log WHERE ok = 0 AND created_at >= ?'); $s->execute([gmdate('Y-m-d H:i:s', time() - 900)]); $n = (int)$s->fetchColumn();
                    if ($n >= $nmin) $hits[] = ['system', "$n lần đăng nhập sai trong 15 phút", null, null]; } catch (\Throwable $e) {}
                break;
        }
        if (!$hits) continue;
        $cool = max(1, (int)$r['cooldown_min']) * 60; $seen = opsJson('ops_auto_seen'); $fired = false;
        foreach ($hits as [$key, $label, $nodeId, $pxUid]) {
            $sk = $r['id'] . '|' . $key;
            if (isset($seen[$sk]) && time() - (int)$seen[$sk] < $cool) continue;
            $seen[$sk] = time(); $fired = true;
            $msg = opsAutoAct($r, $ap, $label, $nodeId, $pxUid);
            $pdo->prepare('INSERT INTO px_auto_log (rule_id, target, message, created_at) VALUES (?,?,?,?)')->execute([$r['id'], mb_substr($label, 0, 120), mb_substr($msg, 0, 300), lnow()]);
            $done[] = 'auto:' . $r['id'];
        }
        if ($fired) {
            $seen = array_filter($seen, fn($t) => time() - (int)$t < 7 * 86400);
            setSetting('ops_auto_seen', json_encode($seen));
            $pdo->prepare('UPDATE px_auto_rules SET fires = fires + 1, last_fired_at = ? WHERE id = ?')->execute([lnow(), $r['id']]);
        }
    }
    return $done;
}
function opsAutoAct(array $r, array $ap, string $label, ?int $nodeId, ?int $pxUid): string {
    $by = 'Tự động hoá: ' . $r['name'];
    switch ($r['action']) {
        case 'node_maintenance':
            if (!$nodeId) return 'Bỏ qua: quy tắc không gắn với node';
            opsMaintenance($nodeId, true, $label, !empty($ap['minutes']) ? time() + 60 * (int)$ap['minutes'] : null, $by);
            ptAdminTg("⚙️ $by\n$label → đã bật bảo trì node"); return 'Đã bật bảo trì node';
        case 'user_suspend':
            if (!$pxUid) return 'Bỏ qua: quy tắc không gắn với khách';
            $s = db()->prepare('SELECT * FROM pt_accounts WHERE px_user_id = ?'); $s->execute([$pxUid]); $acc = $s->fetch();
            if (!$acc) return 'Bỏ qua: người dùng proxy không có tài khoản cổng khách';
            if (!empty($acc['susp_since'])) return 'Bỏ qua: khách đang tạm ngưng';
            try { secSuspend($acc, secSuspendUntil(['amount' => max(1, (int)($ap['amount'] ?? 1)), 'unit' => in_array($ap['unit'] ?? '', array_keys(SEC_SUSP_UNITS), true) ? $ap['unit'] : 'hour']), 'service', (string)($ap['reason'] ?? $label), $by, true, false, $by); }
            catch (\Throwable $e) { return 'Lỗi: ' . $e->getMessage(); }
            ptAdminTg("⚙️ $by\n$label → đã tạm ngưng {$acc['email']}"); return 'Đã tạm ngưng ' . $acc['email'];
        default:
            ptAdminTg("⚙️ $by\n$label"); return 'Đã báo Telegram';
    }
}
function opsRuleOut(array $r): array {
    return ['id' => (int)$r['id'], 'name' => $r['name'], 'trigger' => $r['trig'], 'params' => json_decode((string)$r['params'], true) ?: (object)[], 'action' => $r['action'],
        'action_params' => json_decode((string)$r['action_params'], true) ?: (object)[], 'enabled' => (bool)$r['enabled'], 'cooldown_min' => (int)$r['cooldown_min'], 'fires' => (int)$r['fires'], 'last_fired_at' => iso($r['last_fired_at'])];
}

/* ======================= Định tuyến admin_ops_* ======================= */
function opsAdminRoute(string $action): never {
    requireAdmin(); $me = ptMe(); $pdo = db();
    if (function_exists('auOpsRoute')) auOpsRoute($action, $me);   // 2.54
    if (function_exists('nxOpsRoute')) nxOpsRoute($action, $me);   // 2.58
    if (function_exists('flOpsRoute')) flOpsRoute($action, $me);   // 2.59
    if (function_exists('geoOpsRoute')) geoOpsRoute($action, $me);   // 2.60
    switch ($action) {
    case 'admin_ops_overview':
        session_write_close_compat();
        $o = opsOverview(); $o['chart'] = opsTrafficChart(in_array($_GET['range'] ?? '', ['24h', '7d', '30d'], true) ? $_GET['range'] : '24h');
        $perms = secPermsOf($me); if ($perms !== null && !in_array('reports', $perms, true) && !in_array('billing', $perms, true)) unset($o['money']);
        out($o);
    case 'admin_ops_node':
        session_write_close_compat(); $nid = (int)($_GET['id'] ?? 0); $h = opsHealth($nid);
        // 2.49: lịch bảo trì, băng thông đo được, FairShare, nhật ký truy cập
        $x = db()->prepare('SELECT metrics' . (insCol('px_nodes', 'fair_share_mbps') ? ', fair_share_mbps, access_trail' : '') . (insCol('px_nodes', 'threat_block') ? ', threat_block' : '') . ' FROM px_nodes WHERE id = ?'); $x->execute([$nid]); $r = $x->fetch() ?: [];
        $mm = json_decode((string)($r['metrics'] ?? ''), true) ?: [];
        out($h + ['maint_sched' => array_values(array_filter(insMaintAll(), fn($m) => (int)$m['node_id'] === $nid)), 'bandwidth' => $mm['bandwidth'] ?? null,
            'threat' => !empty($r['threat_block']) ? ($mm['threat'] ?? ['domains' => 0, 'blocked' => 0]) : null, 'quiet_hour' => $mm['quiet_hour'] ?? null, 'revs_on' => insRevOn(),   // 2.50
            'cert' => $mm['cert'] ?? null, 'watchdog' => $mm['watchdog'] ?? null, 'device_swaps' => $mm['device_swaps'] ?? null,   // 2.52
            'abuse_guard' => $mm['abuse_guard'] ?? null, 'nettune' => $mm['nettune'] ?? null, 'evade' => $mm['evade'] ?? null,   // 2.54
            'smart_route' => $mm['smart_route'] ?? null, 'qos' => $mm['qos'] ?? null, 'reality_sni' => $mm['reality_sni'] ?? null, 'sni_cur' => isset($mm['reality_sni']) && function_exists('auNodeRow') && ($nr = auNodeRow($nid)) ? strtolower((string)((json_decode((string)($nr['protocol_settings'] ?? ''), true) ?: [])['reality_settings']['server_name'] ?? '')) : null,   // 2.56
            'unlock_failover' => $mm['unlock_failover'] ?? null, 'peak' => $mm['peak'] ?? null, 'config_guard' => $mm['config_guard'] ?? null, 'ip_rep' => $mm['ip_rep'] ?? null, 'geo_block' => $mm['geo_block'] ?? null,   // 2.51 · 2.60 GeoGate
            'fair_share_mbps' => (int)($r['fair_share_mbps'] ?? 0), 'access_trail' => !empty($r['access_trail']), 'diag_kinds' => INS_DIAG_KINDS]);
    case 'admin_ops_node_revs':   // 2.50: lịch sử cấu hình node
        session_write_close_compat(); out(insNodeRevs((int)($_GET['id'] ?? 0)));
    case 'admin_ops_node_rev_preview':
        session_write_close_compat(); out(insNodeRevPreview((int)($_GET['id'] ?? 0)));
    case 'admin_ops_node_rev_restore':
        requirePost(); out(insNodeRevRestore(int_in('id'), (string)$me['email']));
    case 'admin_ops_diag':   // 2.49: chẩn đoán từ xa
        requirePost(); $in = input(); out(insDiagStart((int)($in['node_id'] ?? 0), (string)($in['kind'] ?? ''), (string)($in['target'] ?? ''), (string)$me['email']));
    case 'admin_ops_diag_get':
        session_write_close_compat(); out(insDiagGet((string)($_GET['id'] ?? '')));
    case 'admin_ops_access':   // 2.49: tra cứu truy cập của khách (nhạy cảm — quyền bảo mật)
        requirePost(); $in = input(); out(insAccessStart((int)($in['node_id'] ?? 0), (string)($in['q'] ?? ''), (int)($in['hours'] ?? 24), (string)$me['email']));
    case 'admin_ops_maint_sched':   // 2.49: lên lịch bảo trì + báo trước cho khách
        requirePost(); $in = input();
        $start = !empty($in['start']) ? (int)strtotime((string)$in['start']) : 0; if ($start <= 0) fail('Chọn giờ bắt đầu.');
        out(['ok' => true, 'item' => insMaintAdd(int_in('node_id'), $start, (int)($in['minutes'] ?? 60), (string)($in['note'] ?? ''), (int)($in['notify_h'] ?? 2), !empty($in['notify']), (string)$me['email'])]);
    case 'admin_ops_maint_sched_del':
        requirePost(); insMaintDel((string)(input()['id'] ?? ''), (string)$me['email']); out(['ok' => true]);
    case 'admin_ops_events':
        session_write_close_compat(); out(['items' => opsEventsList(['node_id' => (int)($_GET['node_id'] ?? 0), 'level' => (string)($_GET['level'] ?? ''), 'limit' => 300])]);
    case 'admin_ops_maint':
        requirePost(); $in = input();
        $on = !empty($in['on']); $until = null;
        if ($on && !empty($in['minutes'])) $until = time() + 60 * max(1, min(60 * 24 * 30, (int)$in['minutes']));
        opsMaintenance(int_in('id'), $on, trim((string)($in['note'] ?? '')), $until, (string)$me['email']);
        out(['ok' => true]);
    case 'admin_ops_sync':
        requirePost(); $id = int_in('id');
        if ($id) opsSync($id, (string)$me['email']); else { if (function_exists('pxUsersBump')) pxUsersBump(); foreach (opsNodes() as $n) if ($n['parent_id'] === null) opsSync($n['id'], (string)$me['email']); }
        adminLog('px_node', 'yêu cầu đồng bộ cấu hình ' . ($id ? "node #$id" : 'mọi node')); out(['ok' => true]);
    case 'admin_ops_restart':   // 2.39: khởi động lại node agent (qua kênh node hoặc SSH)
        requirePost(); @set_time_limit(90);
        out(guardRestart(int_in('id'), (string)(input()['via'] ?? 'agent'), (string)$me['email']));
    case 'admin_ops_thresholds':
        requirePost(); $in = input();
        foreach (['cpu', 'mem', 'disk'] as $k) setSetting("ops_{$k}_warn", (string)max(10, min(100, (int)($in[$k] ?? 90))));
        out(['ok' => true, 'thresholds' => opsThresholds()]);
    case 'admin_ops_logs':
        session_write_close_compat();
        out(['items' => opsLogs(['src' => array_filter(explode(',', (string)($_GET['src'] ?? ''))), 'q' => $_GET['q'] ?? '', 'level' => $_GET['level'] ?? '', 'node_id' => $_GET['node_id'] ?? 0,
            'from' => $_GET['from'] ?? '', 'to' => $_GET['to'] ?? '', 'limit' => $_GET['limit'] ?? 300]), 'sources' => OPS_LOG_SRC]);
    case 'admin_ops_ai':
        session_write_close_compat();
        $s = $pdo->prepare('SELECT * FROM pt_ai_actions WHERE account_id = ? ORDER BY id DESC LIMIT 20'); $s->execute([$me['id']]);
        out(['on' => function_exists('ptAiOn') && ptAiOn(), 'agents' => array_map(fn($k, $v) => ['key' => $k, 'title' => $v[0]], array_keys(OPS_AGENTS), OPS_AGENTS),
            'actions' => array_map(fn($k, $v) => ['key' => $k, 'title' => $v[1], 'perm' => $v[0]], array_keys(OPS_AI_ACTIONS), OPS_AI_ACTIONS),
            'allowed' => array_values(array_filter(json_decode((string)setting('ops_ai_actions', ''), true) ?: array_keys(OPS_AI_ACTIONS))), 'findings' => opsFindings(),
            'history' => array_map(fn($r) => ['id' => (int)$r['id'], 'agent' => $r['agent'], 'question' => $r['question'], 'answer' => $r['answer'], 'actions' => json_decode((string)$r['actions'], true) ?: [], 'results' => json_decode((string)$r['results'], true) ?: (object)[], 'at' => iso($r['created_at'])], $s->fetchAll())]);
    case 'admin_ops_ai_ask':
        requirePost(); $in = input(); @set_time_limit(120); session_write_close_compat();
        out(opsAiAsk($me, (string)($in['agent'] ?? 'system'), (string)($in['question'] ?? ''), is_array($in['history'] ?? null) ? $in['history'] : []));
    case 'admin_ops_ai_exec':
        requirePost(); out(opsAiExec($me, int_in('id'), (int)(input()['i'] ?? -1)));
    case 'admin_ops_ai_run':   // 2.46: chỉ chạy qua hộp duyệt (đề xuất tự động của AI NodeMind đã được chủ trang duyệt)
        requirePost(); if (empty($GLOBALS['__appr_bypass'])) fail('Hành động này chỉ chạy sau khi chủ trang duyệt.', 403);
        $in = input(); $s = $pdo->prepare('SELECT * FROM pt_ai_actions WHERE id = ?'); $s->execute([(int)($in['ai_id'] ?? 0)]); $row = $s->fetch();
        $acts = $row ? (json_decode((string)$row['actions'], true) ?: []) : []; $i = (int)($in['i'] ?? -1); $a = $acts[$i] ?? null;
        if (!$a) fail('Không còn đề xuất này.', 404);
        $msg = opsAiRun($a, (string)($GLOBALS['__appr_actor'] ?? 'AI NodeMind'));
        $res = json_decode((string)$row['results'], true) ?: []; $res[$i] = ['ok' => true, 'msg' => $msg, 'by' => 'approved', 'at' => gmdate('c')];
        $pdo->prepare('UPDATE pt_ai_actions SET results = ? WHERE id = ?')->execute([json_encode($res, JSON_UNESCAPED_UNICODE), $row['id']]);
        out(['ok' => true, 'msg' => $msg]);
    case 'admin_ops_mind':   // 2.46: trang NodeMind
        session_write_close_compat(); out(mindOverview());
    case 'admin_ops_compare':   // 2.47: so sánh node
        session_write_close_compat(); out(insCompare((int)($_GET['hours'] ?? 24)) + ['quality_sort' => insQualityOn(), 'block_ports' => implode(',', insBlockPorts())]);
    case 'admin_ops_compare_cfg':   // 2.48: xếp node theo chất lượng + cổng dự phòng BlockWatch
        requirePost(); if (!vpnOwner()) fail('Chỉ chủ trang mới đổi được cài đặt này.', 403);
        $in = input();
        if (array_key_exists('quality_sort', $in)) setSetting('px_sub_quality', !empty($in['quality_sort']) ? '1' : '0');
        if (array_key_exists('block_ports', $in)) { $ps = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;]+/', (string)$in['block_ports']) ?: []), fn($x) => $x >= 1 && $x <= 65535))); if (!$ps) fail('Cần ít nhất một cổng dự phòng hợp lệ.'); setSetting('block_ports', implode(',', array_slice($ps, 0, 20))); }
        adminLog('px_node', 'cài đặt so sánh node: xếp theo chất lượng ' . (insQualityOn() ? 'bật' : 'tắt') . ', cổng dự phòng ' . implode(',', insBlockPorts()));
        out(['ok' => true, 'quality_sort' => insQualityOn(), 'block_ports' => implode(',', insBlockPorts())]);
    case 'admin_ops_port_switch':   // 2.48: BlockWatch — chỉ chạy sau khi chủ trang duyệt
        requirePost(); if (empty($GLOBALS['__appr_bypass'])) fail('Hành động này chỉ chạy sau khi chủ trang duyệt.', 403);
        $in = input(); out(['ok' => true, 'msg' => insPortSwitch((int)($in['node_id'] ?? 0), (int)($in['from'] ?? 0), (int)($in['port'] ?? 0), (string)($GLOBALS['__appr_actor'] ?? 'BlockWatch'))]);
    case 'admin_ops_mind_cfg':
        requirePost(); if (!vpnOwner()) fail('Chỉ chủ trang mới đổi được cài đặt NodeMind.', 403);
        $in = input(); $cur = mindCfg(); $kinds = [];
        foreach (MIND_KINDS as $k => $_) { $x = is_array($in['kinds'][$k] ?? null) ? $in['kinds'][$k] : $cur['kinds'][$k];
            $kinds[$k] = ['suggest' => !empty($x['suggest']), 'amount' => max(1, min(720, (int)($x['amount'] ?? 1))), 'unit' => in_array($x['unit'] ?? '', ['minute', 'hour', 'day'], true) ? $x['unit'] : 'hour']; }
        setSetting('mind_cfg', json_encode(['abuse_on' => !empty($in['abuse_on']), 'triage_on' => !empty($in['triage_on']), 'kinds' => $kinds,
            'tg_on' => !empty($in['tg_on']), 'anom_on' => !empty($in['anom_on']), 'anom_x' => max(2, min(20, (int)($in['anom_x'] ?? 3))), 'anom_min_gb' => max(1, min(1000, (int)($in['anom_min_gb'] ?? 5)))]));
        adminLog('ai', 'cài đặt NodeMind: phát hiện lạm dụng ' . (!empty($in['abuse_on']) ? 'bật' : 'tắt') . ', AI tự phân tích ' . (!empty($in['triage_on']) ? 'bật' : 'tắt'));
        out(['ok' => true, 'cfg' => mindCfg()]);
    case 'admin_ops_ai_cfg':   // chủ trang chọn hành động AI được phép đề xuất
        requirePost(); if (!vpnOwner()) fail('Chỉ chủ trang mới đổi được quyền của AI.', 403);
        $keys = array_values(array_intersect(array_keys(OPS_AI_ACTIONS), (array)(input()['actions'] ?? [])));
        setSetting('ops_ai_actions', json_encode($keys ?: ['__none'])); adminLog('ai', 'quyền đề xuất của AI: ' . (implode(', ', $keys) ?: 'không có'));
        out(['ok' => true]);
    case 'admin_ops_auto':
        session_write_close_compat();
        $log = $pdo->query('SELECT l.*, r.name FROM px_auto_log l LEFT JOIN px_auto_rules r ON r.id = l.rule_id ORDER BY l.id DESC LIMIT 100')->fetchAll();
        out(['rules' => array_map('opsRuleOut', $pdo->query('SELECT * FROM px_auto_rules ORDER BY id DESC')->fetchAll()), 'triggers' => OPS_TRIGGERS, 'actions' => OPS_ACTIONS,
            'log' => array_map(fn($r) => ['id' => (int)$r['id'], 'rule' => $r['name'], 'target' => $r['target'], 'message' => $r['message'], 'at' => iso($r['created_at'])], $log)]);
    case 'admin_ops_auto_save':
        requirePost(); $in = input();
        $tr = (string)($in['trigger'] ?? ''); $ac = (string)($in['action'] ?? 'notify');
        if (!isset(OPS_TRIGGERS[$tr])) fail('Chọn điều kiện.'); if (!isset(OPS_ACTIONS[$ac])) fail('Chọn hành động.');
        if ($ac === 'node_maintenance' && !str_starts_with($tr, 'node_')) fail('Bật bảo trì chỉ dùng với điều kiện của node.');
        if ($ac === 'user_suspend' && !in_array($tr, ['user_traffic', 'audit_hits'], true)) fail('Tạm ngưng khách chỉ dùng với điều kiện của khách.');
        $clean = fn($a) => array_map(fn($v) => is_numeric($v) ? $v + 0 : mb_substr((string)$v, 0, 200), array_filter(is_array($a) ? $a : [], fn($v) => is_scalar($v)));
        $vals = [lstr('name', 80) ?: OPS_TRIGGERS[$tr], $tr, json_encode($clean($in['params'] ?? [])), $ac, json_encode($clean($in['action_params'] ?? [])), empty($in['enabled']) && array_key_exists('enabled', $in) ? 0 : 1, max(1, min(10080, (int)($in['cooldown_min'] ?? 60)))];
        if ($id = int_in('id')) $pdo->prepare('UPDATE px_auto_rules SET name = ?, trig = ?, params = ?, action = ?, action_params = ?, enabled = ?, cooldown_min = ? WHERE id = ?')->execute([...$vals, $id]);
        else $pdo->prepare('INSERT INTO px_auto_rules (name, trig, params, action, action_params, enabled, cooldown_min, created_at) VALUES (?,?,?,?,?,?,?,?)')->execute([...$vals, lnow()]);
        adminLog('auto', ($id ? 'sửa' : 'thêm') . ' quy tắc tự động: ' . $vals[0]); out(['ok' => true]);
    case 'admin_ops_auto_del':
        requirePost(); $pdo->prepare('DELETE FROM px_auto_rules WHERE id = ?')->execute([int_in('id')]); adminLog('auto', 'xoá quy tắc tự động #' . int_in('id')); out(['ok' => true]);
    }
    fail('Không có chức năng này.', 404);
}

/* ======================= 6. Levals RequestMeter™ (2.41) ======================= */
/** Bảng px_stat đã có cột reqs chưa (migration 2026_12_10_017000) — nhớ trong 1 yêu cầu */
function opsHasReqs(): bool {
    $rq = &rq();
    if (!array_key_exists('ops_has_reqs', $rq)) {
        try { $rq['ops_has_reqs'] = \Illuminate\Support\Facades\Schema::hasColumn('px_stat', 'reqs'); } catch (\Throwable $e) {
            try { db()->query('SELECT reqs FROM px_stat LIMIT 1'); $rq['ops_has_reqs'] = true; } catch (\Throwable $e2) { $rq['ops_has_reqs'] = false; }
        }
    }
    return $rq['ops_has_reqs'];
}
/** Node gửi {"reqs": {uid: số request}} → cộng vào px_stat / px_stat_hour của ngày / giờ hiện tại */
/** 2.45: cột reqs_udp (phần UDP trong tổng request) đã có chưa */
function opsHasReqsUdp(): bool {
    $rq = &rq();
    if (!array_key_exists('ops_has_reqs_udp', $rq)) {
        try { db()->query('SELECT reqs_udp FROM px_stat LIMIT 1'); $rq['ops_has_reqs_udp'] = true; } catch (\Throwable $e) { $rq['ops_has_reqs_udp'] = false; }
    }
    return $rq['ops_has_reqs_udp'];
}
/** Số request node gửi: `$data` = tổng (TCP + UDP) từng khách, `$udp` = phần UDP (levals-node ≥ 0.52) */
function opsReqsIn(array $node, $data, $udp = null): void {
    if (!is_array($data) || !$data || !opsHasReqs()) return;
    $allow = function_exists('pxAllowedNodeUidMap') ? pxAllowedNodeUidMap($node) : null;
    $day = gmdate('Y-m-d'); $hr = gmdate('Y-m-d H'); $nid = (int)$node['id'];
    $my = isMysql(); $hu = opsHasReqsUdp(); $udp = is_array($udp) ? $udp : [];
    $q = function (string $tb, string $key) use ($my, $hu): string {
        $cols = $hu ? 'reqs, reqs_udp' : 'reqs'; $vals = $hu ? '?, ?' : '?';
        $upd = $my ? ($hu ? 'reqs = reqs + VALUES(reqs), reqs_udp = reqs_udp + VALUES(reqs_udp)' : 'reqs = reqs + VALUES(reqs)')
            : ($hu ? 'reqs = reqs + excluded.reqs, reqs_udp = reqs_udp + excluded.reqs_udp' : 'reqs = reqs + excluded.reqs');
        return "INSERT INTO $tb ($key, node_id, user_id, u, d, $cols) VALUES (?,?,?,0,0,$vals) " . ($my ? "ON DUPLICATE KEY UPDATE $upd" : "ON CONFLICT($key, node_id, user_id) DO UPDATE SET $upd");
    };
    $sd = db()->prepare($q('px_stat', 'day')); $sh = db()->prepare($q('px_stat_hour', 'hour'));
    $n = 0; $pdo = db(); $tx = !$pdo->inTransaction() && $pdo->beginTransaction();   // một giao dịch: SQLite không fsync từng dòng
    try {
        foreach ($data as $uid => $cnt) {
            $uid = (int)$uid; $cnt = (int)$cnt;
            if ($uid <= 0 || $cnt <= 0 || $cnt > 10000000 || ($allow !== null && !isset($allow[$uid]))) continue;
            $u = max(0, min($cnt, (int)($udp[$uid] ?? $udp[(string)$uid] ?? 0)));
            $sd->execute($hu ? [$day, $nid, $uid, $cnt, $u] : [$day, $nid, $uid, $cnt]);
            try { $sh->execute($hu ? [$hr, $nid, $uid, $cnt, $u] : [$hr, $nid, $uid, $cnt]); } catch (\Throwable $e) {}
            if (++$n >= 20000) break;
        }
        if ($tx) $pdo->commit();
    } catch (\Throwable $e) { if ($tx && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
