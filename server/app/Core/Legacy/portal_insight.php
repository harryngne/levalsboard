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
    if (!preg_match('/^(\d{4})-(\d{2})$/D', $ym, $mm) || (int)$mm[2] < 1 || (int)$mm[2] > 12) $ym = gmdate('Y-m');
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
    try {
        $w = insWeekly(); $txt = insWeeklyText($w);
        if (function_exists('auWeeklyAi') && ($ai = auWeeklyAi($w))) $txt .= "\n\n🤖 Nhận định của AI\n" . $ai;   // 2.56
        ptAdminTg($txt);
    } catch (\Throwable $e) { error_log('[vpn] weekly ' . $e->getMessage()); return []; }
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
        if ($kind === 'http') { if (!preg_match('#^(https?://)?[A-Za-z0-9.\-\[\]:]+(/[^\s;]*)?$#D', $target) || strlen($target) > 300) fail('URL không hợp lệ.'); }
        elseif (!filter_var($target, FILTER_VALIDATE_IP) && !preg_match('/^(?!-)[A-Za-z0-9-]{1,63}(\.(?!-)[A-Za-z0-9-]{1,63})+$/D', $target)) fail('Nhập tên miền hoặc IP (vd google.com, 1.1.1.1).');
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
    if (preg_match('/^#?(\d+)$/D', $q, $m)) $uid = (int)$m[1];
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
        if (!is_array($r) || !preg_match('/^[A-Za-z0-9_-]{1,32}$/D', (string)($r['id'] ?? ''))) continue;
        $k = 'diag:' . $r['id']; $cur = cache()->get($k);
        if (!is_array($cur) || $cur['status'] !== 'pending' || (int)$cur['node_id'] !== (int)$node['id']) continue;
        $out = mb_substr((string)($r['output'] ?? ''), 0, 20000);
        $cur['status'] = !empty($r['ok']) ? 'ok' : 'error'; $cur['done_at'] = gmdate('c');
        if ($cur['kind'] === 'access') $cur['data'] = json_decode($out, true) ?: null; else $cur['output'] = $out;
        cache()->put($k, $cur, 1800);
    }
}
function insDiagGet(string $id): array {
    $v = preg_match('/^[a-f0-9]{16}$/D', $id) ? cache()->get('diag:' . $id) : null;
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
        'device' => mb_substr(trim((string)($in['device'] ?? '')), 0, 60) ?: 'Thiết bị', 'url' => preg_match('#^/[A-Za-z0-9/_\-]{0,80}$#D', (string)($in['url'] ?? '')) ? (string)$in['url'] : '/', 'at' => time(), 'ok_at' => null, 'fails' => 0];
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

/* ======================= 2.50 · 13. Mở khoá dịch vụ: báo khi mất / có lại ======================= */
function insUnlockDiff(array $node, array $old, array $new): void {
    if (!$old) return;
    $ok = fn($s) => in_array((string)($s['status'] ?? ''), ['ok', 'originals'], true);
    $lost = []; $back = [];
    foreach (PX_UNLOCK_LABELS as $k => $label) {
        if (!isset($old[$k], $new[$k])) continue;
        $was = $ok($old[$k]); $is = $ok($new[$k]);
        if ($was && !$is) $lost[] = $label; elseif (!$was && $is) $back[] = $label . ($new[$k]['region'] ? " ({$new[$k]['region']})" : '');
    }
    if (!function_exists('opsEvent')) return;
    if ($lost) {
        opsEvent((int)$node['id'], 'unlock', 'warn', 'Mất mở khoá: ' . implode(', ', $lost));
        if (setting('px_pulse_alert', '1') === '1' && function_exists('ptAdminTg') && cache()->add('unl_alert:' . $node['id'] . ':' . md5(implode(',', $lost)), 1, 6 * 3600))
            ptAdminTg("📺 Node {$node['name']} mất mở khoá: " . implode(', ', $lost) . "\nKhách dùng các dịch vụ này qua node sẽ bị chặn — đổi đường ra hoặc IP.");
    }
    if ($back) opsEvent((int)$node['id'], 'unlock', 'info', 'Mở khoá lại: ' . implode(', ', $back));
}

/* ======================= 2.50 · 14. ShareGuard: một khách dùng từ nhiều quốc gia ======================= */
function insShareGeo(array $node, int $uid, string $who, array $ips): void {
    if (!function_exists('pxGeo')) return;
    $run = function () use ($node, $uid, $who, $ips) {
        $cc = [];
        foreach (array_slice($ips, 0, 6) as $ip) { $c = pxGeo($ip); if ($c !== '') $cc[$c] = 1; }
        if (count($cc) < 2) return;
        $list = implode(', ', array_keys($cc));
        cache()->put('share_geo:' . $uid, ['countries' => array_keys($cc), 'at' => time(), 'node' => $node['name']], 86400);
        if (function_exists('opsEvent')) opsEvent((int)$node['id'], 'abuse', 'warn', "Chia sẻ tài khoản · {$who}: đang dùng cùng lúc từ " . count($cc) . " quốc gia ($list)");
        if (function_exists('ptAdminTg') && cache()->add('share_geo_tg:' . $uid, 1, 6 * 3600))
            ptAdminTg("🌍 {$who} đang dùng cùng lúc từ " . count($cc) . " quốc gia ($list) — node {$node['name']}. Nghi chia sẻ / bán lại tài khoản.");
    };
    function_exists('deferAfter') ? deferAfter($run) : $run();
}

/* ======================= 2.50 · 15. Lịch sử cấu hình node (xem khác biệt, khôi phục) ======================= */
const INS_REV_SKIP = ['id', 'metrics', 'last_check_at', 'last_push_at', 'online', 'u', 'd', 'node_ver', 'node_token', 'created_at', 'updated_at', 'maintenance', 'maint_note', 'maint_until', 'machine_id'];
const INS_REV_KEEP = 30;
function insNodeRow(int $id): ?array {
    $s = db()->prepare('SELECT * FROM px_nodes WHERE id = ?'); $s->execute([$id]); $r = $s->fetch(PDO::FETCH_ASSOC);
    if (!$r) return null;
    foreach (INS_REV_SKIP as $k) unset($r[$k]);
    ksort($r);
    return $r;
}
function insRevOn(): bool { return insCol('px_node_revisions', 'node_id'); }
/** Sau khi lưu node: ghi bản cấu hình mới (lần đầu ghi cả bản trước khi sửa); bỏ qua nếu không đổi gì */
function insNodeRevRecord(int $id, ?array $before, string $actor, string $note = ''): void {
    if (!$id || !insRevOn()) return;
    $after = insNodeRow($id); if (!$after) return;
    $pdo = db();
    $last = $pdo->prepare('SELECT data FROM px_node_revisions WHERE node_id = ? ORDER BY id DESC LIMIT 1'); $last->execute([$id]); $lastData = $last->fetchColumn();
    $ins = $pdo->prepare('INSERT INTO px_node_revisions (node_id, data, actor, note, created_at) VALUES (?,?,?,?,?)');
    $enc = fn($r) => json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($lastData === false && $before && $enc($before) !== $enc($after)) $ins->execute([$id, $enc($before), 'trước khi có lịch sử', '', gmdate('Y-m-d H:i:s', time() - 1)]);
    if ($lastData !== false && $lastData === $enc($after)) return;
    $ins->execute([$id, $enc($after), mb_substr($actor, 0, 120), mb_substr($note, 0, 120), lnow()]);
    $ids = $pdo->prepare('SELECT id FROM px_node_revisions WHERE node_id = ? ORDER BY id DESC LIMIT 1000 OFFSET ' . INS_REV_KEEP); $ids->execute([$id]);
    $old = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN));
    if ($old) $pdo->exec('DELETE FROM px_node_revisions WHERE id IN (' . implode(',', $old) . ')');
}
/** Trường đổi giữa 2 bản (đi sâu vào JSON: protocol_settings.tls …) */
function insDiff(array $a, array $b, string $pre = ''): array {
    $out = [];
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $k) {
        $x = $a[$k] ?? null; $y = $b[$k] ?? null;
        if (is_string($x) && ($j = json_decode($x, true)) !== null && is_array($j)) $x = $j;
        if (is_string($y) && ($j = json_decode($y, true)) !== null && is_array($j)) $y = $j;
        $path = $pre === '' ? (string)$k : "$pre.$k";
        if (is_array($x) && is_array($y) && !array_is_list($x) && !array_is_list($y)) { $out = array_merge($out, insDiff($x, $y, $path)); continue; }
        if (json_encode($x) !== json_encode($y)) $out[] = ['field' => $path, 'from' => $x, 'to' => $y];
        if (count($out) >= 60) break;
    }
    return $out;
}
function insNodeRevs(int $nodeId): array {
    if (!insRevOn()) return ['on' => false, 'items' => []];
    $s = db()->prepare('SELECT id, data, actor, note, created_at FROM px_node_revisions WHERE node_id = ? ORDER BY id DESC LIMIT ' . INS_REV_KEEP); $s->execute([$nodeId]);
    $rows = $s->fetchAll(); $cur = insNodeRow($nodeId) ?? [];
    $items = [];
    foreach ($rows as $i => $r) {
        $d = json_decode((string)$r['data'], true) ?: []; $prev = isset($rows[$i + 1]) ? (json_decode((string)$rows[$i + 1]['data'], true) ?: []) : null;
        $items[] = ['id' => (int)$r['id'], 'at' => iso($r['created_at']), 'actor' => $r['actor'], 'note' => $r['note'],
            'changes' => $prev === null ? [] : insDiff($prev, $d), 'first' => $prev === null, 'is_current' => json_encode($d) === json_encode($cur)];
    }
    return ['on' => true, 'items' => $items];
}
/** So bản cũ với cấu hình hiện tại (xem trước khi khôi phục) */
function insNodeRevPreview(int $revId): array {
    $s = db()->prepare('SELECT node_id, data FROM px_node_revisions WHERE id = ?'); $s->execute([$revId]); $r = $s->fetch();
    if (!$r) fail('Không còn bản này.', 404);
    return ['node_id' => (int)$r['node_id'], 'changes' => insDiff(insNodeRow((int)$r['node_id']) ?? [], json_decode((string)$r['data'], true) ?: [])];
}
function insNodeRevRestore(int $revId, string $actor): array {
    $s = db()->prepare('SELECT node_id, data, created_at FROM px_node_revisions WHERE id = ?'); $s->execute([$revId]); $r = $s->fetch();
    if (!$r) fail('Không còn bản này.', 404);
    $nid = (int)$r['node_id']; $cur = insNodeRow($nid); if (!$cur) fail('Node đã bị xoá.', 404);
    $data = json_decode((string)$r['data'], true) ?: [];
    $cols = array_values(array_filter(array_keys($data), fn($k) => array_key_exists($k, $cur) && preg_match('/^[a-z_][a-z0-9_]*$/D', $k) && !in_array($k, INS_REV_SKIP, true)));
    if (!$cols) fail('Bản này không có gì để khôi phục.');
    if (!empty($data['parent_id']) && !insNodeRow((int)$data['parent_id'])) fail('Node cha của bản này đã bị xoá — không khôi phục được.');
    $sql = 'UPDATE px_nodes SET ' . implode(', ', array_map(fn($c) => "$c = ?", $cols)) . ', updated_at = ? WHERE id = ?';
    db()->prepare($sql)->execute([...array_map(fn($c) => $data[$c], $cols), lnow(), $nid]);
    if (empty($data['parent_id']) && isset($data['type'], $data['server_port'])) db()->prepare('UPDATE px_nodes SET type = ?, server_port = ? WHERE parent_id = ?')->execute([$data['type'], $data['server_port'], $nid]);
    try { \App\Services\NodeSyncService::notifyConfigUpdated($nid); } catch (\Throwable $e) {}
    $GLOBALS['ADMIN_ACTOR'] ??= $actor;
    adminLog('px_node', "khôi phục cấu hình node #$nid về bản lúc " . iso($r['created_at']));
    if (function_exists('opsEvent')) opsEvent($nid, 'sync', 'info', 'Khôi phục cấu hình về bản lúc ' . gmdate('H:i d/m', strtotime($r['created_at'] . ' UTC')) . " UTC · $actor");
    insNodeRevRecord($nid, $cur, $actor, 'khôi phục bản #' . $revId);
    return ['ok' => true, 'node_id' => $nid, 'changed' => count(insDiff($cur, $data))];
}

/* ======================= 2.50 · 16. Trang trạng thái: bảo trì, sự cố 7 ngày, mở khoá ======================= */
function insStatusExtra(array $all): array {
    $byId = array_column($all, null, 'id'); $vis = [];
    foreach ($all as $n) { if (!$n['show']) continue; $root = $n['parent_id'] ? (int)$n['parent_id'] : (int)$n['id']; $vis[$root][] = $n['name']; }
    $label = fn($rid) => implode(' · ', array_slice($vis[$rid] ?? [], 0, 3));
    $maint = [];
    foreach (insMaintAll() as $m) {
        if (!isset($vis[(int)$m['node_id']]) || (int)$m['until'] < time()) continue;
        $maint[] = ['nodes' => $label((int)$m['node_id']), 'start' => gmdate('c', (int)$m['start']), 'until' => gmdate('c', (int)$m['until']), 'note' => (string)$m['note'], 'now' => (int)$m['start'] <= time()];
    }
    $mset = function_exists('opsMaintSet') ? opsMaintSet() : [];
    foreach ($mset as $rid => $_) {
        if (!isset($vis[$rid]) || array_filter($maint, fn($m) => $m['now'] && $m['nodes'] === $label($rid))) continue;
        $r = $byId[$rid] ?? []; $maint[] = ['nodes' => $label($rid), 'start' => null, 'until' => !empty($r['maint_until']) ? iso($r['maint_until']) : null, 'note' => (string)($r['maint_note'] ?? ''), 'now' => true];
    }
    usort($maint, fn($a, $b) => [!$a['now'], $a['start']] <=> [!$b['now'], $b['start']]);
    // Sự cố 7 ngày: cặp "mất kết nối" → "hoạt động lại"
    $inc = [];
    if ($vis) {
        $s = db()->prepare("SELECT node_id, kind, created_at FROM px_node_events WHERE kind IN ('offline', 'online') AND created_at >= ? AND node_id IN (" . implode(',', array_map('intval', array_keys($vis))) . ') ORDER BY id ASC LIMIT 2000');
        $s->execute([gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
        $open = [];
        foreach ($s->fetchAll() as $e) {
            $nid = (int)$e['node_id']; $t = strtotime($e['created_at'] . ' UTC');
            if ($e['kind'] === 'offline') $open[$nid] ??= $t;
            elseif (isset($open[$nid])) { $inc[] = ['nodes' => $label($nid), 'start' => gmdate('c', $open[$nid]), 'end' => gmdate('c', $t), 'minutes' => max(1, (int)round(($t - $open[$nid]) / 60))]; unset($open[$nid]); }
        }
        foreach ($open as $nid => $t) $inc[] = ['nodes' => $label($nid), 'start' => gmdate('c', $t), 'end' => null, 'minutes' => max(1, (int)round((time() - $t) / 60))];
        usort($inc, fn($a, $b) => strcmp($b['start'], $a['start']));
    }
    return ['maint' => array_slice($maint, 0, 20), 'incidents' => array_slice($inc, 0, 30)];
}
/** Dịch vụ mở khoá được của node (để khách chọn node xem Netflix / ChatGPT…) */
function insStatusUnlock(array $root): array {
    $sv = is_array($root['metrics'] ?? null) ? ($root['metrics']['unlock']['services'] ?? []) : [];
    $o = [];
    foreach (PX_UNLOCK_LABELS as $k => $l) if (in_array((string)($sv[$k]['status'] ?? ''), ['ok', 'originals'], true)) $o[] = $l;
    return $o;
}

/* ======================= 2.50 · 17. Khách tự kiểm tra kết nối ======================= */
function insSelfCheck(array $a): array {
    $checks = []; $add = function (string $k, string $lv, string $t, string $hint = '') use (&$checks) { $checks[] = ['key' => $k, 'level' => $lv, 'title' => $t, 'hint' => $hint]; };
    $s = db()->prepare('SELECT * FROM px_users WHERE id = ?'); $s->execute([(int)($a['px_user_id'] ?? 0)]); $u = $s->fetch();
    if (($a['status'] ?? 'active') !== 'active' || !empty($a['susp_since'])) $add('account', 'error', 'Tài khoản đang bị tạm ngưng', 'Xem lý do trong Thông báo hoặc liên hệ hỗ trợ.');
    if (!$u || empty($a['plan_id'])) { $add('plan', 'error', 'Bạn chưa có gói dịch vụ', 'Mua gói (hoặc nhận dùng thử) để bắt đầu dùng.'); return ['checks' => $checks, 'nodes' => [], 'ip' => clientIp()]; }
    if (!(int)$u['enabled']) $add('enabled', 'error', 'Gói đang bị tắt', 'Liên hệ hỗ trợ để được mở lại.');
    if ($u['expired_at'] && strtotime($u['expired_at'] . ' UTC') < time()) $add('expired', 'error', 'Gói đã hết hạn', 'Gia hạn gói để dùng tiếp.');
    elseif ($u['expired_at'] && strtotime($u['expired_at'] . ' UTC') < time() + 3 * 86400) $add('expiring', 'warn', 'Gói sắp hết hạn', 'Gia hạn sớm để không bị gián đoạn.');
    $used = (int)$u['u'] + (int)$u['d']; $tot = (int)$u['transfer_enable'];
    if ($tot > 0 && $used >= $tot) $add('traffic', 'error', 'Đã dùng hết lưu lượng', 'Mua thêm lưu lượng hoặc chờ kỳ đặt lại.');
    elseif ($tot > 0 && $used >= $tot * 0.9) $add('traffic', 'warn', 'Sắp hết lưu lượng (' . round($used / $tot * 100) . '%)', 'Có thể mua thêm lưu lượng.');
    $dl = (int)$u['device_limit'];
    if ($dl > 0) {
        $ips = [];
        $al = db()->prepare('SELECT ips FROM px_alive WHERE user_id = ? AND at > ?'); $al->execute([(int)$u['id'], gmdate('Y-m-d H:i:s', time() - 600)]);
        foreach ($al->fetchAll(PDO::FETCH_COLUMN) as $j) foreach ((array)json_decode((string)$j, true) as $ip) $ips[(string)$ip] = 1;
        if (count($ips) >= $dl) $add('devices', 'warn', "Đang dùng đủ $dl thiết bị cho phép", 'Thiết bị mới sẽ không kết nối được — tắt VPN trên máy không dùng.');
    }
    $nodes = []; $iv = pxIntervals(); $win = max(300, 3 * $iv['pull_interval']);
    $byId = array_column(pxNodes(), null, 'id'); $mset = function_exists('opsMaintSet') ? opsMaintSet() : [];
    foreach (pxUserServers($u) as $n) {
        $rid = (int)($n['parent_id'] ?: $n['id']); $root = $byId[$rid] ?? $n;
        $online = !empty($root['last_check_at']) && strtotime($root['last_check_at'] . ' UTC') > time() - $win;
        $host = (string)$n['host']; $port = (int)$n['port'];
        $nodes[] = ['name' => $n['name'], 'country' => strtoupper((string)($n['country'] ?? '')), 'state' => isset($mset[$rid]) ? 'maintenance' : ($online ? 'online' : 'offline'),
            'probe' => preg_match('/^[A-Za-z0-9.\-:\[\]]+$/D', $host) && $port > 0 ? 'https://' . (str_contains($host, ':') && !str_starts_with($host, '[') ? "[$host]" : $host) . ":$port/generate_204" : null];
        if (count($nodes) >= 30) break;
    }
    if (!$nodes) $add('nodes', 'error', 'Gói của bạn chưa có máy chủ nào', 'Liên hệ hỗ trợ.');
    elseif (!array_filter($nodes, fn($x) => $x['state'] === 'online')) $add('nodes', 'error', 'Mọi máy chủ của bạn đang gián đoạn', 'Lỗi phía nhà cung cấp — xem trang Trạng thái, thường tự khắc phục sớm.');
    elseif ($down = array_filter($nodes, fn($x) => $x['state'] !== 'online')) $add('nodes', 'warn', count($down) . ' máy chủ đang gián đoạn / bảo trì', 'Chọn máy chủ khác trong ứng dụng.');
    if (!$checks) $add('ok', 'ok', 'Tài khoản và máy chủ đều bình thường', 'Nếu vẫn không vào được: cập nhật link đăng ký trong ứng dụng, rồi thử máy chủ khác.');
    return ['checks' => $checks, 'nodes' => $nodes, 'ip' => clientIp()];
}

/* ======================= 2.50 · 18. Dùng thử tự động (chống lạm dụng theo email / mạng / thiết bị) ======================= */
function insTrialCfg(): array {
    $plan = function_exists('ptPlan') ? ptPlan((int)ptCfg('pt_trial_plan')) : null;
    return ['on' => ptCfg('pt_trial_on') === '1' && $plan, 'plan' => $plan, 'hours' => max(1, min(720, (int)ptCfg('pt_trial_hours'))), 'gb' => max(0.1, min(1000, (float)ptCfg('pt_trial_gb'))), 'ip_max' => max(1, min(20, (int)ptCfg('pt_trial_ip_max')))];
}
function insTrialEmail(string $e): string {
    $e = strtolower(trim($e)); if (!str_contains($e, '@')) return $e;
    [$l, $d] = explode('@', $e, 2); $l = explode('+', $l, 2)[0];
    if (in_array($d, ['gmail.com', 'googlemail.com'], true)) { $l = str_replace('.', '', $l); $d = 'gmail.com'; }
    return "$l@$d";
}
function insTrialNet(string $ip): string {
    $b = @inet_pton($ip); if ($b === false) return $ip;
    return strlen($b) === 4 ? bin2hex(substr($b, 0, 3)) : bin2hex(substr($b, 0, 6));
}
/** null = được nhận; còn lại = lý do không được */
function insTrialBlock(array $a, string $device = ''): ?string {
    $c = insTrialCfg(); if (!$c['on'] || !insCol('pt_trials', 'account_id')) return 'Hiện không có chương trình dùng thử.';
    if (!empty($a['plan_id'])) return 'Tài khoản đã có gói.';
    $pdo = db();
    $q = $pdo->prepare('SELECT COUNT(*) FROM pt_orders WHERE account_id = ?'); $q->execute([$a['id']]); if ((int)$q->fetchColumn()) return 'Dùng thử chỉ dành cho khách mới.';
    $q = $pdo->prepare('SELECT COUNT(*) FROM pt_trials WHERE account_id = ? OR email_norm = ?'); $q->execute([$a['id'], insTrialEmail((string)$a['email'])]); if ((int)$q->fetchColumn()) return 'Bạn đã dùng thử rồi.';
    $q = $pdo->prepare('SELECT COUNT(*) FROM pt_trials WHERE ip_net = ? AND created_at >= ?'); $q->execute([insTrialNet(clientIp()), gmdate('Y-m-d H:i:s', time() - 30 * 86400)]);
    if ((int)$q->fetchColumn() >= $c['ip_max']) return 'Mạng của bạn đã nhận dùng thử gần đây.';
    if ($device !== '') { $q = $pdo->prepare('SELECT COUNT(*) FROM pt_trials WHERE device = ?'); $q->execute([$device]); if ((int)$q->fetchColumn()) return 'Thiết bị này đã nhận dùng thử.'; }
    return null;
}
function insTrialDevice(string $raw): string {
    return preg_match('/^[A-Za-z0-9-]{16,64}$/D', $raw) ? hash('sha256', $raw . '|' . substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)) : '';
}
function insTrialInfo(array $a): array {
    $c = insTrialCfg(); if (!$c['on']) return ['on' => false];
    $why = insTrialBlock($a);
    return ['on' => true, 'eligible' => $why === null, 'reason' => $why, 'hours' => $c['hours'], 'gb' => $c['gb'], 'plan' => $c['plan']['name']];
}
function insTrialClaim(array $a, string $deviceRaw): array {
    $dev = insTrialDevice($deviceRaw);
    if ($dev === '') fail('Thiếu mã thiết bị — tải lại trang rồi thử lại.');
    if (($why = insTrialBlock($a, $dev)) !== null) fail($why);
    if (function_exists('auRiskTrialBlock') && ($why = auRiskTrialBlock($a)) !== null) fail($why);   // 2.54: điểm rủi ro cao
    if (!cache()->add('trial_lock:' . $a['id'], 1, 30)) fail('Đang xử lý, thử lại sau.');
    $c = insTrialCfg(); $plan = $c['plan']; $pdo = db();
    $u = ptPxEnsure($a); $now = lnow(); $exp = gmdate('Y-m-d H:i:s', time() + $c['hours'] * 3600);
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO pt_trials (account_id, email_norm, ip, ip_net, device, plan_id, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$a['id'], insTrialEmail((string)$a['email']), clientIp(), insTrialNet(clientIp()), $dev, $plan['id'], $now]);
        if (function_exists('pxResetLog')) pxResetLog((int)$u['id'], 'purchase', 'nhận dùng thử');
        $pdo->prepare('UPDATE px_users SET group_id = ?, transfer_enable = ?, u = 0, d = 0, expired_at = ?, speed_limit = ?, device_limit = ?, tcp_limit = ?, reset_day = 0, reset_month = 0, addon = 0, enabled = 1, updated_at = ? WHERE id = ?')
            ->execute([$plan['group_id'], (int)round($c['gb'] * 1073741824), $exp, $plan['speed_limit'], max(1, min(2, (int)$plan['device_limit'] ?: 2)), (int)($plan['tcp_limit'] ?? 0), $now, $u['id']]);
        $pdo->prepare('UPDATE pt_accounts SET plan_id = ?, last_period = ?, period_start = ? WHERE id = ?')->execute([$plan['id'], 'trial', $now, $a['id']]);
        $pdo->commit();
    } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if (function_exists('pxUsersBump')) pxUsersBump();
    ptNotify(ptAcc((int)$a['id']), 'order', 'Đã kích hoạt dùng thử', "Bạn được dùng thử {$plan['name']} trong {$c['hours']} giờ ({$c['gb']} GB). Mở Trang chủ để lấy link đăng ký.", false, true);
    if (function_exists('ptAdminTg')) ptAdminTg("🎁 {$a['email']} nhận dùng thử {$plan['name']} ({$c['hours']} giờ, {$c['gb']} GB)", false, true);
    return ['ok' => true, 'expired_at' => gmdate('c', strtotime($exp . ' UTC')), 'hours' => $c['hours'], 'gb' => $c['gb']];
}
/** Admin: số liệu dùng thử 30 ngày (bao nhiêu người mua sau khi thử) */
function insTrialStats(): array {
    if (!insCol('pt_trials', 'account_id')) return ['claimed' => 0, 'converted' => 0];
    $since = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    $q = db()->prepare('SELECT COUNT(*), COUNT(DISTINCT CASE WHEN EXISTS (SELECT 1 FROM pt_orders o WHERE o.account_id = t.account_id AND o.created_at >= t.created_at) THEN t.account_id END) FROM pt_trials t WHERE t.created_at >= ?');
    $q->execute([$since]); [$c, $v] = $q->fetch(PDO::FETCH_NUM);
    return ['claimed' => (int)$c, 'converted' => (int)$v];
}

/* ======================= 2.51 · 19. levals-node 0.61: mở khoá dự phòng, giờ cao điểm, ConfigGuard, IPRep ======================= */
/** Gọi khi nhận trạng thái node: giữ số liệu + báo sự kiện khi đổi */
function insNodeV061(array $n, array $metrics, array &$m): void {
    $prev = is_array($n['metrics'] ?? null) ? $n['metrics'] : [];
    $nid = (int)$n['id']; $name = (string)$n['name'];
    $ev = fn($kind, $lv, $msg) => function_exists('opsEvent') ? opsEvent($nid, $kind, $lv, $msg) : null;
    $tg = function (string $key, string $msg) { if (function_exists('ptAdminTg') && cache()->add($key, 1, 6 * 3600)) ptAdminTg($msg); };
    // Mở khoá dự phòng
    $fo = [];
    foreach (array_slice((array)($metrics['unlock_failover'] ?? []), 0, 10) as $x) if (is_array($x) && preg_match('/^[a-z]{2,12}$/D', (string)($x['service'] ?? '')))
        $fo[(string)$x['service']] = ['tag' => mb_substr((string)($x['tag'] ?? ''), 0, 64), 'since' => (int)($x['since'] ?? 0)];
    $pfo = (array)($prev['unlock_failover'] ?? []);
    $lbl = fn($s) => PX_UNLOCK_LABELS[$s] ?? $s;
    foreach ($fo as $s => $x) if (($pfo[$s]['tag'] ?? null) !== $x['tag']) $ev('unlock', 'info', "Mở khoá dự phòng: {$lbl($s)} chuyển sang đường ra {$x['tag']}");
    foreach ($pfo as $s => $x) if (!isset($fo[$s])) $ev('unlock', 'info', "Mở khoá dự phòng: {$lbl($s)} quay về đường ra gốc");
    if ($fo) $m['unlock_failover'] = $fo;
    // Giờ cao điểm
    if (is_array($p = $metrics['peak'] ?? null)) $m['peak'] = ['peak' => !empty($p['peak']), 'capped' => max(0, (int)($p['capped'] ?? 0)), 'cap_mbps' => (int)($p['cap_mbps'] ?? 0)];
    // ConfigGuard
    $cg = is_array($metrics['config_guard'] ?? null) ? ['error' => mb_substr((string)($metrics['config_guard']['error'] ?? ''), 0, 300), 'at' => (int)($metrics['config_guard']['at'] ?? 0)] : null;
    if ($cg) {
        $m['config_guard'] = $cg;
        if (empty($prev['config_guard']) || ($prev['config_guard']['at'] ?? 0) !== $cg['at']) {
            $ev('config', 'error', 'Cấu hình mới làm node lỗi — đã tự quay về bản ổn định: ' . $cg['error']);
            $tg("cfgguard:$nid:{$cg['at']}", "⚠️ Node {$name}: cấu hình mới không chạy được, node đã tự quay về bản ổn định trước đó.\nLỗi: {$cg['error']}\nSửa lại cấu hình node (hoặc khôi phục trong Lịch sử cấu hình).");
        }
    } elseif (!empty($prev['config_guard'])) $ev('config', 'info', 'Cấu hình mới đã chạy được — hết dùng bản dự phòng');
    // IPRep
    if (is_array($r = $metrics['ip_rep'] ?? null) && filter_var($r['ip'] ?? '', FILTER_VALIDATE_IP)) {
        $listed = array_values(array_map(fn($x) => mb_substr((string)($x['name'] ?? $x['zone'] ?? ''), 0, 40), array_filter((array)($r['listed'] ?? []), 'is_array')));
        $m['ip_rep'] = ['ip' => $r['ip'], 'at' => (int)($r['at'] ?? 0), 'checked' => (int)($r['checked'] ?? 0), 'listed' => array_slice($listed, 0, 10)];
        $was = (array)($prev['ip_rep']['listed'] ?? []);
        if ($listed && array_diff($listed, $was)) {
            $ev('iprep', 'warn', "IP {$r['ip']} nằm trong danh sách đen: " . implode(', ', $listed));
            $tg("iprep:$nid:" . md5(implode(',', $listed)), "🚫 IP của node {$name} ({$r['ip']}) nằm trong danh sách đen: " . implode(', ', $listed) . "\nKhách có thể bị chặn web / hỏi captcha nhiều. Cân nhắc đổi IP hoặc gửi yêu cầu gỡ.");
        } elseif (!$listed && $was) $ev('iprep', 'info', "IP {$r['ip']} đã ra khỏi danh sách đen");
    } elseif (is_array($prev['ip_rep'] ?? null)) $m['ip_rep'] = $prev['ip_rep'];
}

/* ======================= 2.51 · 20. Giới thiệu bạn bè: cả hai được tặng ngày / GB khi bạn mua gói đầu ======================= */
function insRefCfg(): array {
    return ['on' => ptCfg('pt_ref_on') === '1' && insCol('pt_ref_rewards', 'account_id'), 'days' => max(0, min(90, (int)ptCfg('pt_ref_days'))), 'gb' => max(0, min(1000, (float)ptCfg('pt_ref_gb')))];
}
/** Cộng ngày / GB vào gói đang dùng. false = chưa có gói (để dành tới lần mua sau) */
function insGrant(array $a, int $days, float $gb): bool {
    $s = db()->prepare('SELECT * FROM px_users WHERE id = ?'); $s->execute([(int)($a['px_user_id'] ?? 0)]); $u = $s->fetch();
    if (!$u || empty($a['plan_id'])) return false;
    $exp = $u['expired_at'] ? strtotime($u['expired_at'] . ' UTC') : null;
    if ($exp !== null && $exp < time()) return false;
    $add = (int)round($gb * 1073741824);
    $newExp = $exp !== null && $days > 0 ? gmdate('Y-m-d H:i:s', $exp + $days * 86400) : $u['expired_at'];
    db()->prepare('UPDATE px_users SET expired_at = ?, transfer_enable = transfer_enable + ?, addon = COALESCE(addon, 0) + ?, updated_at = ? WHERE id = ?')->execute([$newExp, $add, $add, lnow(), $u['id']]);
    if (function_exists('pxUsersBump')) pxUsersBump();
    return true;
}
function insRefLabel(int $days, float $gb): string {
    return implode(' + ', array_filter([$days ? "$days ngày" : '', $gb > 0 ? rtrim(rtrim(number_format($gb, 2, '.', ''), '0'), '.') . ' GB' : '']));
}
/** Áp các phần thưởng đang chờ của tài khoản (khi đã có gói) */
function insRefApplyPending(int $accId): int {
    if (!insCol('pt_ref_rewards', 'account_id')) return 0;
    $a = ptAcc($accId); if (!$a) return 0;
    $s = db()->prepare('SELECT * FROM pt_ref_rewards WHERE account_id = ? AND applied = 0 ORDER BY id'); $s->execute([$accId]); $n = 0;
    foreach ($s->fetchAll() as $r) {
        if (!insGrant($a, (int)$r['days'], (float)$r['gb'])) break;
        db()->prepare('UPDATE pt_ref_rewards SET applied = 1, applied_at = ? WHERE id = ?')->execute([lnow(), $r['id']]); $n++;
        ptNotify($a, 'invite', 'Đã cộng thưởng giới thiệu: ' . insRefLabel((int)$r['days'], (float)$r['gb']), $r['role'] === 'inviter' ? 'Cảm ơn bạn đã giới thiệu bạn bè!' : 'Quà chào mừng vì bạn đến qua lời giới thiệu.', false, true);
    }
    return $n;
}
/** Sau khi đơn thanh toán xong: đơn trả tiền ĐẦU TIÊN của khách được giới thiệu → thưởng cả hai. Luôn áp phần thưởng chờ của người mua. */
function insRefAfterBuy(int $accId, int $orderId, int $paid): void {
    try {
        $c = insRefCfg();
        if ($c['on'] && ($c['days'] || $c['gb']) && $paid > 0) {
            $a = ptAcc($accId);
            if ($a && !empty($a['invited_by']) && (int)$a['invited_by'] !== $accId) {
                $q = db()->prepare('SELECT COUNT(*) FROM pt_orders WHERE account_id = ? AND paid > 0'); $q->execute([$accId]);
                $dup = db()->prepare("SELECT COUNT(*) FROM pt_ref_rewards WHERE from_id = ? AND role = 'invitee'"); $dup->execute([$accId]);
                if ((int)$q->fetchColumn() === 1 && !(int)$dup->fetchColumn()) {
                    $ins = db()->prepare('INSERT INTO pt_ref_rewards (account_id, from_id, role, order_id, days, gb, applied, created_at) VALUES (?,?,?,?,?,?,0,?)');
                    $ins->execute([(int)$a['invited_by'], $accId, 'inviter', $orderId, $c['days'], $c['gb'], lnow()]);
                    $ins->execute([$accId, $accId, 'invitee', $orderId, $c['days'], $c['gb'], lnow()]);
                    insRefApplyPending((int)$a['invited_by']);
                }
            }
        }
        insRefApplyPending($accId);
    } catch (\Throwable $e) { error_log('[vpn] ref ' . $e->getMessage()); }
}
function insRefMask(string $e): string { [$l, $d] = array_pad(explode('@', $e, 2), 2, ''); return mb_substr($l, 0, 2) . '•••@' . $d; }
/** Cho trang Mời bạn bè: phần thưởng của tôi + bảng xếp hạng tháng */
function insRefInfo(array $a): array {
    $c = insRefCfg(); if (!$c['on']) return ['on' => false];
    $s = db()->prepare("SELECT COUNT(*), COALESCE(SUM(days),0), COALESCE(SUM(gb),0), COALESCE(SUM(CASE WHEN applied = 0 THEN 1 ELSE 0 END),0) FROM pt_ref_rewards WHERE account_id = ? AND role = 'inviter'"); $s->execute([$a['id']]);
    [$n, $d, $g, $pend] = $s->fetch(PDO::FETCH_NUM);
    $month = gmdate('Y-m-01 00:00:00');
    $top = db()->prepare("SELECT r.account_id, a.email, COUNT(*) n FROM pt_ref_rewards r JOIN pt_accounts a ON a.id = r.account_id WHERE r.role = 'inviter' AND r.created_at >= ? GROUP BY r.account_id, a.email ORDER BY n DESC, MIN(r.id) LIMIT 10");
    $top->execute([$month]);
    $board = array_map(fn($r, $i) => ['rank' => $i + 1, 'name' => insRefMask((string)$r['email']), 'count' => (int)$r['n'], 'me' => (int)$r['account_id'] === (int)$a['id']], $rows = $top->fetchAll(), array_keys($rows));
    return ['on' => true, 'days' => $c['days'], 'gb' => $c['gb'], 'mine' => ['count' => (int)$n, 'days' => (int)$d, 'gb' => round((float)$g, 2), 'pending' => (int)$pend], 'board' => $board];
}

/* ======================= 2.51 · 21. Telegram bot: nhắc hết hạn / lưu lượng kèm nút gia hạn ngay ======================= */
function insTgOn(): bool { return ptCfg('pt_tg_token') !== '' && ptCfg('pt_tg_renew') !== '0'; }
/** Gửi nhắc kèm nút (thay cho tin nhắn thường của ptNotify) */
function insTgRemind(array $a, string $title, string $body): void {
    if (empty($a['tg_id'])) return;
    $kb = [[['text' => '🔄 Gia hạn ngay', 'callback_data' => 'rn']], [['text' => '🌐 Mở trang khách', 'url' => ptUrl('plans')]]];
    if (!insTgOn() || empty($a['plan_id']) || !in_array((string)($a['last_period'] ?? ''), array_keys(PT_PERIODS), true) || $a['last_period'] === 'onetime') $kb = [$kb[1]];
    ptTgQueue('sendMessage', ['chat_id' => $a['tg_id'], 'text' => $title . ($body !== '' ? "\n\n" . $body : ''), 'disable_web_page_preview' => true, 'reply_markup' => ['inline_keyboard' => $kb]]);
}
/** Lời mời gia hạn: [nội dung, bàn phím] */
function insTgRenewOffer(array $a): array {
    if (empty($a['plan_id']) || !($plan = ptPlan((int)$a['plan_id']))) return ['Bạn chưa có gói để gia hạn.', [[['text' => '🛒 Xem các gói', 'url' => ptUrl('plans')]]]];
    $period = (string)($a['last_period'] ?? '');
    if (!isset(PT_PERIODS[$period]) || $period === 'onetime' || $period === 'trial') return ['Gói của bạn không gia hạn tự động được — chọn gói trên trang khách.', [[['text' => '🛒 Chọn gói', 'url' => ptUrl('plans')]]]];
    try { $q = ptQuote($a, $plan, $period); } catch (\Throwable $e) { return ['Gói này hiện không gia hạn được — mở trang khách để chọn gói.', [[['text' => '🛒 Chọn gói', 'url' => ptUrl('plans')]]]]; }
    $txt = "🔄 Gia hạn {$plan['name']} (" . $period . ")\nGiá: " . ptMoney((int)$q['pay']) . "\nSố dư: " . ptMoney((int)$a['balance']);
    if ($q['short'] > 0) return [$txt . "\n\nSố dư chưa đủ — nạp thêm " . ptMoney((int)$q['short']) . '.', [[['text' => '💳 Nạp tiền', 'url' => ptUrl('wallet')]]]];
    $nonce = bin2hex(random_bytes(6));
    cache()->put('tgrn:' . $nonce, ['acc' => (int)$a['id'], 'plan' => (int)$plan['id'], 'period' => $period, 'pay' => (int)$q['pay']], 600);
    return [$txt . "\n\nTrừ vào số dư — bấm Xác nhận để gia hạn.", [[['text' => '✅ Xác nhận gia hạn', 'callback_data' => 'rnok:' . $nonce], ['text' => 'Huỷ', 'callback_data' => 'rnx']]]];
}
/** Xử lý bấm nút (callback_query) */
function insTgCallback(array $cq): void {
    $chat = (string)($cq['message']['chat']['id'] ?? ''); $mid = (int)($cq['message']['message_id'] ?? 0); $data = (string)($cq['data'] ?? '');
    ptTgApi('answerCallbackQuery', ['callback_query_id' => (string)($cq['id'] ?? '')]);
    if ($chat === '' || ($cq['message']['chat']['type'] ?? '') !== 'private') return;
    $f = db()->prepare('SELECT * FROM pt_accounts WHERE tg_id = ?'); $f->execute([$chat]); $a = $f->fetch();
    $edit = fn(string $t, array $kb = []) => ptTgApi('editMessageText', ['chat_id' => $chat, 'message_id' => $mid, 'text' => $t, 'disable_web_page_preview' => true] + ($kb ? ['reply_markup' => ['inline_keyboard' => $kb]] : []));
    if (!$a) { $edit('Bạn cần liên kết tài khoản trước — gửi /bind + liên kết đăng ký'); return; }
    if (!insTgOn()) { $edit('Gia hạn qua Telegram đang tắt — mở trang khách để gia hạn.', [[['text' => '🌐 Mở trang khách', 'url' => ptUrl('plans')]]]); return; }
    if ($data === 'rn') { [$t, $kb] = insTgRenewOffer($a); $edit($t, $kb); return; }
    if ($data === 'rnx') { $edit('Đã huỷ.'); return; }
    if (preg_match('/^rnok:([a-f0-9]{12})$/D', $data, $m)) {
        $o = cache()->get('tgrn:' . $m[1]);
        if (!is_array($o) || (int)$o['acc'] !== (int)$a['id']) { $edit('Yêu cầu đã hết hạn — gửi /renew để thử lại.'); return; }
        cache()->forget('tgrn:' . $m[1]);
        if ((int)$a['plan_id'] !== $o['plan'] || (string)$a['last_period'] !== $o['period']) { $edit('Gói của bạn vừa thay đổi — gửi /renew để xem giá mới.'); return; }
        try {
            $r = ptBuy((int)$a['id'], $o['plan'], $o['period'], 'user');
            $st = ptState(ptAcc((int)$a['id']));
            $edit("✅ Đã gia hạn thành công (đơn #{$r['trade_no']}).\nHết hạn mới: " . (!empty($st['expired_at']) ? gmdate('d/m/Y H:i', strtotime($st['expired_at'])) . ' UTC' : 'không giới hạn'));
        } catch (\App\Core\ApiResponse $e) {
            $err = json_decode((string)$e->response->getContent(), true)['error'] ?? 'lỗi';
            $edit('❌ Không gia hạn được: ' . $err, [[['text' => '🌐 Mở trang khách', 'url' => ptUrl('plans')]]]);
        }
        return;
    }
}

/* ======================= 2.51 · 22. Doanh thu & dự báo ======================= */
function insRevenue(): array {
    $pdo = db(); $now = time();
    $day0 = gmdate('Y-m-d', $now - 29 * 86400);
    $rows = $pdo->prepare('SELECT created_at, kind, paid, account_id FROM pt_orders WHERE created_at >= ? AND paid > 0'); $rows->execute([gmdate('Y-m-01 00:00:00', strtotime(gmdate('Y-m-01', $now) . ' -11 months'))]);
    $days = []; for ($i = 29; $i >= 0; $i--) $days[gmdate('Y-m-d', $now - $i * 86400)] = ['new' => 0, 'renew' => 0, 'other' => 0];
    $months = []; for ($i = 11; $i >= 0; $i--) $months[gmdate('Y-m', strtotime(gmdate('Y-m-01', $now) . " -$i months"))] = ['new' => 0, 'renew' => 0, 'other' => 0, 'buyers' => []];
    $bucket = fn($k) => in_array($k, ['new', 'change', 'trial'], true) ? 'new' : (in_array($k, ['renew', 'auto'], true) ? 'renew' : 'other');
    foreach ($rows->fetchAll() as $r) {
        $b = $bucket((string)$r['kind']); $d = substr((string)$r['created_at'], 0, 10); $mo = substr((string)$r['created_at'], 0, 7);
        if (isset($days[$d])) $days[$d][$b] += (int)$r['paid'];
        if (isset($months[$mo])) { $months[$mo][$b] += (int)$r['paid']; $months[$mo]['buyers'][(int)$r['account_id']] = 1; }
    }
    $mOut = []; foreach ($months as $k => $v) $mOut[] = ['month' => $k, 'new' => $v['new'], 'renew' => $v['renew'], 'other' => $v['other'], 'total' => $v['new'] + $v['renew'] + $v['other'], 'buyers' => count($v['buyers'])];
    // Tỉ lệ gia hạn: khách có gói hết hạn trong 60 ngày qua (đã qua hạn) — bao nhiêu đã gia hạn / mua lại
    $s = $pdo->prepare("SELECT a.id, u.expired_at FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.plan_id IS NOT NULL AND u.expired_at IS NOT NULL AND u.expired_at BETWEEN ? AND ?");
    $s->execute([gmdate('Y-m-d H:i:s', $now - 60 * 86400), gmdate('Y-m-d H:i:s', $now + 30 * 86400)]);
    $expPast = 0; $expNext = 0; $nextIds = [];
    foreach ($s->fetchAll() as $r) { if (strtotime($r['expired_at'] . ' UTC') <= $now) $expPast++; else { $expNext++; $nextIds[] = (int)$r['id']; } }
    $ren = $pdo->prepare("SELECT COUNT(DISTINCT account_id) FROM pt_orders WHERE kind IN ('renew', 'auto') AND paid > 0 AND created_at >= ?"); $ren->execute([gmdate('Y-m-d H:i:s', $now - 60 * 86400)]); $renewed = (int)$ren->fetchColumn();
    $rate = ($expPast + $renewed) > 0 ? min(1, $renewed / max(1, $expPast + $renewed)) : 0.6;
    // Giá trung bình đơn gia hạn của khách sắp hết hạn (theo đơn gần nhất của họ)
    $avgRenew = 0;
    if ($nextIds) {
        $q = $pdo->query('SELECT o.account_id, o.paid FROM pt_orders o WHERE o.paid > 0 AND o.account_id IN (' . implode(',', array_slice($nextIds, 0, 2000)) . ') ORDER BY o.id DESC');
        $last = []; foreach ($q->fetchAll() as $r) $last[(int)$r['account_id']] ??= (int)$r['paid'];
        $avgRenew = $last ? array_sum($last) / count($last) : 0;
    }
    $newAvg = array_sum(array_map(fn($m) => $m['new'] + $m['other'], array_slice($mOut, -4, 3))) / 3;   // 3 tháng trọn gần nhất
    $forecast = (int)round($expNext * $rate * $avgRenew + $newAvg);
    $cur = end($mOut); $prev = $mOut[count($mOut) - 2] ?? null;
    $paying = (int)$pdo->query("SELECT COUNT(*) FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.plan_id IS NOT NULL AND (u.expired_at IS NULL OR u.expired_at > '" . gmdate('Y-m-d H:i:s', $now) . "')")->fetchColumn();
    $total30 = array_sum(array_map(fn($d) => $d['new'] + $d['renew'] + $d['other'], $days));
    return ['days' => array_map(fn($d, $k) => ['day' => $k] + $d, $days, array_keys($days)), 'months' => $mOut,
        'kpi' => ['month_total' => $cur['total'], 'prev_total' => $prev['total'] ?? 0, 'last30' => $total30, 'paying' => $paying, 'arpu' => $paying ? (int)round($total30 / $paying) : 0,
            'renew_rate' => round($rate * 100), 'expiring_30d' => $expNext, 'avg_renew' => (int)round($avgRenew), 'forecast_next' => $forecast, 'new_avg' => (int)round($newAvg)],
        'currency' => ptCur(), 'decimals' => PT_DEC[ptCur()] ?? 0];
}

/* ======================= 2.51 · 23. AI soạn sẵn trả lời ticket (admin duyệt rồi gửi) ======================= */
function insTicketAutoOn(): bool { return function_exists('ptAiOn') && ptAiOn() && ptCfg('pt_ai_ticket_auto') !== '0' && insCol('pt_tickets', 'ai_draft'); }
/** Gọi sau khi khách mở / trả lời ticket: soạn nháp sau khi trả lời request */
function insTicketAutoDraft(int $id): void {
    if (!insTicketAutoOn()) return;
    db()->prepare('UPDATE pt_tickets SET ai_draft = NULL, ai_draft_at = NULL WHERE id = ?')->execute([$id]);
    $run = function () use ($id) {
        try {
            $d = trim(ptAiTicketDraft($id));
            if ($d !== '') db()->prepare('UPDATE pt_tickets SET ai_draft = ?, ai_draft_at = ? WHERE id = ?')->execute([mb_substr($d, 0, 8000), lnow(), $id]);
            if ($d !== '' && function_exists('auTicketAutoSend')) auTicketAutoSend($id, $d);   // 2.54: đủ chắc chắn → gửi luôn
        } catch (\Throwable $e) { error_log('[vpn] ai draft ' . $e->getMessage()); }
    };
    function_exists('deferAfter') ? deferAfter($run) : $run();
}
/** Chẩn đoán nhanh cho AI (không gửi email / IP): trạng thái tài khoản + máy chủ */
function insTicketDiag(array $a): string {
    try { $sc = insSelfCheck($a); } catch (\Throwable $e) { return ''; }
    $l = array_map(fn($c) => "- [{$c['level']}] {$c['title']}", $sc['checks']);
    $st = array_count_values(array_column($sc['nodes'], 'state'));
    $l[] = '- Máy chủ của khách: ' . ($st['online'] ?? 0) . ' hoạt động, ' . ($st['maintenance'] ?? 0) . ' bảo trì, ' . ($st['offline'] ?? 0) . ' gián đoạn';
    foreach (array_slice(array_filter($sc['nodes'], fn($n) => $n['state'] !== 'online'), 0, 5) as $n) $l[] = "  · {$n['name']}: " . ($n['state'] === 'maintenance' ? 'đang bảo trì' : 'gián đoạn');
    return "\n\nChẩn đoán tự động lúc này (dựa vào đây để chỉ ra nguyên nhân cụ thể):\n" . implode("\n", $l);
}
/** 2.51: nhắc hết hạn / lưu lượng — trong cổng + email như cũ, Telegram kèm nút gia hạn */
function insRemindNotify(array $a, string $kind, string $title, string $body = ''): void {
    ptNotify($a, $kind, $title, $body, true, false);
    if (function_exists('ptImUser')) ptImUser($a, $title . ($body !== '' ? "\n\n" . $body : ''));
    insTgRemind($a, $title, $body);
}
/** Nháp AI của ticket (chỉ cho admin / nhân viên) */
function insTicketDraftOut(array $t): array {
    return isset($t['ai_draft']) ? ['ai_draft' => $t['ai_draft'] ?: null, 'ai_draft_at' => !empty($t['ai_draft_at']) ? iso($t['ai_draft_at']) : null, 'ai_auto' => insTicketAutoOn()] : ['ai_auto' => insTicketAutoOn()];
}

/* ======================= 2.52 · 24. levals-node 0.62: chứng chỉ, Watchdog, nhường chỗ thiết bị, thống kê ứng dụng ======================= */
const INS_APP_CATS = ['youtube' => 'YouTube', 'tiktok' => 'TikTok', 'netflix' => 'Netflix', 'meta' => 'Facebook / Instagram', 'telegram' => 'Telegram', 'ai' => 'AI (ChatGPT, Claude…)',
    'google' => 'Google', 'apple' => 'Apple / iCloud', 'games' => 'Game', 'streaming' => 'Phim / nhạc khác', 'social' => 'Mạng xã hội khác', 'other' => 'Khác'];
function insNodeV062(array $n, array $metrics, array &$m): void {
    $prev = is_array($n['metrics'] ?? null) ? $n['metrics'] : [];
    $nid = (int)$n['id']; $name = (string)$n['name'];
    $ev = fn($kind, $lv, $msg) => function_exists('opsEvent') ? opsEvent($nid, $kind, $lv, $msg) : null;
    $tg = function (string $key, string $msg, int $ttl = 86400) { if (function_exists('ptAdminTg') && cache()->add($key, 1, $ttl)) ptAdminTg($msg); };
    // Chứng chỉ
    if (is_array($c = $metrics['cert'] ?? null)) {
        $cert = ['mode' => mb_substr((string)($c['mode'] ?? ''), 0, 12), 'not_after' => (int)($c['not_after'] ?? 0), 'days_left' => (int)($c['days_left'] ?? -1),
            'ok_at' => (int)($c['ok_at'] ?? 0), 'error' => mb_substr((string)($c['error'] ?? ''), 0, 300), 'fails' => (int)($c['fails'] ?? 0)];
        $m['cert'] = $cert;
        if ($cert['fails'] >= 3 && ($prev['cert']['fails'] ?? 0) < 3) {
            $ev('cert', 'error', "Gia hạn chứng chỉ TLS lỗi {$cert['fails']} lần: {$cert['error']}");
            $tg("cert_err:$nid", "🔐 Node {$name}: gia hạn chứng chỉ TLS lỗi liên tục ({$cert['fails']} lần).\n{$cert['error']}\nChứng chỉ còn " . max(0, $cert['days_left']) . ' ngày.');
        }
        if ($cert['days_left'] >= 0 && $cert['days_left'] < 14 && $cert['not_after'] > 0) {
            if (($prev['cert']['days_left'] ?? 99) >= 14) $ev('cert', 'warn', "Chứng chỉ TLS còn {$cert['days_left']} ngày");
            $tg("cert_soon:$nid", "🔐 Chứng chỉ TLS của node {$name} còn {$cert['days_left']} ngày và chưa gia hạn được.");
        }
    } elseif (is_array($prev['cert'] ?? null)) $m['cert'] = $prev['cert'];
    // Watchdog
    if (is_array($w = $metrics['watchdog'] ?? null) && ($at = (int)($w['last_restart'] ?? 0)) > 0) {
        $m['watchdog'] = ['at' => $at, 'reason' => mb_substr((string)($w['reason'] ?? ''), 0, 200)];
        if (($prev['watchdog']['at'] ?? 0) !== $at) {
            $ev('watchdog', 'warn', 'Node tự khởi động lại: ' . $m['watchdog']['reason']);
            $tg("wd:$nid:$at", "🔁 Node {$name} vừa tự khởi động lại vì: {$m['watchdog']['reason']}", 7 * 86400);
        }
    }
    if (isset($metrics['device_swaps'])) $m['device_swaps'] = max(0, (int)$metrics['device_swaps']);
    // Thống kê ứng dụng (cộng dồn từ lúc node chạy → lấy phần chênh)
    if (is_array($a = $metrics['apps'] ?? null) && is_array($a['cats'] ?? null)) {
        $since = (int)($a['since'] ?? 0); $old = is_array($prev['apps_prev'] ?? null) && (int)($prev['apps_prev']['since'] ?? -1) === $since ? (array)$prev['apps_prev']['cats'] : [];
        $cur = []; $day = gmdate('Y-m-d');
        foreach ($a['cats'] as $cat => $v) {
            if (!isset(INS_APP_CATS[$cat]) || !is_array($v)) continue;
            $b = max(0, (int)($v[0] ?? 0)); $cn = max(0, (int)($v[1] ?? 0)); $cur[$cat] = [$b, $cn];
            $ob = (int)($old[$cat][0] ?? 0); $oc = (int)($old[$cat][1] ?? 0);
            $db = $b >= $ob ? $b - $ob : $b; $dc = $cn >= $oc ? $cn - $oc : $cn;
            if (($db > 0 || $dc > 0) && insCol('px_app_daily', 'cat')) {
                $u = db()->prepare('UPDATE px_app_daily SET bytes = bytes + ?, conns = conns + ? WHERE node_id = ? AND day = ? AND cat = ?'); $u->execute([$db, $dc, $nid, $day, $cat]);
                if (!$u->rowCount()) { try { db()->prepare('INSERT INTO px_app_daily (node_id, day, cat, bytes, conns) VALUES (?,?,?,?,?)')->execute([$nid, $day, $cat, $db, $dc]); } catch (\Throwable $e) { $u->execute([$db, $dc, $nid, $day, $cat]); } }
            }
        }
        $m['apps_prev'] = ['since' => $since, 'cats' => $cur];
    } elseif (is_array($prev['apps_prev'] ?? null)) $m['apps_prev'] = $prev['apps_prev'];
}
/** Báo cáo: lưu lượng theo nhóm ứng dụng */
function insAppReport(int $days, int $nodeId = 0): array {
    $days = max(1, min(90, $days));
    if (!insCol('px_app_daily', 'cat')) return ['on' => false, 'cats' => [], 'series' => []];
    $since = gmdate('Y-m-d', time() - ($days - 1) * 86400);
    $w = 'day >= ?' . ($nodeId ? ' AND node_id = ' . $nodeId : ''); 
    $s = db()->prepare("SELECT cat, SUM(bytes) b, SUM(conns) c FROM px_app_daily WHERE $w GROUP BY cat ORDER BY b DESC"); $s->execute([$since]);
    $rows = $s->fetchAll(); $tot = array_sum(array_map(fn($r) => (int)$r['b'], $rows)) ?: 1;
    $cats = array_map(fn($r) => ['cat' => $r['cat'], 'name' => INS_APP_CATS[$r['cat']] ?? $r['cat'], 'bytes' => (int)$r['b'], 'conns' => (int)$r['c'], 'pct' => round((int)$r['b'] / $tot * 100, 1)], $rows);
    $top = array_slice(array_column($cats, 'cat'), 0, 5);
    $q = db()->prepare("SELECT day, cat, SUM(bytes) b FROM px_app_daily WHERE $w GROUP BY day, cat"); $q->execute([$since]);
    $series = [];
    for ($i = $days - 1; $i >= 0; $i--) $series[gmdate('Y-m-d', time() - $i * 86400)] = [];
    foreach ($q->fetchAll() as $r) if (isset($series[$r['day']])) { $k = in_array($r['cat'], $top, true) ? $r['cat'] : 'rest'; $series[$r['day']][$k] = ($series[$r['day']][$k] ?? 0) + (int)$r['b']; }
    return ['on' => true, 'days' => $days, 'total' => $tot === 1 && !$rows ? 0 : $tot, 'cats' => $cats, 'top' => $top, 'series' => array_map(fn($k, $v) => ['day' => $k] + $v, array_keys($series), $series)];
}

/* ======================= 2.52 · 25. Gói gia đình / nhóm: một người mua, chia cho N thành viên, chung lưu lượng ======================= */
function insFamOn(): bool { return insCol('px_users', 'family_of') && insCol('pt_plans', 'family_max'); }
function insFamOwnerMax(array $a): int {
    if (!insFamOn() || empty($a['plan_id'])) return 0;
    $s = db()->prepare('SELECT family_max FROM pt_plans WHERE id = ?'); $s->execute([(int)$a['plan_id']]); return max(0, min(20, (int)$s->fetchColumn()));
}
function insPxRow(?int $id): ?array { if (!$id) return null; $s = db()->prepare('SELECT * FROM px_users WHERE id = ?'); $s->execute([$id]); return $s->fetch() ?: null; }
function insFamMembers(int $ownerPx): array {
    $cols = insCol('px_users', 'fam_gb') ? ', u.fam_gb, u.fam_devices, u.device_limit' : '';   // 2.58: chia GB / thiết bị cho từng thành viên
    $s = db()->prepare("SELECT u.id px, u.u, u.d$cols, a.id, a.email FROM px_users u LEFT JOIN pt_accounts a ON a.px_user_id = u.id WHERE u.family_of = ? ORDER BY u.id"); $s->execute([$ownerPx]);
    return $s->fetchAll();
}
function insFamilyInfo(array $a): array {
    if (!insFamOn()) return ['role' => 'none'];
    $px = insPxRow((int)($a['px_user_id'] ?? 0));
    if ($px && !empty($px['family_of'])) {
        $o = db()->prepare('SELECT a.email FROM pt_accounts a WHERE a.px_user_id = ?'); $o->execute([(int)$px['family_of']]);
        return ['role' => 'member', 'owner' => insRefMask((string)$o->fetchColumn()), 'cap' => (int)($px['fam_gb'] ?? 0) * 1073741824, 'used' => (int)$px['u'] + (int)$px['d'], 'devices' => (int)$px['device_limit']];
    }
    $max = insFamOwnerMax($a); if (!$max || !$px) return ['role' => 'none'];
    $mem = insFamMembers((int)$px['id']);
    $used = (int)$px['u'] + (int)$px['d'] + array_sum(array_map(fn($r) => (int)$r['u'] + (int)$r['d'], $mem));
    return ['role' => 'owner', 'max' => $max, 'pool' => (int)$px['transfer_enable'], 'used' => $used, 'over' => in_array((int)$px['id'], insFamilyBlocked(), true),
        'me_used' => (int)$px['u'] + (int)$px['d'], 'devices' => (int)$px['device_limit'], 'split' => insCol('px_users', 'fam_gb'),
        'members' => array_map(fn($r) => ['id' => (int)$r['id'], 'email' => (string)$r['email'], 'used' => (int)$r['u'] + (int)$r['d'],
            'gb' => (int)($r['fam_gb'] ?? 0), 'devices' => (int)($r['device_limit'] ?? 0), 'over' => (int)($r['fam_gb'] ?? 0) > 0 && (int)$r['u'] + (int)$r['d'] >= (int)$r['fam_gb'] * 1073741824], $mem)];
}
function insFamilyInvite(array $a): array {
    $info = insFamilyInfo($a); if ($info['role'] !== 'owner') fail('Gói của bạn không có chia sẻ gia đình.');
    if (count($info['members']) >= $info['max']) fail("Đã đủ {$info['max']} thành viên.");
    $tok = bin2hex(random_bytes(12));
    db()->prepare('DELETE FROM pt_family_invites WHERE owner_id = ? AND (used_by IS NOT NULL OR expires_at < ?)')->execute([$a['id'], lnow()]);
    db()->prepare('INSERT INTO pt_family_invites (token, owner_id, expires_at, created_at) VALUES (?,?,?,?)')->execute([$tok, $a['id'], gmdate('Y-m-d H:i:s', time() + 86400), lnow()]);
    return ['link' => ptUrl('family?join=' . $tok), 'expires_at' => gmdate('c', time() + 86400)];
}
function insFamilyJoin(array $a, string $tok): array {
    if (!preg_match('/^[a-f0-9]{24}$/D', $tok)) fail('Lời mời không hợp lệ.');
    $s = db()->prepare('SELECT * FROM pt_family_invites WHERE token = ?'); $s->execute([$tok]); $inv = $s->fetch();
    if (!$inv || $inv['used_by'] || strtotime($inv['expires_at'] . ' UTC') < time()) fail('Lời mời đã hết hạn hoặc đã được dùng.');
    if ((int)$inv['owner_id'] === (int)$a['id']) fail('Đây là lời mời của chính bạn.');
    $owner = ptAcc((int)$inv['owner_id']); $info = $owner ? insFamilyInfo($owner) : ['role' => 'none'];
    if ($info['role'] !== 'owner') fail('Chủ gói không còn gói gia đình.');
    if (count($info['members']) >= $info['max']) fail('Nhóm đã đủ thành viên.');
    $my = insPxRow((int)($a['px_user_id'] ?? 0));
    if ($my && !empty($my['family_of'])) fail('Bạn đang ở một nhóm gia đình khác — rời nhóm đó trước.');
    if (!empty($a['plan_id']) && $my && (!$my['expired_at'] || strtotime($my['expired_at'] . ' UTC') > time())) fail('Bạn đang có gói riêng còn hạn — hết hạn rồi mới tham gia nhóm được.');
    $u = ptPxEnsure($a); $op = insPxRow((int)$owner['px_user_id']);
    db()->prepare('UPDATE pt_family_invites SET used_by = ? WHERE id = ? AND used_by IS NULL')->execute([$a['id'], $inv['id']]);
    db()->prepare('UPDATE px_users SET family_of = ?, group_id = ?, transfer_enable = ?, u = 0, d = 0, expired_at = ?, speed_limit = ?, device_limit = ?, enabled = 1, updated_at = ? WHERE id = ?')
        ->execute([$op['id'], $op['group_id'], $op['transfer_enable'], $op['expired_at'], $op['speed_limit'], max(1, min(3, (int)$op['device_limit'] ?: 2)), lnow(), $u['id']]);
    db()->prepare("UPDATE pt_accounts SET plan_id = ?, last_period = 'family', period_start = ? WHERE id = ?")->execute([$owner['plan_id'], lnow(), $a['id']]);
    if (function_exists('pxUsersBump')) pxUsersBump();
    ptNotify($owner, 'family', 'Thành viên mới trong gói gia đình', insRefMask((string)$a['email']) . ' đã tham gia gói của bạn.', false, true);
    return ['ok' => true];
}
/** 2.58: chủ gói chia dung lượng (GB, 0 = dùng chung không giới hạn riêng) và số thiết bị cho từng thành viên */
function insFamilyLimit(array $a, int $memberAcc, int $gb, int $dev): array {
    $info = insFamilyInfo($a); if ($info['role'] !== 'owner' || empty($info['split'])) fail('Gói của bạn không có chia sẻ gia đình.');
    if (!in_array($memberAcc, array_column($info['members'], 'id'), true)) fail('Không phải thành viên của nhóm bạn.', 403);
    $gb = max(0, min(100000, $gb)); $dev = max(1, min(max(1, (int)$info['devices'] ?: 10), $dev));
    if ($info['pool'] > 0 && $gb * 1073741824 > $info['pool']) fail('Không thể chia nhiều hơn lưu lượng của gói (' . round($info['pool'] / 1073741824) . ' GB).');
    $m = ptAcc($memberAcc);
    db()->prepare('UPDATE px_users SET fam_gb = ?, fam_devices = ?, device_limit = ?, updated_at = ? WHERE id = ? AND family_of = ?')->execute([$gb, $dev, $dev, lnow(), (int)$m['px_user_id'], (int)$a['px_user_id']]);
    insFamilyTick();
    if ($m) ptNotify($m, 'family', 'Chủ gói đã đổi phần chia cho bạn', ($gb ? "$gb GB" : 'Dùng chung lưu lượng của nhóm') . " · $dev thiết bị", false, true);
    return insFamilyInfo($a);
}
/** Chủ gói xoá thành viên / thành viên tự rời */
function insFamilyLeave(int $memberAccId, string $why): void {
    $m = ptAcc($memberAccId); $px = $m ? insPxRow((int)$m['px_user_id']) : null;
    if (!$px || empty($px['family_of'])) fail('Không phải thành viên nhóm.');
    db()->prepare('UPDATE px_users SET family_of = NULL, expired_at = ?, enabled = 0, updated_at = ? WHERE id = ?')->execute([lnow(), lnow(), $px['id']]);
    db()->prepare('UPDATE pt_accounts SET plan_id = NULL, last_period = NULL WHERE id = ?')->execute([$memberAccId]);
    if (function_exists('pxUsersBump')) pxUsersBump();
    ptNotify($m, 'family', 'Bạn đã rời gói gia đình', $why, false, true);
}
/** px_user bị chặn vì cả nhóm dùng hết lưu lượng chung */
function insFamilyBlocked(): array { return array_values(array_map('intval', json_decode((string)setting('fam_blocked', ''), true) ?: [])); }
/** Mỗi phút: đồng bộ hạn / nhóm node của thành viên theo chủ gói, tính lưu lượng chung */
function insFamilyTick(): array {
    if (!insFamOn()) return [];
    $owners = db()->query('SELECT DISTINCT family_of FROM px_users WHERE family_of IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
    $blocked = []; $done = [];
    foreach ($owners as $oid) {
        $op = insPxRow((int)$oid);
        $oa = $op ? db()->query('SELECT * FROM pt_accounts WHERE px_user_id = ' . (int)$oid)->fetch() : null;
        $mem = insFamMembers((int)$oid);
        if (!$op || !$oa || !insFamOwnerMax($oa)) {   // chủ không còn gói gia đình → thành viên hết hạn
            foreach ($mem as $r) if ($r['id']) { try { insFamilyLeave((int)$r['id'], 'Chủ gói không còn gói gia đình.'); } catch (\Throwable $e) {} }
            $done[] = 'fam_dissolve:' . $oid; continue;
        }
        $used = (int)$op['u'] + (int)$op['d'] + array_sum(array_map(fn($r) => (int)$r['u'] + (int)$r['d'], $mem));
        if ((int)$op['transfer_enable'] > 0 && $used >= (int)$op['transfer_enable']) { $blocked[] = (int)$oid; foreach ($mem as $r) $blocked[] = (int)$r['px']; }
        foreach ($mem as $r) if ((int)($r['fam_gb'] ?? 0) > 0 && (int)$r['u'] + (int)$r['d'] >= (int)$r['fam_gb'] * 1073741824) $blocked[] = (int)$r['px'];   // 2.58: thành viên hết phần chia riêng
        $blocked = array_values(array_unique($blocked));
        foreach ($mem as $r) if ((int)($r['fam_devices'] ?? 0) > 0 && (int)($r['device_limit'] ?? 0) !== (int)$r['fam_devices'])   // gia hạn / đổi gói không ghi đè số thiết bị đã chia
            db()->prepare('UPDATE px_users SET device_limit = ? WHERE id = ?')->execute([(int)$r['fam_devices'], (int)$r['px']]);
        db()->prepare('UPDATE px_users SET expired_at = ?, group_id = ?, transfer_enable = ?, enabled = ? WHERE family_of = ? AND (COALESCE(expired_at, \'\') <> COALESCE(?, \'\') OR COALESCE(group_id, 0) <> COALESCE(?, 0) OR transfer_enable <> ? OR enabled <> ?)')
            ->execute([$op['expired_at'], $op['group_id'], $op['transfer_enable'], (int)$op['enabled'], $oid, $op['expired_at'], $op['group_id'], $op['transfer_enable'], (int)$op['enabled']]);
    }
    sort($blocked);
    if (json_encode($blocked) !== json_encode(insFamilyBlocked())) { setSetting('fam_blocked', json_encode($blocked)); if (function_exists('pxUsersBump')) pxUsersBump(); $done[] = 'fam_pool:' . count($blocked); }
    return $done;
}

/* ======================= 2.52 · 26. Hoá đơn PDF (in từ trình duyệt) ======================= */
function insInvoice(int $orderId, ?int $accId = null): array {
    $s = db()->prepare('SELECT o.*, a.email, a.billing FROM pt_orders o LEFT JOIN pt_accounts a ON a.id = o.account_id WHERE o.id = ?' . ($accId ? ' AND o.account_id = ' . (int)$accId : ''));
    $s->execute([$orderId]); $o = $s->fetch();
    if (!$o) fail('Không có đơn hàng này.', 404);
    $paid = (int)$o['paid']; $rate = max(0, min(30, (float)ptCfg('pt_inv_tax')));
    $sub = $rate > 0 ? (int)round($paid / (1 + $rate / 100)) : $paid;
    $kinds = ['new' => 'Mua gói', 'renew' => 'Gia hạn', 'change' => 'Đổi gói', 'reset' => 'Mua lại lưu lượng', 'addon' => 'Mua thêm lưu lượng', 'auto' => 'Tự gia hạn', 'gift' => 'Quà tặng'];
    $buyer = json_decode((string)($o['billing'] ?? ''), true) ?: [];
    return ['no' => 'INV-' . substr((string)$o['created_at'], 0, 4) . '-' . str_pad((string)$o['id'], 6, '0', STR_PAD_LEFT), 'date' => iso($o['created_at']), 'trade_no' => $o['trade_no'],
        'seller' => ['name' => ptCfg('pt_inv_company') ?: (function_exists('ptTitle') ? ptTitle() : ''), 'address' => ptCfg('pt_inv_address'), 'tax_id' => ptCfg('pt_inv_tax_id'), 'email' => ptCfg('pt_inv_email'), 'note' => ptCfg('pt_inv_note')],
        'buyer' => ['email' => $o['email'], 'name' => (string)($buyer['name'] ?? ''), 'tax_id' => (string)($buyer['tax_id'] ?? ''), 'address' => (string)($buyer['address'] ?? '')],
        'items' => [['name' => ($kinds[$o['kind']] ?? $o['kind']) . ' — ' . $o['plan_name'], 'period' => $o['period'], 'price' => (int)$o['price'], 'discount' => (int)($o['discount'] ?? 0), 'credit' => (int)($o['credit'] ?? 0)]],
        'paid' => $paid, 'subtotal' => $sub, 'tax_rate' => $rate, 'tax' => $paid - $sub, 'coupon' => $o['coupon'] ?? null, 'currency' => ptCur(), 'decimals' => PT_DEC[ptCur()] ?? 0];
}
function insBillingSave(array $a, array $in): array {
    $b = ['name' => mb_substr(trim((string)($in['name'] ?? '')), 0, 120), 'tax_id' => mb_substr(trim((string)($in['tax_id'] ?? '')), 0, 40), 'address' => mb_substr(trim((string)($in['address'] ?? '')), 0, 250)];
    if ($b['tax_id'] !== '' && !preg_match('/^[A-Za-z0-9.\- ]{4,40}$/D', $b['tax_id'])) fail('Mã số thuế không hợp lệ.');
    db()->prepare('UPDATE pt_accounts SET billing = ? WHERE id = ?')->execute([json_encode($b, JSON_UNESCAPED_UNICODE), $a['id']]);
    return $b;
}

/* ======================= 2.52 · 27. Nhật ký bảo mật cho khách ======================= */
const INS_SEC_KINDS = ['password' => 'Đổi mật khẩu', 'email' => 'Đổi email', 'totp_on' => 'Bật xác minh 2 bước', 'totp_off' => 'Tắt xác minh 2 bước', 'recovery' => 'Tạo mã khôi phục mới',
    'passkey_add' => 'Thêm passkey', 'passkey_del' => 'Xoá passkey', 'lockdown' => 'Đăng xuất mọi thiết bị khác (không phải tôi)', 'revoke' => 'Đăng xuất một thiết bị'];
function insSecEvent(array $a, string $kind, string $detail = ''): void {
    if (!isset(INS_SEC_KINDS[$kind]) || !insCol('pt_sec_events', 'kind')) return;
    try { db()->prepare('INSERT INTO pt_sec_events (account_id, kind, detail, ip, ua, created_at) VALUES (?,?,?,?,?,?)')->execute([(int)$a['id'], $kind, mb_substr($detail, 0, 200), clientIp(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), lnow()]); } catch (\Throwable $e) {}
}
function insSecurityOut(array $a): array {
    $dev = fn($ua) => function_exists('deviceName') ? deviceName((string)$ua) : mb_substr((string)$ua, 0, 60);
    $l = db()->prepare('SELECT ip, country, place, ua, via, ok, new_place, created_at FROM pt_login_log WHERE account_id = ? AND created_at >= ? ORDER BY id DESC LIMIT 40');
    try { $l->execute([$a['id'], gmdate('Y-m-d H:i:s', time() - 60 * 86400)]); $logins = $l->fetchAll(); } catch (\Throwable $e) { $logins = []; }
    $ev = [];
    if (insCol('pt_sec_events', 'kind')) { $e = db()->prepare('SELECT kind, detail, ip, ua, created_at FROM pt_sec_events WHERE account_id = ? ORDER BY id DESC LIMIT 30'); $e->execute([$a['id']]); $ev = $e->fetchAll(); }
    $fails = count(array_filter($logins, fn($r) => !(int)$r['ok'] && strtotime($r['created_at'] . ' UTC') > time() - 7 * 86400));
    return ['logins' => array_map(fn($r) => ['ip' => $r['ip'], 'country' => $r['country'], 'place' => $r['place'], 'device' => $dev($r['ua']), 'via' => $r['via'], 'ok' => (bool)(int)$r['ok'], 'new_place' => (bool)(int)$r['new_place'], 'at' => iso($r['created_at'])], $logins),
        'events' => array_map(fn($r) => ['kind' => $r['kind'], 'title' => INS_SEC_KINDS[$r['kind']] ?? $r['kind'], 'detail' => $r['detail'], 'ip' => $r['ip'], 'device' => $dev($r['ua']), 'at' => iso($r['created_at'])], $ev),
        'fails_7d' => $fails, 'twofa' => !empty($a['totp_on'])];
}
function insSecLockdown(array $a): array {
    $s = db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND id <> ? AND revoked_at IS NULL'); $s->execute([lnow(), $a['id'], (int)($a['_sid'] ?? 0)]);
    insSecEvent($a, 'lockdown', $s->rowCount() . ' thiết bị');
    ptNotify($a, 'security', 'Đã đăng xuất mọi thiết bị khác', 'Bạn vừa báo có đăng nhập lạ. Hãy đổi mật khẩu và bật xác minh 2 bước để an toàn.', true, true);
    return ['ok' => true, 'revoked' => $s->rowCount()];
}

/* ======================= 2.52 · 28. Bản đồ node cho khách ======================= */
function insNodeMap(array $a): array {
    $s = db()->prepare('SELECT * FROM px_users WHERE id = ?'); $s->execute([(int)($a['px_user_id'] ?? 0)]); $u = $s->fetch();
    if (!$u || empty($a['plan_id'])) return ['nodes' => [], 'has_plan' => false];
    $sc = insSelfCheck($a);
    return ['has_plan' => true, 'nodes' => $sc['nodes'], 'ip' => $sc['ip'], 'country' => function_exists('ptVisitorCountry') ? (string)ptVisitorCountry() : ''];
}
