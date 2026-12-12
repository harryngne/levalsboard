<?php
/**
 * 2.47 · Levals Insight™
 *   1. So sánh node: độ trễ / tỉ lệ lỗi theo giờ (LatencyWatch của levals-node ≥ 0.57), thời gian hoạt động, tải,
 *      IP ra hiện tại và các lần đổi IP — trên cùng khung thời gian.
 *   2. Cảnh báo khách dùng bất thường: lưu lượng 24 giờ vượt N lần mức trung bình 7 ngày trước.
 *   3. Báo cáo tháng: lưu lượng, doanh thu, khách mới, sự cố — trang in được (lưu PDF từ trình duyệt).
 */

/** Dữ liệu theo giờ của một outbound: [[giờ_unix, ok, lỗi, tb_ms, p95_ms, max_ms], …] (tối đa 24) */
function insHourlyClean($h): ?array {
    if (!is_array($h)) return null;
    $out = [];
    foreach (array_slice($h, -24) as $r) {
        if (!is_array($r) || count($r) < 6) continue;
        $v = array_map(fn($x) => max(0, (int)$x), array_slice(array_values($r), 0, 6));
        if ($v[0] % 3600 !== 0) continue;
        $out[] = $v;
    }
    return $out;
}

/* ======================= 1. So sánh node ======================= */
function insCompare(int $hours): array {
    $hours = max(6, min(72, $hours));
    $end = (int)(floor(time() / 3600) * 3600); $start = $end - ($hours - 1) * 3600;
    $buckets = []; for ($t = $start; $t <= $end; $t += 3600) $buckets[] = $t;
    $idx = array_flip($buckets);
    $nodes = array_values(array_filter(opsNodes(), fn($n) => $n['parent_id'] === null && !$n['disabled']));
    $ids = array_column($nodes, 'id');
    $raw = [];
    if ($ids) {
        $s = db()->prepare('SELECT node_id, at, cpu, up, down, conns FROM px_node_metrics WHERE at >= ?'); $s->execute([gmdate('Y-m-d H:i', $start)]);
        foreach ($s->fetchAll() as $r) {
            $t = strtotime($r['at'] . ' UTC'); if ($t === false) continue;
            $b = (int)(floor($t / 3600) * 3600); if (!isset($idx[$b])) continue;
            $x = &$raw[(int)$r['node_id']][$b];
            $x['n'] = ($x['n'] ?? 0) + 1; $x['cpu'] = ($x['cpu'] ?? 0) + (float)$r['cpu']; $x['bw'] = ($x['bw'] ?? 0) + (int)$r['up'] + (int)$r['down']; $x['conns'] = ($x['conns'] ?? 0) + (int)$r['conns'];
            unset($x);
        }
    }
    $ev = [];
    $s = db()->prepare("SELECT node_id, kind, level, message, created_at FROM px_node_events WHERE created_at >= ? AND kind IN ('offline', 'exit', 'latency', 'outbound') ORDER BY id DESC");
    $s->execute([gmdate('Y-m-d H:i:s', $start)]);
    foreach ($s->fetchAll() as $r) $ev[(int)$r['node_id']][] = $r;
    $meta = [];
    foreach (db()->query('SELECT id, metrics FROM px_nodes WHERE parent_id IS NULL')->fetchAll() as $r) $meta[(int)$r['id']] = json_decode((string)$r['metrics'], true) ?: [];
    $out = [];
    foreach ($nodes as $n) {
        $id = $n['id']; $m = $meta[$id] ?? [];
        $cpu = $bw = $conns = array_fill(0, count($buckets), null); $mins = 0;
        foreach ($raw[$id] ?? [] as $b => $x) {
            $i = $idx[$b]; $mins += $x['n'];
            $cpu[$i] = round($x['cpu'] / $x['n'], 1); $bw[$i] = (int)round($x['bw'] / $x['n']); $conns[$i] = (int)round($x['conns'] / $x['n']);
        }
        // phút đã qua trong khung (giờ hiện tại chưa đủ 60 phút)
        $span = max(1, (int)floor((time() - $start) / 60));
        // độ trễ: gộp mọi outbound theo giờ (trung bình có trọng số theo số lần quay số thành công)
        $agg = []; $outs = []; $exits = [];
        foreach ((array)($m['outbounds'] ?? []) as $tag => $o) {
            $sm = is_array($o['seamless'] ?? null) ? $o['seamless'] : [];
            foreach ((array)($sm['hourly'] ?? []) as [$h, $ok, $fail, $avg, $p95]) {
                if (!isset($idx[$h])) continue;
                $a = &$agg[$h]; $a['ok'] = ($a['ok'] ?? 0) + $ok; $a['fail'] = ($a['fail'] ?? 0) + $fail; $a['sum'] = ($a['sum'] ?? 0) + $avg * $ok; $a['p95'] = max($a['p95'] ?? 0, $p95); unset($a);
            }
            $outs[] = ['tag' => (string)$tag, 'srtt' => $sm['srtt_ms'] ?? ($o['rtt_ms'] ?? null), 'open' => !empty($sm['open']), 'degraded' => $sm['degraded'] ?? null];
            if (!empty($o['exit']['ip'])) $exits[] = ['tag' => (string)$tag, 'ip' => $o['exit']['ip'], 'loc' => $o['exit']['loc'] ?? null];
        }
        if (!empty($m['exit_direct']['ip'])) array_unshift($exits, ['tag' => 'direct', 'ip' => $m['exit_direct']['ip'], 'loc' => $m['exit_direct']['loc'] ?? null]);
        $lat = array_fill(0, count($buckets), null); $failp = array_fill(0, count($buckets), null);
        foreach ($agg as $h => $a) {
            $i = $idx[$h]; $tot = $a['ok'] + $a['fail'];
            if ($a['ok'] > 0) $lat[$i] = ['avg' => (int)round($a['sum'] / $a['ok']), 'p95' => (int)$a['p95']];
            if ($tot > 0) $failp[$i] = round($a['fail'] * 100 / $tot, 1);
        }
        $nev = $ev[$id] ?? [];
        $okLat = array_values(array_filter($lat)); $okFail = array_values(array_filter($failp, fn($v) => $v !== null));
        $out[] = ['id' => $id, 'name' => $n['name'], 'country' => $n['country'], 'state' => $n['state'], 'version' => $n['version'], 'maintenance' => $n['maintenance'],
            'uptime_pct' => round(min(100, $mins * 100 / $span), 1),
            'lat_avg' => $okLat ? (int)round(array_sum(array_column($okLat, 'avg')) / count($okLat)) : null,
            'fail_pct' => $okFail ? round(array_sum($okFail) / count($okFail), 1) : null,
            'offline_n' => count(array_filter($nev, fn($e) => $e['kind'] === 'offline')),
            'outbound_drops' => count(array_filter($nev, fn($e) => $e['kind'] === 'outbound' && $e['level'] === 'error')),
            'exit_changes' => array_map(fn($e) => ['at' => iso($e['created_at']), 'msg' => $e['message']], array_slice(array_values(array_filter($nev, fn($e) => $e['kind'] === 'exit')), 0, 10)),
            'slow' => array_map(fn($e) => ['at' => iso($e['created_at']), 'msg' => $e['message']], array_slice(array_values(array_filter($nev, fn($e) => $e['kind'] === 'latency' && $e['level'] === 'warn')), 0, 5)),
            'exits' => array_slice($exits, 0, 8), 'outs' => array_slice($outs, 0, 12),
            'lat' => $lat, 'fail' => $failp, 'cpu' => $cpu, 'bw' => $bw, 'conns' => $conns];
    }
    return ['hours' => $hours, 'buckets' => $buckets, 'nodes' => $out];
}

/* ======================= 2. Khách dùng bất thường ======================= */
/** Mỗi giờ: khách có lưu lượng 24 giờ qua ≥ X lần trung bình/ngày của 7 ngày trước (và ≥ ngưỡng GB) → sự cố + Telegram */
function insAnomTick(bool $force = false): array {
    $cfg = mindCfg(); if (!$cfg['anom_on']) return [];
    if (!$force && !cache()->add('anom_tick', 1, 3600)) return [];
    $pdo = db(); $minB = (int)$cfg['anom_min_gb'] * 1073741824; $x = (int)$cfg['anom_x'];
    try {
        $s = $pdo->prepare('SELECT user_id, SUM(u + d) AS b FROM px_stat_hour WHERE hour >= ? GROUP BY user_id HAVING SUM(u + d) >= ' . $minB);
        $s->execute([gmdate('Y-m-d H', time() - 23 * 3600)]);
        $last = []; foreach ($s->fetchAll() as $r) $last[(int)$r['user_id']] = (int)$r['b'];
    } catch (\Throwable $e) { return []; }
    if (!$last) return [];
    $today = gmdate('Y-m-d'); $from = gmdate('Y-m-d', time() - 7 * 86400);
    $in = implode(',', array_map('intval', array_keys($last)));
    $s = $pdo->prepare("SELECT user_id, SUM(u + d) AS b, COUNT(DISTINCT day) AS n FROM px_stat WHERE day >= ? AND day < ? AND user_id IN ($in) GROUP BY user_id");
    $s->execute([$from, $today]);
    $base = []; foreach ($s->fetchAll() as $r) $base[(int)$r['user_id']] = [(int)$r['b'], (int)$r['n']];
    $list = json_decode((string)setting('anom_list', ''), true) ?: []; $done = [];
    foreach ($last as $uid => $b24) {
        [$b7, $days] = $base[$uid] ?? [0, 0];
        if ($days < 3) continue;   // khách mới / ít dữ liệu: chưa có mức nền
        $avg = intdiv($b7, 7);
        if ($avg <= 0 || $b24 < $avg * $x) continue;
        if (!cache()->add('anom:' . $uid, 1, 86400)) continue;   // mỗi khách 1 cảnh báo / ngày
        $q = $pdo->prepare('SELECT a.id, a.email, x.name FROM px_users x LEFT JOIN pt_accounts a ON a.px_user_id = x.id WHERE x.id = ?'); $q->execute([$uid]); $u = $q->fetch() ?: [];
        $who = $u['email'] ?? ($u['name'] ?? "#$uid");
        $ratio = round($b24 / $avg, 1);
        $gb = fn($v) => number_format($v / 1073741824, 2, ',', '.') . ' GB';
        array_unshift($list, ['uid' => $uid, 'account_id' => isset($u['id']) ? (int)$u['id'] : null, 'who' => $who, 'b24' => $b24, 'avg' => $avg, 'ratio' => $ratio, 'at' => gmdate('c')]);
        $GLOBALS['ADMIN_ACTOR'] = 'Insight';
        adminLog('px_user', "dùng bất thường: $who — " . $gb($b24) . " / 24 giờ, gấp {$ratio}× trung bình 7 ngày (" . $gb($avg) . '/ngày)');
        if (function_exists('ptAdminTg')) ptAdminTg("📈 Khách dùng bất thường: $who\n24 giờ qua: " . $gb($b24) . " — gấp {$ratio}× trung bình 7 ngày (" . $gb($avg) . '/ngày).');
        $done[] = 'anom:' . $uid;
    }
    if ($done) setSetting('anom_list', json_encode(array_slice($list, 0, 50), JSON_UNESCAPED_UNICODE));
    return $done;
}
function insAnomList(): array {
    $list = json_decode((string)setting('anom_list', ''), true) ?: [];
    return array_values(array_filter($list, fn($r) => is_array($r) && strtotime((string)($r['at'] ?? '')) >= time() - 7 * 86400));
}

/* ======================= 3. Báo cáo tháng ======================= */
function insMonthly(string $ym): array {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $mm) || (int)$mm[2] < 1 || (int)$mm[2] > 12) $ym = gmdate('Y-m');
    $from = "$ym-01"; $next = gmdate('Y-m-01', strtotime("$from +1 month UTC"));
    $prevFrom = gmdate('Y-m-01', strtotime("$from -1 month UTC"));
    $pdo = db();
    $one = function (string $sql, array $a) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
    $all = function (string $sql, array $a) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchAll(); };
    $traffic = fn($f, $t) => (int)$one('SELECT COALESCE(SUM(u + d), 0) FROM px_stat WHERE day >= ? AND day < ?', [$f, $t]);
    $ts = fn($d) => "$d 00:00:00";
    $money = fn($f, $t) => [
        'topup' => (int)$one("SELECT COALESCE(SUM(paid),0) FROM pt_topups WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?", [$ts($f), $ts($t)]),
        'sales' => (int)$one('SELECT COALESCE(SUM(paid),0) FROM pt_orders WHERE created_at >= ? AND created_at < ?', [$ts($f), $ts($t)]),
        'orders' => (int)$one('SELECT COUNT(*) FROM pt_orders WHERE created_at >= ? AND created_at < ?', [$ts($f), $ts($t)]),
        'signups' => (int)$one('SELECT COUNT(*) FROM pt_accounts WHERE created_at >= ? AND created_at < ?', [$ts($f), $ts($t)]),
    ];
    $days = [];
    foreach ($all('SELECT day, SUM(u + d) AS b FROM px_stat WHERE day >= ? AND day < ? GROUP BY day ORDER BY day', [$from, $next]) as $r) $days[] = ['day' => (string)$r['day'], 'bytes' => (int)$r['b']];
    $nodes = array_map(fn($r) => ['name' => $r['name'] ?? ('#' . $r['node_id']), 'bytes' => (int)$r['b'], 'users' => (int)$r['n']],
        $all('SELECT s.node_id, n.name, SUM(s.u + s.d) AS b, COUNT(DISTINCT s.user_id) AS n FROM px_stat s LEFT JOIN px_nodes n ON n.id = s.node_id WHERE s.day >= ? AND s.day < ? GROUP BY s.node_id, n.name ORDER BY b DESC LIMIT 30', [$from, $next]));
    $users = array_map(fn($r) => ['who' => $r['email'] ?? ($r['name'] ?? ('#' . $r['user_id'])), 'bytes' => (int)$r['b']],
        $all('SELECT s.user_id, x.name, a.email, SUM(s.u + s.d) AS b FROM px_stat s LEFT JOIN px_users x ON x.id = s.user_id LEFT JOIN pt_accounts a ON a.px_user_id = s.user_id WHERE s.day >= ? AND s.day < ? GROUP BY s.user_id, x.name, a.email ORDER BY b DESC LIMIT 10', [$from, $next]));
    $active = (int)$one('SELECT COUNT(DISTINCT user_id) FROM px_stat WHERE day >= ? AND day < ?', [$from, $next]);
    $inc = []; $byNode = [];
    foreach ($all('SELECT e.node_id, n.name, e.kind, e.level FROM px_node_events e LEFT JOIN px_nodes n ON n.id = e.node_id WHERE e.created_at >= ? AND e.created_at < ?', [$ts($from), $ts($next)]) as $r) {
        if ($r['level'] === 'info') continue;
        $inc[$r['kind']] = ($inc[$r['kind']] ?? 0) + 1;
        $k = $r['name'] ?? ('#' . $r['node_id']); $byNode[$k] = ($byNode[$k] ?? 0) + 1;
    }
    arsort($inc); arsort($byNode);
    $plans = array_map(fn($r) => ['name' => $r['name'], 'n' => (int)$r['n'], 'total' => (int)$r['total']],
        $all('SELECT plan_name AS name, COUNT(*) AS n, COALESCE(SUM(paid),0) AS total FROM pt_orders WHERE created_at >= ? AND created_at < ? GROUP BY plan_name ORDER BY total DESC LIMIT 8', [$ts($from), $ts($next)]));
    $ai = (int)$one("SELECT COUNT(*) FROM pt_ai_actions WHERE agent = 'triage' AND created_at >= ? AND created_at < ?", [$ts($from), $ts($next)]);
    return ['month' => $ym, 'generated_at' => gmdate('c'), 'site' => function_exists('ptTitle') ? ptTitle() : '', 'currency' => ptCur(), 'decimals' => PT_DEC[ptCur()],
        'traffic' => $traffic($from, $next), 'traffic_prev' => $traffic($prevFrom, $from), 'active_users' => $active,
        'money' => $money($from, $next), 'money_prev' => $money($prevFrom, $from),
        'days' => $days, 'nodes' => $nodes, 'top_users' => $users, 'plans' => $plans,
        'incidents' => array_map(fn($k, $v) => ['kind' => $k, 'n' => $v], array_keys($inc), $inc),
        'incident_nodes' => array_slice(array_map(fn($k, $v) => ['name' => $k, 'n' => $v], array_keys($byNode), $byNode), 0, 10),
        'ai_triage' => $ai];
}

/* ======================= 2.48 · 4. Báo cáo tuần qua Telegram ======================= */
function insWeeklyCfg(): array {
    $j = json_decode((string)setting('weekly_cfg', ''), true) ?: [];
    return ['on' => !array_key_exists('on', $j) || !empty($j['on']), 'dow' => max(1, min(7, (int)($j['dow'] ?? 1))), 'hour' => max(0, min(23, (int)($j['hour'] ?? 1)))];
}
/** Tóm tắt 7 ngày (kết thúc ở $end, UTC) so với 7 ngày trước đó */
function insWeekly(?int $end = null): array {
    $end ??= (int)(floor(time() / 86400) * 86400); $start = $end - 7 * 86400; $prev = $start - 7 * 86400;
    $pdo = db();
    $one = function (string $sql, array $a) use ($pdo) { $s = $pdo->prepare($sql); $s->execute($a); return $s->fetchColumn(); };
    $d = fn(int $t) => gmdate('Y-m-d', $t); $ts = fn(int $t) => gmdate('Y-m-d H:i:s', $t);
    $p = function (int $f, int $t) use ($one, $d, $ts) { return [
        'traffic' => (int)$one('SELECT COALESCE(SUM(u + d), 0) FROM px_stat WHERE day >= ? AND day < ?', [$d($f), $d($t)]),
        'topup' => (int)$one("SELECT COALESCE(SUM(paid),0) FROM pt_topups WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?", [$ts($f), $ts($t)]),
        'sales' => (int)$one('SELECT COALESCE(SUM(paid),0) FROM pt_orders WHERE created_at >= ? AND created_at < ?', [$ts($f), $ts($t)]),
        'orders' => (int)$one('SELECT COUNT(*) FROM pt_orders WHERE created_at >= ? AND created_at < ?', [$ts($f), $ts($t)]),
        'signups' => (int)$one('SELECT COUNT(*) FROM pt_accounts WHERE created_at >= ? AND created_at < ?', [$ts($f), $ts($t)]),
        'incidents' => (int)$one("SELECT COUNT(*) FROM px_node_events WHERE level <> 'info' AND created_at >= ? AND created_at < ?", [$ts($f), $ts($t)]),
    ]; };
    $cur = $p($start, $end); $old = $p($prev, $start);
    $s = $pdo->prepare("SELECT n.name, COUNT(*) AS c FROM px_node_events e LEFT JOIN px_nodes n ON n.id = e.node_id WHERE e.level <> 'info' AND e.created_at >= ? AND e.created_at < ? GROUP BY n.name ORDER BY c DESC LIMIT 3");
    $s->execute([$ts($start), $ts($end)]); $worst = array_map(fn($r) => ['name' => $r['name'] ?? '?', 'n' => (int)$r['c']], $s->fetchAll());
    $anom = count(array_filter(insAnomList(), fn($r) => strtotime((string)$r['at']) >= $start));
    $churn = count(insChurn(7)['items']);
    return ['from' => $d($start), 'to' => $d($end - 86400), 'cur' => $cur, 'prev' => $old, 'worst' => $worst, 'anom' => $anom, 'churn' => $churn];
}
function insWeeklyText(array $w): string {
    $pct = fn($a, $b) => $b ? (($a >= $b ? '▲' : '▼') . abs((int)round(($a / $b - 1) * 100)) . '%') : '';
    $gb = fn($v) => number_format($v / 1073741824, 1, ',', '.') . ' GB';
    $m = fn($v) => function_exists('ptMoney') ? ptMoney($v) : number_format($v, 0, ',', '.');
    $c = $w['cur']; $o = $w['prev'];
    $lines = ["📊 Báo cáo tuần " . date('d/m', strtotime($w['from'])) . ' – ' . date('d/m/Y', strtotime($w['to'])) . ' (UTC)',
        '• Lưu lượng: ' . $gb($c['traffic']) . ' ' . $pct($c['traffic'], $o['traffic']),
        '• Tiền nạp: ' . $m($c['topup']) . ' ' . $pct($c['topup'], $o['topup']),
        '• Doanh số: ' . $m($c['sales']) . " ({$c['orders']} đơn) " . $pct($c['sales'], $o['sales']),
        "• Khách mới: {$c['signups']} " . $pct($c['signups'], $o['signups']),
        "• Sự cố node: {$c['incidents']}" . ($w['worst'] ? ' — nhiều nhất: ' . implode(', ', array_map(fn($x) => "{$x['name']} ({$x['n']})", $w['worst'])) : ''),
        "• Khách dùng bất thường: {$w['anom']} · Khách có nguy cơ rời (hết hạn ≤ 7 ngày): {$w['churn']}"];
    return implode("\n", $lines);
}
/** Mỗi phút (opsTick): đúng thứ / giờ đã đặt thì gửi một lần mỗi tuần */
function insWeeklyTick(): array {
    $cfg = insWeeklyCfg(); if (!$cfg['on'] || !function_exists('ptAdminTg')) return [];
    if ((int)gmdate('N') !== $cfg['dow'] || (int)gmdate('G') !== $cfg['hour']) return [];
    $wk = gmdate('o-W'); if (setting('weekly_sent', '') === $wk) return [];
    setSetting('weekly_sent', $wk);
    try { ptAdminTg(insWeeklyText(insWeekly())); } catch (\Throwable $e) { error_log('[vpn] weekly ' . $e->getMessage()); return []; }
    return ['weekly:' . $wk];
}

/* ======================= 2.48 · 5. Khách có nguy cơ rời ======================= */
/** Khách còn hạn ≤ $days ngày, chưa bật tự gia hạn: điểm nguy cơ theo số ngày còn lại + lưu lượng 7 ngày giảm so với 7 ngày trước */
function insChurn(int $days = 7): array {
    $days = max(1, min(30, $days)); $pdo = db(); $now = time();
    $s = $pdo->prepare("SELECT a.id, a.email, a.auto_renew, a.plan_id, p.name AS plan, x.id AS uid, x.expired_at FROM pt_accounts a JOIN px_users x ON x.id = a.px_user_id LEFT JOIN pt_plans p ON p.id = a.plan_id
        WHERE a.role <> 'admin' AND x.expired_at IS NOT NULL AND x.expired_at > ? AND x.expired_at <= ? ORDER BY x.expired_at LIMIT 500");
    $s->execute([gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now + $days * 86400)]);
    $rows = $s->fetchAll(); if (!$rows) return ['days' => $days, 'items' => []];
    $in = implode(',', array_map(fn($r) => (int)$r['uid'], $rows));
    $t = $pdo->prepare("SELECT user_id, SUM(CASE WHEN day >= ? THEN u + d ELSE 0 END) AS w1, SUM(CASE WHEN day < ? THEN u + d ELSE 0 END) AS w0 FROM px_stat WHERE day >= ? AND user_id IN ($in) GROUP BY user_id");
    $d7 = gmdate('Y-m-d', $now - 7 * 86400); $t->execute([$d7, $d7, gmdate('Y-m-d', $now - 14 * 86400)]);
    $tr = []; foreach ($t->fetchAll() as $r) $tr[(int)$r['user_id']] = [(int)$r['w1'], (int)$r['w0']];
    $items = [];
    foreach ($rows as $r) {
        if (!empty($r['auto_renew'])) continue;   // đã bật tự gia hạn
        [$w1, $w0] = $tr[(int)$r['uid']] ?? [0, 0];
        $left = max(0, (int)ceil((strtotime($r['expired_at'] . ' UTC') - $now) / 86400));
        $trend = $w0 > 0 ? (int)round(($w1 / $w0 - 1) * 100) : null;
        $score = (int)round(50 * (1 - $left / max(1, $days)) + ($w1 === 0 ? 40 : ($trend !== null && $trend < 0 ? min(40, -$trend * 0.4) : 0)) + 10);
        $last = cache()->get('churn_remind:' . $r['id']);
        $items[] = ['account_id' => (int)$r['id'], 'email' => $r['email'], 'plan' => $r['plan'], 'expired_at' => iso($r['expired_at']), 'days_left' => $left,
            'w1' => $w1, 'w0' => $w0, 'trend' => $trend, 'score' => min(100, $score), 'reminded_at' => is_string($last) ? $last : null];
    }
    usort($items, fn($a, $b) => [$b['score'], $a['days_left']] <=> [$a['score'], $b['days_left']]);
    return ['days' => $days, 'items' => array_slice($items, 0, 200)];
}
/** Gửi nhắc gia hạn (thông báo trong cổng + email + Telegram của khách). Mỗi khách tối đa 1 lần / 3 ngày. */
function insChurnRemind(array $ids, string $title, string $body, string $by, ?array $coupon = null): array {
    $ok = 0; $skip = 0;
    foreach (array_slice(array_unique(array_map('intval', $ids)), 0, 200) as $id) {
        $a = function_exists('ptAcc') ? ptAcc($id) : null;
        if (!$a || ($a['role'] ?? '') === 'admin') { $skip++; continue; }
        if (!cache()->add('churn_rl:' . $id, 1, 3 * 86400)) { $skip++; continue; }
        $b = $body;
        if ($coupon && ($c = insWinbackCoupon($a, (int)($coupon['percent'] ?? 10), (int)($coupon['days'] ?? 7)))) {   // 2.49: mã giảm giá riêng tài khoản, dùng 1 lần
            $b = trim($b . "\n\nMã giảm {$c['percent']}% dành riêng cho bạn: {$c['code']} (dùng trước " . gmdate('d/m/Y', strtotime($c['ends'] . ' UTC')) . ').');
        }
        ptNotify($a, 'renew', $title, $b);
        cache()->put('churn_remind:' . $id, gmdate('c'), 30 * 86400);
        $ok++;
    }
    $GLOBALS['ADMIN_ACTOR'] ??= $by;
    if ($ok) adminLog('pt_account', "gửi nhắc gia hạn cho $ok khách (nguy cơ rời)");
    return ['sent' => $ok, 'skipped' => $skip];
}

/* ======================= 2.48 · 6. Xếp node trong link đăng ký theo chất lượng ======================= */
/** Điểm chất lượng (ms, nhỏ = tốt) từ LatencyWatch 6 giờ gần nhất: độ trễ TB + 20 ms cho mỗi 1% lỗi. null = chưa có số liệu. */
function insQualityScore($metrics): ?int {
    $m = is_array($metrics) ? $metrics : (json_decode((string)$metrics, true) ?: []);
    $since = time() - 6 * 3600; $ok = 0; $fail = 0; $sum = 0;
    foreach ((array)($m['outbounds'] ?? []) as $o) {
        foreach ((array)($o['seamless']['hourly'] ?? []) as $h) {
            if (!is_array($h) || count($h) < 4 || (int)$h[0] < $since - 3600) continue;
            $ok += (int)$h[1]; $fail += (int)$h[2]; $sum += (int)$h[3] * (int)$h[1];
        }
    }
    if ($ok + $fail < 10) return null;
    $avg = $ok ? $sum / $ok : 2000;
    return (int)round($avg + 20 * ($fail * 100 / ($ok + $fail)));
}
function insQualityOn(): bool { return setting('px_sub_quality', '1') === '1'; }

/* ======================= 2.48 · 7. Xuất CSV ======================= */
const INS_CSV = ['customers' => 'customers', 'orders' => 'billing', 'traffic' => 'reports'];
function insCsvRows(string $kind, int $days): array {
    $pdo = db(); $since = gmdate('Y-m-d H:i:s', time() - $days * 86400);
    switch ($kind) {
        case 'customers':
            $h = ['id', 'email', 'trạng thái', 'gói', 'hết hạn (UTC)', 'đã dùng (byte)', 'hạn mức (byte)', 'tự gia hạn', 'ngày tạo (UTC)'];
            $s = $pdo->query('SELECT a.id, a.email, a.status, p.name AS plan, x.expired_at, x.u, x.d, x.transfer_enable, a.auto_renew, a.created_at FROM pt_accounts a LEFT JOIN px_users x ON x.id = a.px_user_id LEFT JOIN pt_plans p ON p.id = a.plan_id WHERE a.role <> \'admin\' ORDER BY a.id');
            $rows = array_map(fn($r) => [$r['id'], $r['email'], $r['status'], $r['plan'], $r['expired_at'], (int)$r['u'] + (int)$r['d'], $r['transfer_enable'], $r['auto_renew'] ? 'có' : 'không', $r['created_at']], $s->fetchAll());
            return [$h, $rows];
        case 'orders':
            $h = ['id', 'mã đơn', 'email', 'gói', 'đã trả', 'giảm giá', 'mã giảm giá', 'thời gian (UTC)'];
            $s = $pdo->prepare('SELECT o.id, o.trade_no, a.email, o.plan_name, o.paid, o.discount, o.coupon, o.created_at FROM pt_orders o LEFT JOIN pt_accounts a ON a.id = o.account_id WHERE o.created_at >= ? ORDER BY o.id');
            $s->execute([$since]);
            return [$h, array_map(fn($r) => array_values($r), $s->fetchAll())];
        default:
            $h = ['ngày (UTC)', 'khách #', 'email', 'node', 'tải lên (byte)', 'tải xuống (byte)'];
            $s = $pdo->prepare('SELECT s.day, s.user_id, a.email, n.name, s.u, s.d FROM px_stat s LEFT JOIN pt_accounts a ON a.px_user_id = s.user_id LEFT JOIN px_nodes n ON n.id = s.node_id WHERE s.day >= ? ORDER BY s.day, s.user_id LIMIT 200000');
            $s->execute([gmdate('Y-m-d', time() - $days * 86400)]);
            return [$h, array_map(fn($r) => array_values($r), $s->fetchAll())];
    }
}
/** CSV UTF-8 có BOM (Excel mở đúng tiếng Việt); chặn công thức (= + - @) chạy khi mở bằng bảng tính */
function insCsv(array $head, array $rows): string {
    $cell = function ($v): string {
        $v = (string)($v ?? '');
        if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v)) $v = "'" . $v;
        return '"' . str_replace('"', '""', $v) . '"';
    };
    $out = "\xEF\xBB\xBF" . implode(',', array_map($cell, $head)) . "\r\n";
    foreach ($rows as $r) $out .= implode(',', array_map($cell, $r)) . "\r\n";
    return $out;
}

/* ======================= 2.48 · 8. BlockWatch: đề xuất đổi cổng khi node nghi bị chặn ======================= */
function insBlockPorts(): array {
    $p = array_values(array_unique(array_filter(array_map('intval', preg_split('/[\s,;]+/', (string)setting('block_ports', '8443,2053,2083,2087,2096,8880')) ?: []), fn($x) => $x >= 1 && $x <= 65535)));
    return $p ?: [8443];
}
/** Cổng dự phòng đầu tiên chưa node nào trên cùng máy (host) dùng */
function insPickPort(array $node): ?int {
    $s = db()->prepare('SELECT server_port, port FROM px_nodes WHERE host = ? AND id <> ?'); $s->execute([(string)$node['host'], (int)$node['id']]);
    $used = [(int)$node['server_port'] => 1];
    foreach ($s->fetchAll() as $r) { $used[(int)$r['server_port']] = 1; if (ctype_digit((string)$r['port'])) $used[(int)$r['port']] = 1; }
    foreach (insBlockPorts() as $p) if (!isset($used[$p])) return $p;
    return null;
}
/** NodeMind báo mục `inbound` lỗi (kết nối vào giảm mạnh) → yêu cầu đổi cổng chờ chủ trang duyệt */
function insBlockSuggest(array $n, string $msg): ?int {
    if (!empty($n['parent_id'])) return null;
    $s = db()->prepare('SELECT id, name, host, port, server_port FROM px_nodes WHERE id = ?'); $s->execute([(int)$n['id']]); $node = $s->fetch();
    // dải cổng (port hopping) / cổng khách khác cổng nghe (chuyển tiếp, CDN) → không tự đề xuất
    if (!$node || (string)$node['port'] !== (string)$node['server_port']) return null;
    $new = insPickPort($node); if (!$new) return null;
    $sum = "Đổi cổng node {$node['name']} {$node['server_port']} → $new — $msg";
    $id = mindApproval('admin_ops_port_switch', 'admin_ops_port_switch', $sum, ['node_id' => (int)$node['id'], 'from' => (int)$node['server_port'], 'port' => $new], "BlockWatch · node {$node['name']}");
    if ($id && function_exists('ptAdminTg')) ptAdminTg("🚧 BlockWatch · node {$node['name']}: $msg\n\nĐề xuất đổi cổng {$node['server_port']} → $new (khách cần cập nhật link đăng ký). Duyệt tại Bảo mật quản trị → Duyệt thao tác (yêu cầu #$id).");
    return $id;
}
function insPortSwitch(int $nodeId, int $from, int $port, string $by): string {
    $s = db()->prepare('SELECT id, name, host, port, server_port FROM px_nodes WHERE id = ?'); $s->execute([$nodeId]); $n = $s->fetch();
    if (!$n) fail('Không còn node này.', 404);
    if ((int)$n['server_port'] !== $from) fail("Cổng node đã đổi ({$n['server_port']}) kể từ khi đề xuất — bỏ qua.");
    if ($port < 1 || $port > 65535) fail('Cổng không hợp lệ.');
    $q = db()->prepare('SELECT COUNT(*) FROM px_nodes WHERE host = ? AND id <> ? AND (server_port = ? OR port = ?)'); $q->execute([$n['host'], $nodeId, $port, (string)$port]);
    if ((int)$q->fetchColumn()) fail("Cổng $port đã có node khác trên cùng máy dùng.");
    if ((string)$n['port'] !== (string)$n['server_port']) fail('Cổng khách kết nối khác cổng nghe (chuyển tiếp / CDN) — hãy đổi tay trong Quản lý node.');
    db()->prepare('UPDATE px_nodes SET server_port = ?, port = ?, updated_at = ? WHERE id = ?')->execute([$port, (string)$port, lnow(), $nodeId]);
    $GLOBALS['ADMIN_ACTOR'] ??= $by;
    adminLog('px_node', "đổi cổng node #$nodeId {$n['name']} $from → $port (BlockWatch)");
    if (function_exists('opsEvent')) opsEvent($nodeId, 'sync', 'warn', "Đổi cổng $from → $port · $by");
    if (function_exists('pxUsersBump')) pxUsersBump();
    return "Đã đổi cổng {$n['name']} $from → $port — khách cập nhật link đăng ký để nhận cổng mới";
}

/* ======================= 2.49 · tiện ích ======================= */
function insCol(string $t, string $c): bool {
    $rq = &rq(); $k = "inscol:$t.$c";
    if (!array_key_exists($k, $rq)) { try { db()->query("SELECT $c FROM $t LIMIT 1"); $rq[$k] = true; } catch (\Throwable $e) { $rq[$k] = false; } }
    return $rq[$k];
}

/* ======================= 2.49 · 9. Chẩn đoán từ xa (RemoteDiag, levals-node ≥ 0.59) ======================= */
const INS_DIAG_KINDS = ['ping' => 'Ping', 'trace' => 'Traceroute', 'dns' => 'Phân giải DNS', 'http' => 'Tải trang HTTP(S)', 'speed' => 'Đo băng thông', 'access' => 'Tra cứu truy cập'];
function insDiagStart(int $nodeId, string $kind, string $target, string $by): array {
    if (!isset(INS_DIAG_KINDS[$kind]) || $kind === 'access') fail('Loại chẩn đoán không hợp lệ.');
    $s = db()->prepare('SELECT id, name, parent_id FROM px_nodes WHERE id = ?'); $s->execute([$nodeId]); $n = $s->fetch();
    if (!$n) fail('Không có node này.', 404);
    if ($n['parent_id']) fail('Node trung chuyển không chạy levals-node — hãy chẩn đoán trên node cha.');
    $target = trim($target);
    if ($kind !== 'speed') {
        if ($kind === 'http') { if (!preg_match('#^(https?://)?[A-Za-z0-9.\-\[\]:]+(/[^\s;]*)?$#', $target) || strlen($target) > 300) fail('URL không hợp lệ.'); }
        elseif (!filter_var($target, FILTER_VALIDATE_IP) && !preg_match('/^(?!-)[A-Za-z0-9-]{1,63}(\.(?!-)[A-Za-z0-9-]{1,63})+$/', $target)) fail('Nhập tên miền hoặc IP (vd google.com, 1.1.1.1).');
    }
    $id = bin2hex(random_bytes(8));
    $cmd = $kind === 'speed' ? "speedtest:$id" : "diag:$id:$kind:" . rtrim(strtr(base64_encode($target), '+/', '-_'), '=');
    guardNodeCmd($nodeId, $cmd);
    cache()->put('diag:' . $id, ['id' => $id, 'node_id' => $nodeId, 'node' => $n['name'], 'kind' => $kind, 'target' => $kind === 'speed' ? '' : $target, 'status' => 'pending', 'at' => gmdate('c'), 'by' => $by], 1800);
    if (function_exists('opsEvent')) opsEvent($nodeId, 'diag', 'info', INS_DIAG_KINDS[$kind] . ($kind === 'speed' ? '' : " → $target") . " · $by");
    return ['id' => $id];
}
/** Tra cứu truy cập của khách trên node (AccessTrail — node phải bật ghi nhật ký) */
function insAccessStart(int $nodeId, string $q, int $hours, string $by): array {
    $s = db()->prepare('SELECT id, name, parent_id' . (insCol('px_nodes', 'access_trail') ? ', access_trail' : '') . ' FROM px_nodes WHERE id = ?'); $s->execute([$nodeId]); $n = $s->fetch();
    if (!$n || $n['parent_id']) fail('Không có node này (hoặc là node trung chuyển).', 404);
    if (empty($n['access_trail'])) fail('Node này chưa bật ghi nhật ký truy cập — bật trong bảng Kiểm tra node trước.');
    $q = trim($q); $uid = 0; $pdo = db();
    if (preg_match('/^#?(\d+)$/', $q, $m)) $uid = (int)$m[1];
    else { $x = $pdo->prepare('SELECT px_user_id FROM pt_accounts WHERE email = ?'); $x->execute([strtolower($q)]); $uid = (int)$x->fetchColumn();
        if (!$uid) { $x = $pdo->prepare('SELECT id FROM px_users WHERE name = ?'); $x->execute([$q]); $uid = (int)$x->fetchColumn(); } }
    if ($uid <= 0) fail('Không tìm thấy khách này.', 404);
    $hours = max(1, min(24, $hours)); $id = bin2hex(random_bytes(8));
    guardNodeCmd($nodeId, "access:$id:$uid:$hours");
    cache()->put('diag:' . $id, ['id' => $id, 'node_id' => $nodeId, 'node' => $n['name'], 'kind' => 'access', 'target' => "#$uid · $hours giờ", 'status' => 'pending', 'at' => gmdate('c'), 'by' => $by], 1800);
    $GLOBALS['ADMIN_ACTOR'] ??= $by;
    adminLog('px_user', "tra cứu truy cập khách #$uid trên node {$n['name']} ($hours giờ)");
    return ['id' => $id];
}
/** Kết quả node gửi trong trạng thái (`diag`) → gắn vào yêu cầu đang chờ */
function insDiagIn(array $node, $list): void {
    if (!is_array($list)) return;
    foreach (array_slice($list, 0, 20) as $r) {
        if (!is_array($r) || !preg_match('/^[A-Za-z0-9_-]{1,32}$/', (string)($r['id'] ?? ''))) continue;
        $k = 'diag:' . $r['id']; $cur = cache()->get($k);
        if (!is_array($cur) || $cur['status'] !== 'pending' || (int)$cur['node_id'] !== (int)$node['id']) continue;
        $out = mb_substr((string)($r['output'] ?? ''), 0, 20000);
        $cur['status'] = !empty($r['ok']) ? 'ok' : 'error'; $cur['done_at'] = gmdate('c');
        if ($cur['kind'] === 'access') $cur['data'] = json_decode($out, true) ?: null; else $cur['output'] = $out;
        cache()->put($k, $cur, 1800);
    }
}
function insDiagGet(string $id): array {
    $v = preg_match('/^[a-f0-9]{16}$/', $id) ? cache()->get('diag:' . $id) : null;
    if (!is_array($v)) fail('Không còn kết quả này (quá 30 phút).', 404);
    return $v;
}

/* ======================= 2.49 · 10. Mã giảm giá giữ chân ======================= */
function insWinbackCoupon(array $acc, int $percent, int $days): ?array {
    if (!insCol('pt_coupons', 'account_id')) return null;
    $percent = max(1, min(90, $percent)); $days = max(1, min(60, $days));
    $code = 'WB-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 7));
    $ends = gmdate('Y-m-d H:i:s', time() + $days * 86400);
    db()->prepare('INSERT INTO pt_coupons (code, name, percent, amount, max_uses, per_user, starts_at, ends_at, uses, show_coupon, account_id, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$code, mb_substr('Giữ chân · ' . $acc['email'], 0, 80), $percent, 0, 1, 1, null, $ends, 0, 1, (int)$acc['id'], lnow(), lnow()]);
    return ['code' => $code, 'percent' => $percent, 'ends' => $ends];
}
/** Mã giữ chân đã phát (90 ngày): ai đã dùng */
function insWinbackList(): array {
    if (!insCol('pt_coupons', 'account_id')) return ['items' => [], 'sent' => 0, 'used' => 0];
    $s = db()->prepare("SELECT c.code, c.percent, c.ends_at, c.uses, c.created_at, a.email FROM pt_coupons c LEFT JOIN pt_accounts a ON a.id = c.account_id WHERE c.account_id IS NOT NULL AND c.created_at >= ? ORDER BY c.id DESC LIMIT 300");
    $s->execute([gmdate('Y-m-d H:i:s', time() - 90 * 86400)]);
    $items = array_map(fn($r) => ['code' => $r['code'], 'email' => $r['email'], 'percent' => (int)$r['percent'], 'ends_at' => iso($r['ends_at']), 'used' => (int)$r['uses'] > 0, 'at' => iso($r['created_at'])], $s->fetchAll());
    return ['items' => $items, 'sent' => count($items), 'used' => count(array_filter($items, fn($x) => $x['used']))];
}

/* ======================= 2.49 · 11. Lịch bảo trì + báo trước cho khách ======================= */
function insMaintAll(): array { return array_values(array_filter(json_decode((string)setting('maint_sched', ''), true) ?: [], 'is_array')); }
function insMaintSave(array $l): void { setSetting('maint_sched', json_encode(array_values($l), JSON_UNESCAPED_UNICODE)); }
function insMaintAdd(int $nodeId, int $start, int $minutes, string $note, int $notifyH, bool $notify, string $by): array {
    $s = db()->prepare('SELECT id, name, parent_id FROM px_nodes WHERE id = ?'); $s->execute([$nodeId]); $n = $s->fetch();
    if (!$n) fail('Không có node này.', 404);
    if ($start < time() - 60) fail('Giờ bắt đầu đã qua.');
    if ($start > time() + 60 * 86400) fail('Chỉ lên lịch trong 60 ngày tới.');
    $minutes = max(5, min(60 * 24 * 7, $minutes)); $notifyH = max(0, min(72, $notifyH));
    $l = insMaintAll();
    if (count(array_filter($l, fn($x) => (int)$x['node_id'] === $nodeId)) >= 5) fail('Mỗi node tối đa 5 lịch bảo trì.');
    $it = ['id' => bin2hex(random_bytes(6)), 'node_id' => $nodeId, 'node' => $n['name'], 'start' => $start, 'until' => $start + $minutes * 60, 'note' => mb_substr(trim($note), 0, 200),
        'notify_h' => $notifyH, 'notify' => $notify, 'notified' => 0, 'started' => false, 'by' => $by, 'at' => time()];
    $l[] = $it; insMaintSave($l);
    if (function_exists('opsEvent')) opsEvent($nodeId, 'maintenance', 'info', 'Lên lịch bảo trì ' . gmdate('H:i d/m', $start) . ' UTC (' . $minutes . ' phút)' . ($it['note'] ? ": {$it['note']}" : '') . " · $by");
    return $it;
}
function insMaintDel(string $id, string $by): void {
    $l = insMaintAll(); $keep = array_values(array_filter($l, fn($x) => $x['id'] !== $id));
    if (count($keep) === count($l)) fail('Không còn lịch này.', 404);
    insMaintSave($keep);
    foreach ($l as $x) if ($x['id'] === $id && function_exists('opsEvent')) opsEvent((int)$x['node_id'], 'maintenance', 'info', 'Huỷ lịch bảo trì ' . gmdate('H:i d/m', (int)$x['start']) . " UTC · $by");
}
/** Khách đã dùng node (hoặc node trung chuyển của nó) trong 7 ngày */
function insMaintAudience(int $nodeId): array {
    $ids = [$nodeId]; $c = db()->prepare('SELECT id FROM px_nodes WHERE parent_id = ?'); $c->execute([$nodeId]); foreach ($c->fetchAll(PDO::FETCH_COLUMN) as $x) $ids[] = (int)$x;
    $s = db()->prepare('SELECT DISTINCT a.* FROM px_stat s JOIN pt_accounts a ON a.px_user_id = s.user_id WHERE s.day >= ? AND s.node_id IN (' . implode(',', $ids) . ") AND a.role <> 'admin' LIMIT 3000");
    $s->execute([gmdate('Y-m-d', time() - 7 * 86400)]);
    return $s->fetchAll();
}
/** Mỗi phút: tới giờ báo → gửi thông báo cho khách; tới giờ bắt đầu → bật bảo trì (tự tắt khi hết giờ) */
function insMaintTick(): array {
    $l = insMaintAll(); if (!$l) return [];
    $now = time(); $done = []; $ch = false;
    foreach ($l as $i => &$x) {
        if (!$x['notified'] && $x['notify'] && $now >= (int)$x['start'] - (int)$x['notify_h'] * 3600) {
            $x['notified'] = 1; $ch = true; $n = 0;
            $when = gmdate('H:i d/m/Y', (int)$x['start']) . ' UTC'; $mins = (int)round(((int)$x['until'] - (int)$x['start']) / 60);
            foreach (insMaintAudience((int)$x['node_id']) as $a) {
                ptNotify($a, 'maintenance', "Bảo trì máy chủ {$x['node']} lúc $when", "Máy chủ {$x['node']} sẽ bảo trì khoảng $mins phút từ $when" . ($x['note'] ? " ({$x['note']})" : '') . '. Trong thời gian này ứng dụng sẽ tự chuyển sang máy chủ khác; nếu không, hãy chọn máy chủ khác trong danh sách.', true, true);
                $n++;
            }
            $x['notified'] = max(1, $n);
            if (function_exists('opsEvent')) opsEvent((int)$x['node_id'], 'maintenance', 'info', "Đã báo trước bảo trì cho $n khách");
            $done[] = 'maint_notify:' . $x['id'];
        }
        if (!$x['started'] && $now >= (int)$x['start']) {
            $x['started'] = true; $ch = true;
            try { opsMaintenance((int)$x['node_id'], true, $x['note'] ?: 'Bảo trì theo lịch', (int)$x['until'], 'lịch bảo trì · ' . $x['by']); } catch (\Throwable $e) { error_log('[vpn] maint ' . $e->getMessage()); }
            $done[] = 'maint_start:' . $x['id'];
        }
        if ($now > (int)$x['until'] + 3600) { unset($l[$i]); $ch = true; }
    }
    unset($x);
    if ($ch) insMaintSave($l);
    return $done;
}

/* ======================= 2.49 · 12. Thông báo đẩy điện thoại cho admin (Web Push, RFC 8291 + VAPID RFC 8292) =======================
 * Không cần app riêng: admin mở trang quản trị trên điện thoại (Chrome / Safari iOS 16.4+ đã "Thêm vào MH chính") → bật thông báo.
 * Mọi tin gửi admin qua Telegram (ptAdminTg) cũng đi kèm thông báo đẩy. Khoá VAPID tự sinh lần đầu, chỉ lưu trên máy chủ. */
const INS_PUSH_HOSTS = '/(^|\.)(fcm\.googleapis\.com|android\.googleapis\.com|updates\.push\.services\.mozilla\.com|push\.services\.mozilla\.com|push\.apple\.com|notify\.windows\.com)$/i';
function insB64u(string $b): string { return rtrim(strtr(base64_encode($b), '+/', '-_'), '='); }
function insB64ud(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4), true); }
/** Khoá công khai P-256 dạng thô (65 byte 0x04‖X‖Y) */
function insEcRaw($key): string { $d = openssl_pkey_get_details($key)['ec']; return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT); }
function insEcFromRaw(string $raw) {
    if (strlen($raw) !== 65 || $raw[0] !== "\x04") return false;
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw;
    return openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
}
function insEcNew() { return openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]); }
/** [khoá riêng, khoá công khai base64url] — sinh 1 lần */
function insVapid(): array {
    $pem = (string)setting('webpush_vapid', '');
    $k = $pem !== '' ? openssl_pkey_get_private($pem) : false;
    if (!$k) { $k = insEcNew(); openssl_pkey_export($k, $pem); setSetting('webpush_vapid', $pem); }
    return [$k, insB64u(insEcRaw($k))];
}
/** Chữ ký DER (ECDSA) → r‖s 64 byte cho JWT ES256 */
function insDerToRaw(string $der): string {
    $o = 2; if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
    $out = '';
    for ($i = 0; $i < 2; $i++) { $len = ord($der[$o + 1]); $v = ltrim(substr($der, $o + 2, $len), "\0"); $out .= str_pad($v, 32, "\0", STR_PAD_LEFT); $o += 2 + $len; }
    return $out;
}
function insVapidJwt(string $endpoint): string {
    [$k] = insVapid(); $p = parse_url($endpoint);
    $in = insB64u(json_encode(['typ' => 'JWT', 'alg' => 'ES256'])) . '.' . insB64u(json_encode(['aud' => 'https://' . $p['host'], 'exp' => time() + 12 * 3600, 'sub' => 'mailto:admin@' . (parse_url(pxPanelUrl(), PHP_URL_HOST) ?: 'localhost.localdomain')]));
    openssl_sign($in, $sig, $k, OPENSSL_ALGO_SHA256);
    return $in . '.' . insB64u(insDerToRaw($sig));
}
/** Mã hoá nội dung aes128gcm cho một thiết bị (RFC 8291) */
function insPushEncrypt(string $payload, string $uaPubRaw, string $auth): string {
    $ua = insEcFromRaw($uaPubRaw); if (!$ua || strlen($auth) !== 16) throw new RuntimeException('Khoá thiết bị không hợp lệ.');
    $as = insEcNew(); $asPub = insEcRaw($as);
    $ecdh = openssl_pkey_derive($ua, $as, 32); if ($ecdh === false) throw new RuntimeException('ECDH lỗi.');
    $ikm = hash_hkdf('sha256', $ecdh, 32, "WebPush: info\0" . $uaPubRaw . $asPub, $auth);
    $salt = random_bytes(16);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}
function insPushSubs(): array { return array_values(array_filter(json_decode((string)setting('webpush_subs', ''), true) ?: [], 'is_array')); }
function insPushSubsSave(array $l): void { setSetting('webpush_subs', json_encode(array_values($l), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)); }
function insPushSubscribe(array $me, array $in): array {
    $ep = (string)($in['endpoint'] ?? ''); $p = parse_url($ep);
    if (!$p || ($p['scheme'] ?? '') !== 'https' || !preg_match(INS_PUSH_HOSTS, (string)($p['host'] ?? '')) || strlen($ep) > 800) fail('Trình duyệt này dùng dịch vụ đẩy chưa hỗ trợ.');
    $pub = insB64ud((string)($in['keys']['p256dh'] ?? '')); $auth = insB64ud((string)($in['keys']['auth'] ?? ''));
    if (!insEcFromRaw($pub) || strlen($auth) !== 16) fail('Khoá đăng ký thông báo không hợp lệ.');
    $l = array_values(array_filter(insPushSubs(), fn($s) => $s['endpoint'] !== $ep));
    $l[] = ['endpoint' => $ep, 'p256dh' => insB64u($pub), 'auth' => insB64u($auth), 'email' => (string)$me['email'], 'staff' => ($me['role'] ?? '') !== 'admin',
        'device' => mb_substr(trim((string)($in['device'] ?? '')), 0, 60) ?: 'Thiết bị', 'url' => preg_match('#^/[A-Za-z0-9/_\-]{0,80}$#', (string)($in['url'] ?? '')) ? (string)$in['url'] : '/', 'at' => time(), 'ok_at' => null, 'fails' => 0];
    if (count(array_filter($l, fn($s) => $s['email'] === $me['email'])) > 10) fail('Mỗi tài khoản tối đa 10 thiết bị.');
    insPushSubsSave(array_slice($l, -60));
    return ['ok' => true];
}
function insPushUnsubscribe(array $me, string $ep): void { insPushSubsSave(array_filter(insPushSubs(), fn($s) => !($s['endpoint'] === $ep && ($s['email'] === $me['email'] || ($me['role'] ?? '') === 'admin')))); }
function insPushMine(array $me): array {
    return array_values(array_map(fn($s) => ['endpoint' => $s['endpoint'], 'device' => $s['device'], 'at' => gmdate('c', (int)$s['at']), 'ok_at' => $s['ok_at'] ? gmdate('c', (int)$s['ok_at']) : null, 'fails' => (int)$s['fails']],
        array_filter(insPushSubs(), fn($s) => $s['email'] === $me['email'])));
}
/** Gửi tới các thiết bị (đồng bộ). Thiết bị trả 404/410 = đã huỷ → xoá; lỗi khác 5 lần liên tiếp → xoá */
function insPushSend(string $title, string $body, bool $staff = false, ?string $onlyEmail = null): int {
    $subs = insPushSubs(); if (!$subs) return 0;
    [, $pubB64] = insVapid(); $sent = 0; $changed = false;
    foreach ($subs as $i => &$s) {
        if ($onlyEmail !== null ? $s['email'] !== $onlyEmail : (!empty($s['staff']) && !$staff)) continue;
        try {
            $msg = json_encode(['title' => mb_substr($title, 0, 120), 'body' => mb_substr($body, 0, 400), 'url' => $s['url'] ?? '/', 'ts' => time()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $bodyEnc = insPushEncrypt($msg, insB64ud($s['p256dh']), insB64ud($s['auth']));
            [$code] = ptHttp($s['endpoint'], 'POST', $bodyEnc, ['Authorization: vapid t=' . insVapidJwt($s['endpoint']) . ', k=' . $pubB64, 'Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream', 'TTL: 86400', 'Urgency: high'], 8);
        } catch (\Throwable $e) { $code = 0; }
        $changed = true;
        if ($code >= 200 && $code < 300) { $s['ok_at'] = time(); $s['fails'] = 0; $sent++; }
        elseif ($code === 404 || $code === 410) unset($subs[$i]);
        elseif (++$s['fails'] >= 5) unset($subs[$i]);
    }
    unset($s);
    if ($changed) insPushSubsSave($subs);
    return $sent;
}
/** Gọi từ ptAdminTg: gửi sau khi trả lời request */
function insPushAdmin(string $text, bool $html = false, bool $staff = false): void {
    if (!setting('webpush_subs', '')) return;
    $t = trim($html ? html_entity_decode(strip_tags($text), ENT_QUOTES) : $text); if ($t === '') return;
    $lines = preg_split('/\R/u', $t, 2);
    $title = mb_substr(trim($lines[0]), 0, 120); $body = trim($lines[1] ?? '');
    deferAfter(function () use ($title, $body, $staff) { try { insPushSend($title, $body ?: $title, $staff); } catch (\Throwable $e) { error_log('[vpn] webpush ' . $e->getMessage()); } });
}
