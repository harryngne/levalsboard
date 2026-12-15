<?php
/**
 * 2.37 · Levals SecOps — gom 4 tính năng lấy cảm hứng từ SSPanel-UIM / ProxyPanel:
 *  1. Levals AuditGuard™: luật kiểm duyệt (tên miền / từ khoá / regex), node báo khách vi phạm, tự khoá khi vi phạm nhiều lần
 *  2. Lịch sử đăng nhập (khách + quản trị) và cảnh báo đăng nhập từ nơi lạ
 *  3. Báo cáo chuyên sâu: doanh thu theo tháng / năm, lưu lượng theo ngày / giờ, xếp hạng node và khách dùng nhiều
 *  4. Phân quyền chi tiết cho quản trị viên phụ (chủ trang luôn toàn quyền; NULL = toàn quyền như trước)
 */

/* ======================= 4. Phân quyền ======================= */
const SEC_PERMS = ['billing', 'customers', 'tickets', 'nodes', 'ssh', 'licenses', 'content', 'settings', 'reports', 'security', 'ai'];

/** Quyền cần cho một thao tác quản trị: null = ai là admin cũng được; mảng = cần ít nhất một quyền trong đó */
function secPermFor(string $a): ?array {
    static $free = ['admin_info', 'admin_pt', 'admin_px', 'admin_pt_whoami', 'admin_pt_search', 'admin_path', 'admin_sec_me', 'admin_sec_perms_get'];
    if (in_array($a, $free, true)) return null;
    $p = static fn(string ...$k) => $k;
    if ($a === 'admin_sec_perms') return $p('__owner');
    if (str_starts_with($a, 'admin_sec_report')) return $p('reports');
    if (in_array($a, ['admin_guard_info', 'admin_guard_tok_new', 'admin_guard_tok_revoke'], true)) return null;   // 2.39 (kiểm tra chủ trang bên trong)
    if (str_starts_with($a, 'admin_guard_sched') || $a === 'admin_ops_restart') return $p('nodes');
    if (str_starts_with($a, 'admin_guard_')) return $p('settings');
    if ($a === 'admin_ops_overview') return $p('reports', 'nodes', 'billing', 'customers', 'tickets');   // 2.38
    if (str_starts_with($a, 'admin_ops_ai')) return $p('ai');
    if (str_starts_with($a, 'admin_ops_mind')) return $p('ai', 'nodes');   // 2.46: NodeMind
    if ($a === 'admin_ops_compare') return $p('nodes', 'reports');   // 2.47: so sánh node
    if ($a === 'admin_ops_access') return $p('security');   // 2.49: tra cứu truy cập của khách
    if (str_starts_with($a, 'admin_ops_logs')) return $p('security', 'settings');
    if (str_starts_with($a, 'admin_ops_auto')) return $p('settings');
    if (str_starts_with($a, 'admin_ops_')) return $p('nodes');
    if (str_starts_with($a, 'admin_sec_push')) return null;   // 2.49: mỗi người tự bật thông báo đẩy cho thiết bị của mình
    if (str_starts_with($a, 'admin_sec_')) return $p('security');
    if (str_starts_with($a, 'admin_px_ssh') || $a === 'admin_px_machine_ssh') return $p('ssh');
    if (preg_match('/^admin_px_(lic_|ledger$)/', $a)) return $p('licenses');   // không ghi nguyên tên thao tác giấy phép (bản levalsboard lọc chuỗi này)
    if (str_starts_with($a, 'admin_px_user') || $a === 'admin_px_fraud') return $p('customers');
    if ($a === 'admin_px_settings') return $p('nodes', 'settings');
    if ($a === 'admin_px_stats') return $p('nodes', 'reports');
    if (str_starts_with($a, 'admin_px_')) return $p('nodes');
    if ($a === 'admin_pt_stats' || $a === 'admin_pt_cohort') return $p('reports');
    if (preg_match('/^admin_pt_(orders?|order_list|topups?|gift|withdraw|comms|shop|payos_hook|fx_refresh|plan_reset|invoice|flash)/', $a)) return $p('billing');
    if (preg_match('/^admin_pt_(accounts?|assign|del|reset_log)/', $a)) return $p('customers');
    if (preg_match('/^admin_pt_(tickets?|ticket_reply|ai_reply)/', $a)) return $p('tickets');
    if (preg_match('/^admin_pt_(broadcast|asset_upload|bg_upload|ai_doc)/', $a) || str_starts_with($a, 'admin_theme')) return $p('content');
    if ($a === 'admin_pt_save') return $p('billing', 'content');
    if ($a === 'admin_pt_settings') return $p('settings', 'content');
    return $p('settings');   // admin_pt_*_test, mailq, hooklog, tg_hook, jp_*, plugin, sys, log…
}
/** Danh sách quyền của một admin: null = toàn quyền (chủ trang hoặc chưa giới hạn) */
function secPermsOf(?array $a): ?array {
    if ($a && array_key_exists('_token_perms', $a)) {   // 2.39: API token — quyền ≤ quyền tài khoản tạo token
        $base = vpnOwner($a) ? SEC_PERMS : (secPermsOf(array_diff_key($a, ['_token_perms' => 1])) ?? SEC_PERMS);
        return $a['_token_perms'] === null ? $base : array_values(array_intersect($base, (array)$a['_token_perms']));
    }
    if (!$a || ($a['role'] ?? '') !== 'admin' || vpnOwner($a)) return null;
    $raw = $a['admin_perms'] ?? null;
    if ($raw === null || $raw === '') return null;
    $j = json_decode((string)$raw, true);
    return is_array($j) ? array_values(array_intersect(SEC_PERMS, $j)) : null;
}
/** Chặn thao tác quản trị ngoài quyền được cấp (gọi ở đầu vpn_dispatch) */
function secPermGate(string $action): void {
    if (!str_starts_with($action, 'admin_')) return;
    try { $a = ptMe(); } catch (\Throwable $e) { return; }
    if (!$a || ($a['role'] ?? '') !== 'admin') return;   // requireAdmin() sẽ báo lỗi đăng nhập
    $need = secPermFor($action);
    if ($need === null) return;
    if ($need === ['__owner']) { if (!vpnOwner($a) || !empty($a['_token'])) fail('Chỉ chủ trang mới phân quyền được.', 403); return; }
    $have = secPermsOf($a);
    if ($have === null || array_intersect($need, $have)) return;
    fail('Bạn chưa được cấp quyền cho mục này. Hãy nhờ chủ trang cấp thêm quyền.', 403);
}

/* ======================= 2. Lịch sử đăng nhập ======================= */
/** Ghi một lần đăng nhập; trả true nếu là nơi đăng nhập mới (quốc gia mới, hoặc dải IP mới khi không biết quốc gia) */
function secLoginLog(?array $a, bool $ok, string $via, string $email = ''): bool {
    try {
        $ip = clientIp(); $pl = clientPlace(); $cc = $pl['country'];
        $place = placeText($pl['city'], $pl['region'], $cc) ?: null;
        $new = false;
        if ($ok && $a) {
            $prev = db()->prepare('SELECT ip, country FROM pt_login_log WHERE account_id = ? AND ok = 1 ORDER BY id DESC LIMIT 50');
            $prev->execute([$a['id']]); $rows = $prev->fetchAll();
            if ($rows) {
                $net = fn(string $x) => str_contains($x, ':') ? implode(':', array_slice(explode(':', $x), 0, 3)) : implode('.', array_slice(explode('.', $x), 0, 2));
                $new = $cc ? !in_array($cc, array_column($rows, 'country'), true)
                           : !in_array($net($ip), array_map(fn($r) => $net((string)$r['ip']), $rows), true);
            }
        }
        db()->prepare('INSERT INTO pt_login_log (account_id, email, ip, country, place, ua, via, ok, admin, new_place, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$a['id'] ?? null, mb_substr($a['email'] ?? $email, 0, 190) ?: null, $ip, $cc, $place, uaShort() ?: null, mb_substr($via, 0, 40), $ok ? 1 : 0, ($a['role'] ?? '') === 'admin' ? 1 : 0, $new ? 1 : 0, lnow()]);
        if ($new && $a) {
            $msg = 'IP: ' . $ip . ($place ? "\nVị trí: $place" : '') . "\nThiết bị: " . deviceName(uaShort()) . "\nCách đăng nhập: $via\nThời gian: " . gmdate('H:i d/m/Y') . ' (UTC)';
            if ((int)($a['notify_login'] ?? 1)) ptNotify($a, 'login', 'Đăng nhập từ nơi mới', $msg . "\n\nNếu không phải bạn, hãy đổi mật khẩu và đăng xuất các thiết bị lạ ngay.");
            if (($a['role'] ?? '') === 'admin') ptAdminTg("⚠️ Quản trị viên {$a['email']} đăng nhập từ nơi mới\n" . $msg);
        }
        if (!$ok && $a && ($a['role'] ?? '') === 'admin') {   // nhiều lần sai mật khẩu tài khoản quản trị trong 15 phút → báo
            $c = db()->prepare('SELECT COUNT(*) FROM pt_login_log WHERE account_id = ? AND ok = 0 AND created_at >= ?');
            $c->execute([$a['id'], gmdate('Y-m-d H:i:s', time() - 900)]);
            if ((int)$c->fetchColumn() === 5) ptAdminTg("⚠️ Tài khoản quản trị {$a['email']} bị nhập sai mật khẩu 5 lần trong 15 phút (IP gần nhất $ip)");
        }
        return $new;
    } catch (\Throwable $e) { error_log('[vpn] loginlog ' . $e->getMessage()); return false; }
}
function secLoginRow(array $r): array {
    return ['id' => (int)$r['id'], 'account_id' => $r['account_id'] === null ? null : (int)$r['account_id'], 'email' => $r['email'], 'ip' => $r['ip'], 'country' => $r['country'],
        'place' => $r['place'], 'device' => $r['ua'] ? deviceName((string)$r['ua']) : null, 'via' => $r['via'], 'ok' => (bool)$r['ok'], 'admin' => (bool)$r['admin'], 'new_place' => (bool)$r['new_place'], 'at' => iso($r['created_at'])];
}
/** Khách xem lịch sử đăng nhập của chính mình (50 lần gần nhất) */
function secPortalLoginHistory(array $me): never {
    $s = db()->prepare('SELECT * FROM pt_login_log WHERE account_id = ? ORDER BY id DESC LIMIT 50'); $s->execute([$me['id']]);
    out(['items' => array_map('secLoginRow', $s->fetchAll())]);
}

/* ======================= 1. Levals AuditGuard™ ======================= */
function secAuditRuleOut(array $r): array {
    return ['id' => (int)$r['id'], 'name' => $r['name'], 'kind' => $r['kind'], 'pattern' => $r['pattern'], 'action' => $r['action'],
        'node_ids' => array_map('intval', json_decode((string)($r['node_ids'] ?? ''), true) ?: []), 'enabled' => (bool)$r['enabled'], 'hits' => (int)$r['hits'], 'created_at' => iso($r['created_at'])];
}
/** Luật gửi xuống một node (levals-node ≥ 0.46) */
function secAuditRulesFor(array $node): array {
    try { $rows = db()->query('SELECT * FROM px_audit_rules WHERE enabled = 1 ORDER BY id')->fetchAll(); } catch (\Throwable $e) { return []; }
    $out = [];
    foreach ($rows as $r) {
        $ids = array_map('intval', json_decode((string)($r['node_ids'] ?? ''), true) ?: []);
        if ($ids && !in_array((int)$node['id'], $ids, true)) continue;
        $out[] = ['id' => (int)$r['id'], 'kind' => (string)$r['kind'], 'pattern' => (string)$r['pattern'], 'action' => (string)$r['action']];
    }
    return $out;
}
function secAuditCfg(): array {
    return ['ban_hits' => max(0, (int)setting('px_audit_ban_hits', '0')), 'ban_window_h' => max(1, min(720, (int)setting('px_audit_ban_window_h', '24'))),
        'ban_action' => setting('px_audit_ban_action', 'disable') === 'notify' ? 'notify' : 'disable', 'keep_days' => max(1, min(365, (int)setting('px_audit_keep_days', '30')))];
}
/** Node gửi lô vi phạm: [{rule_id, user_id, target, ip, blocked, at}] */
function secAuditIn(array $node, array $hits): void {
    $hits = array_slice(array_values(array_filter($hits, 'is_array')), 0, 5000);
    if (!$hits) return;
    $uids = array_values(array_unique(array_filter(array_map(fn($h) => (int)($h['user_id'] ?? 0), $hits))));
    $rids = array_values(array_unique(array_filter(array_map(fn($h) => (int)($h['rule_id'] ?? 0), $hits))));
    if (!$uids || !$rids) return;
    $known = fn(string $t, array $ids) => array_map('intval', db()->query("SELECT id FROM $t WHERE id IN (" . implode(',', array_map('intval', $ids)) . ')')->fetchAll(PDO::FETCH_COLUMN));
    $okU = array_flip($known('px_users', $uids)); $okR = array_flip($known('px_audit_rules', $rids));
    $ins = db()->prepare('INSERT INTO px_audit_logs (user_id, node_id, rule_id, target, ip, blocked, created_at) VALUES (?,?,?,?,?,?,?)');
    $perRule = []; $touched = [];
    foreach ($hits as $h) {
        $uid = (int)($h['user_id'] ?? 0); $rid = (int)($h['rule_id'] ?? 0);
        if (!isset($okU[$uid], $okR[$rid])) continue;
        $at = (int)($h['at'] ?? 0); $at = ($at > time() - 86400 && $at <= time() + 300) ? gmdate('Y-m-d H:i:s', $at) : lnow();
        $ip = (string)($h['ip'] ?? ''); $ip = filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
        $ins->execute([$uid, (int)$node['id'], $rid, mb_substr(preg_replace('/[^\x21-\x7e]/', '', (string)($h['target'] ?? '')), 0, 255), $ip, empty($h['blocked']) ? 0 : 1, $at]);
        $perRule[$rid] = ($perRule[$rid] ?? 0) + 1; $touched[$uid] = true;
    }
    $up = db()->prepare('UPDATE px_audit_rules SET hits = hits + ? WHERE id = ?');
    foreach ($perRule as $rid => $n) $up->execute([$n, $rid]);
    secAuditAutoBan(array_keys($touched), $node);
}
/** Khoá (hoặc chỉ báo) khách vi phạm ≥ N lần trong cửa sổ giờ */
function secAuditAutoBan(array $uids, array $node): void {
    $cfg = secAuditCfg();
    if ($cfg['ban_hits'] <= 0 || !$uids) return;
    $since = gmdate('Y-m-d H:i:s', time() - $cfg['ban_window_h'] * 3600);
    $c = db()->prepare('SELECT COUNT(*) FROM px_audit_logs WHERE user_id = ? AND created_at >= ?');
    foreach ($uids as $uid) {
        $c->execute([$uid, $since]);
        $n = (int)$c->fetchColumn();
        if ($n < $cfg['ban_hits']) continue;
        $key = 'sec_audit_ban:' . $uid;
        if (cache()->get($key)) continue;   // đã xử lý trong cửa sổ này
        cache()->put($key, 1, $cfg['ban_window_h'] * 3600);
        $u = db()->prepare('SELECT id, name, enabled FROM px_users WHERE id = ?'); $u->execute([$uid]); $u = $u->fetch();
        if (!$u) continue;
        $acc = db()->prepare('SELECT * FROM pt_accounts WHERE px_user_id = ?'); $acc->execute([$uid]); $acc = $acc->fetch() ?: null;
        $who = $acc ? $acc['email'] : $u['name'];
        if ($cfg['ban_action'] === 'disable' && (int)$u['enabled']) {
            db()->prepare('UPDATE px_users SET enabled = 0, updated_at = ? WHERE id = ?')->execute([lnow(), $uid]);
            $GLOBALS['ADMIN_ACTOR'] = 'AuditGuard';
            adminLog('px_audit', "tự khoá #$uid $who: $n lần vi phạm luật kiểm duyệt trong {$cfg['ban_window_h']} giờ");
            if ($acc) ptNotify($acc, 'audit', 'Dịch vụ tạm khoá do vi phạm điều khoản', "Hệ thống ghi nhận $n lần truy cập nội dung bị cấm trong {$cfg['ban_window_h']} giờ qua nên đã tạm khoá dịch vụ. Hãy gửi ticket hỗ trợ nếu cần mở lại.");
            ptAdminTg("🚫 AuditGuard: đã khoá $who (#$uid) — $n lần vi phạm trong {$cfg['ban_window_h']} giờ (node {$node['name']})");
        } else {
            ptAdminTg("⚠️ AuditGuard: $who (#$uid) vi phạm luật kiểm duyệt $n lần trong {$cfg['ban_window_h']} giờ (node {$node['name']})");
        }
    }
}

/* ======================= 3. Báo cáo chuyên sâu ======================= */
function secReport(string $kind): array {
    $pdo = db();
    switch ($kind) {
        case 'monthly': return insMonthly((string)($_GET['month'] ?? ''));   // 2.47: báo cáo tháng
        case 'churn': return insChurn((int)($_GET['days'] ?? 7)) + ['winback' => insWinbackList(), 'remind' => ['title' => 'Gói dịch vụ của bạn sắp hết hạn', 'body' => 'Gia hạn ngay để không bị gián đoạn kết nối. Cần hỗ trợ chọn gói phù hợp, hãy trả lời tin này hoặc gửi ticket.']];   // 2.48
        case 'forecast': return insRevenue();   // 2.51: doanh thu & dự báo
        case 'apps': return insAppReport((int)($_GET['days'] ?? 7), (int)($_GET['node'] ?? 0));   // 2.52: lưu lượng theo ứng dụng
        case 'weekly': $w = insWeekly(); return ['cfg' => insWeeklyCfg(), 'preview' => insWeeklyText($w), 'data' => $w];   // 2.48
        case 'revenue': {   // theo tháng của 1 năm + tổng theo năm
            $year = max(2000, min(2100, (int)($_GET['year'] ?? gmdate('Y'))));
            $m = []; for ($i = 1; $i <= 12; $i++) $m[sprintf('%04d-%02d', $year, $i)] = ['topup' => 0, 'topups' => 0, 'sales' => 0, 'orders' => 0, 'signups' => 0, 'refund' => 0];
            $from = "$year-01-01 00:00:00"; $to = ($year + 1) . '-01-01 00:00:00';
            $q = function (string $sql) use ($pdo, $from, $to) { $s = $pdo->prepare($sql); $s->execute([$from, $to]); return $s->fetchAll(); };
            foreach ($q("SELECT paid_at AS t, paid FROM pt_topups WHERE status = 'paid' AND paid_at >= ? AND paid_at < ?") as $r) { $k = substr((string)$r['t'], 0, 7); if (isset($m[$k])) { $m[$k]['topup'] += (int)$r['paid']; $m[$k]['topups']++; } }
            foreach ($q('SELECT created_at AS t, paid FROM pt_orders WHERE created_at >= ? AND created_at < ?') as $r) { $k = substr((string)$r['t'], 0, 7); if (isset($m[$k])) { $m[$k]['sales'] += (int)$r['paid']; $m[$k]['orders']++; } }
            foreach ($q('SELECT created_at AS t FROM pt_accounts WHERE created_at >= ? AND created_at < ?') as $r) { $k = substr((string)$r['t'], 0, 7); if (isset($m[$k])) $m[$k]['signups']++; }
            $years = [];
            foreach ($pdo->query("SELECT paid_at AS t, paid FROM pt_topups WHERE status = 'paid' AND paid_at IS NOT NULL")->fetchAll() as $r) { $y = substr((string)$r['t'], 0, 4); $years[$y]['topup'] = ($years[$y]['topup'] ?? 0) + (int)$r['paid']; }
            foreach ($pdo->query('SELECT created_at AS t, paid FROM pt_orders')->fetchAll() as $r) { $y = substr((string)$r['t'], 0, 4); $years[$y]['sales'] = ($years[$y]['sales'] ?? 0) + (int)$r['paid']; $years[$y]['orders'] = ($years[$y]['orders'] ?? 0) + 1; }
            krsort($years);
            $plans = $q('SELECT plan_name AS name, COUNT(*) AS n, COALESCE(SUM(paid),0) AS total FROM pt_orders WHERE created_at >= ? AND created_at < ? GROUP BY plan_name ORDER BY total DESC LIMIT 10');
            return ['year' => $year, 'months' => array_map(fn($k, $v) => ['month' => $k] + $v, array_keys($m), $m),
                'years' => array_map(fn($y, $v) => ['year' => (int)$y, 'topup' => $v['topup'] ?? 0, 'sales' => $v['sales'] ?? 0, 'orders' => $v['orders'] ?? 0], array_keys($years), $years),
                'plans' => array_map(fn($r) => ['name' => $r['name'], 'n' => (int)$r['n'], 'total' => (int)$r['total']], $plans), 'currency' => ptCur(), 'decimals' => PT_DEC[ptCur()]];
        }
        case 'traffic': {   // 1 khách (hoặc toàn hệ thống): theo ngày (≤ 90) và theo giờ (≤ 7 ngày gần nhất)
            $uid = (int)($_GET['user_id'] ?? 0);
            if (!$uid && ($e = trim((string)($_GET['q'] ?? ''))) !== '') {
                $s = $pdo->prepare('SELECT px_user_id FROM pt_accounts WHERE email = ? AND px_user_id IS NOT NULL'); $s->execute([strtolower($e)]); $uid = (int)$s->fetchColumn();
                if (!$uid) { $s = $pdo->prepare('SELECT id FROM px_users WHERE name = ?'); $s->execute([$e]); $uid = (int)$s->fetchColumn(); }
                if (!$uid && preg_match('/^#?(\d+)$/D', $e, $mm)) $uid = (int)$mm[1];
                if (!$uid) fail('Không tìm thấy khách này.', 404);
            }
            $days = max(7, min(90, (int)($_GET['days'] ?? 30)));
            $from = gmdate('Y-m-d', time() - ($days - 1) * 86400); $hfrom = gmdate('Y-m-d H', time() - 7 * 86400 + 3600);
            $w = $uid ? ' AND user_id = ' . $uid : '';
            $rq = function_exists('opsHasReqs') && opsHasReqs() ? 'SUM(reqs)' : '0';   // 2.41: số request
            $ru = function_exists('opsHasReqsUdp') && opsHasReqsUdp() ? 'SUM(reqs_udp)' : '0';   // 2.45: phần UDP
            $d = []; for ($i = $days - 1; $i >= 0; $i--) $d[gmdate('Y-m-d', time() - $i * 86400)] = ['u' => 0, 'd' => 0, 'reqs' => 0, 'reqs_udp' => 0];
            foreach ($pdo->query("SELECT day, SUM(u) AS u, SUM(d) AS d, $rq AS reqs, $ru AS reqs_udp FROM px_stat WHERE day >= '$from'$w GROUP BY day")->fetchAll() as $r) { $k = substr((string)$r['day'], 0, 10); if (isset($d[$k])) $d[$k] = ['u' => (int)$r['u'], 'd' => (int)$r['d'], 'reqs' => (int)$r['reqs'], 'reqs_udp' => (int)$r['reqs_udp']]; }
            $h = []; for ($i = 7 * 24 - 1; $i >= 0; $i--) $h[gmdate('Y-m-d H', time() - $i * 3600)] = 0;
            try { foreach ($pdo->query("SELECT hour, SUM(u + d) AS t FROM px_stat_hour WHERE hour >= '$hfrom'$w GROUP BY hour")->fetchAll() as $r) if (isset($h[$r['hour']])) $h[$r['hour']] = (int)$r['t']; } catch (\Throwable $e) {}
            $heat = array_fill(0, 7, array_fill(0, 24, 0));   // [thứ (0 = CN)][giờ UTC] trong 7 ngày
            foreach ($h as $k => $v) { $ts = strtotime($k . ':00:00 UTC'); $heat[(int)gmdate('w', $ts)][(int)gmdate('G', $ts)] += $v; }
            $nodes = $pdo->query("SELECT s.node_id, n.name, SUM(s.u + s.d) AS t FROM px_stat s LEFT JOIN px_nodes n ON n.id = s.node_id WHERE s.day >= '$from'$w GROUP BY s.node_id, n.name ORDER BY t DESC LIMIT 15")->fetchAll();
            $user = null;
            if ($uid) {
                $s = $pdo->prepare('SELECT x.id, x.name, x.u, x.d, x.transfer_enable, x.enabled, a.email FROM px_users x LEFT JOIN pt_accounts a ON a.px_user_id = x.id WHERE x.id = ?'); $s->execute([$uid]); $r = $s->fetch();
                if (!$r) fail('Không tìm thấy khách này.', 404);
                $user = ['id' => (int)$r['id'], 'name' => $r['name'], 'email' => $r['email'], 'used' => (int)$r['u'] + (int)$r['d'], 'quota' => (int)$r['transfer_enable'], 'enabled' => (bool)$r['enabled']];
            }
            return ['user' => $user, 'days' => array_map(fn($k, $v) => ['day' => $k] + $v, array_keys($d), $d),
                'hours' => array_map(fn($k, $v) => ['hour' => $k, 't' => $v], array_keys($h), $h), 'heat' => $heat,
                'nodes' => array_map(fn($r) => ['id' => (int)$r['node_id'], 'name' => $r['name'] ?? ('#' . $r['node_id']), 't' => (int)$r['t']], $nodes)];
        }
        case 'rank': {   // xếp hạng node + khách dùng nhiều trong N ngày
            $days = max(1, min(90, (int)($_GET['days'] ?? 7)));
            $from = gmdate('Y-m-d', time() - ($days - 1) * 86400);
            $prev = gmdate('Y-m-d', time() - (2 * $days - 1) * 86400);
            $tot = (int)$pdo->query("SELECT COALESCE(SUM(u + d), 0) FROM px_stat WHERE day >= '$from'")->fetchColumn();
            $nodes = $pdo->query("SELECT s.node_id, n.name, n.type, SUM(s.u) AS u, SUM(s.d) AS d, COUNT(DISTINCT s.user_id) AS users FROM px_stat s LEFT JOIN px_nodes n ON n.id = s.node_id WHERE s.day >= '$from' GROUP BY s.node_id, n.name, n.type ORDER BY SUM(s.u + s.d) DESC LIMIT 30")->fetchAll();
            $pn = []; foreach ($pdo->query("SELECT node_id, SUM(u + d) AS t FROM px_stat WHERE day >= '$prev' AND day < '$from' GROUP BY node_id")->fetchAll() as $r) $pn[(int)$r['node_id']] = (int)$r['t'];
            $rq = function_exists('opsHasReqs') && opsHasReqs() ? 'SUM(s.reqs)' : '0';
            $ru = function_exists('opsHasReqsUdp') && opsHasReqsUdp() ? 'SUM(s.reqs_udp)' : '0';
            $users = $pdo->query("SELECT s.user_id, x.name, a.email, SUM(s.u) AS u, SUM(s.d) AS d, $rq AS reqs, $ru AS reqs_udp, COUNT(DISTINCT s.node_id) AS nodes FROM px_stat s LEFT JOIN px_users x ON x.id = s.user_id LEFT JOIN pt_accounts a ON a.px_user_id = s.user_id WHERE s.day >= '$from' GROUP BY s.user_id, x.name, a.email ORDER BY SUM(s.u + s.d) DESC LIMIT 50")->fetchAll();
            $avgU = (int)$pdo->query("SELECT COALESCE(AVG(t), 0) FROM (SELECT SUM(u + d) AS t FROM px_stat WHERE day >= '$from' GROUP BY user_id) z")->fetchColumn();
            return ['days' => $days, 'total' => $tot, 'avg_user' => $avgU,
                'nodes' => array_map(fn($r) => ['id' => (int)$r['node_id'], 'name' => $r['name'] ?? ('#' . $r['node_id']), 'type' => $r['type'], 'u' => (int)$r['u'], 'd' => (int)$r['d'], 'users' => (int)$r['users'], 'prev' => $pn[(int)$r['node_id']] ?? 0], $nodes),
                'users' => array_map(fn($r) => ['id' => (int)$r['user_id'], 'name' => $r['name'] ?? ('#' . $r['user_id']), 'email' => $r['email'], 'u' => (int)$r['u'], 'd' => (int)$r['d'], 'reqs' => (int)$r['reqs'], 'reqs_udp' => (int)$r['reqs_udp'], 'nodes' => (int)$r['nodes']], $users)];
        }
    }
    fail('Loại báo cáo không hợp lệ.');
}

/* ======================= Định tuyến quản trị admin_sec_* ======================= */
function secAdminRoute(string $action): never {
    requireAdmin();
    $pdo = db();
    switch ($action) {
    case 'admin_sec_me':   // quyền của admin đang đăng nhập (null = toàn quyền)
        session_write_close_compat();
        out(['perms' => secPermsOf(ptMe()), 'all' => SEC_PERMS]);
    case 'admin_sec_report':
        session_write_close_compat();
        out(secReport((string)($_GET['kind'] ?? 'revenue')));
    case 'admin_sec_report_csv': {   // 2.48: xuất CSV (khách / đơn hàng / lưu lượng)
        $kind = (string)($_GET['kind'] ?? ''); if (!isset(INS_CSV[$kind])) fail('Loại xuất không hợp lệ.');
        $perms = secPermsOf(ptMe()); if ($perms !== null && !in_array(INS_CSV[$kind], $perms, true)) fail('Bạn chưa được cấp quyền xuất dữ liệu này.', 403);
        $days = max(1, min(366, (int)($_GET['days'] ?? 30)));
        [$h, $rows] = insCsvRows($kind, $days);
        adminLog('export', "xuất CSV $kind" . ($kind === 'customers' ? '' : " $days ngày") . ' (' . count($rows) . ' dòng)');
        $res = new \Symfony\Component\HttpFoundation\Response(insCsv($h, $rows), 200, ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
        $res->headers->set('Content-Disposition', $res->headers->makeDisposition('attachment', "levals-$kind-" . gmdate('Ymd') . '.csv'));
        throw new \App\Core\ApiResponse($res);
    }
    case 'admin_sec_report_remind': {   // 2.48: nhắc gia hạn khách có nguy cơ rời
        requirePost(); $me = ptMe(); $perms = secPermsOf($me); if ($perms !== null && !in_array('customers', $perms, true)) fail('Bạn chưa được cấp quyền gửi thông báo cho khách.', 403);
        $in = input(); $title = trim(mb_substr((string)($in['title'] ?? ''), 0, 160)); $body = trim(mb_substr((string)($in['body'] ?? ''), 0, 2000));
        if ($title === '') fail('Cần tiêu đề thông báo.');
        $cp = !empty($in['coupon']) ? ['percent' => (int)($in['coupon_percent'] ?? 10), 'days' => (int)($in['coupon_days'] ?? 7)] : null;
        if ($cp && $perms !== null && !in_array('billing', $perms, true)) fail('Tạo mã giảm giá cần quyền thanh toán.', 403);
        out(['ok' => true] + insChurnRemind((array)($in['ids'] ?? []), $title, $body, (string)($me['email'] ?? 'admin'), $cp));
    }
    case 'admin_sec_push_info':   // 2.49: thông báo đẩy điện thoại cho admin
        session_write_close_compat(); $me = ptMe(); [, $pub] = insVapid();
        out(['public_key' => $pub, 'devices' => insPushMine($me)]);
    case 'admin_sec_push_sub':
        requirePost(); $me = ptMe(); out(insPushSubscribe($me, input()));
    case 'admin_sec_push_unsub':
        requirePost(); $me = ptMe(); insPushUnsubscribe($me, (string)(input()['endpoint'] ?? '')); out(['ok' => true, 'devices' => insPushMine($me)]);
    case 'admin_sec_push_test':
        requirePost(); $me = ptMe(); $n = insPushSend('Levals · thử thông báo', 'Thông báo đẩy đã hoạt động trên thiết bị này.', true, (string)$me['email']);
        if (!$n) fail('Chưa gửi được tới thiết bị nào — kiểm tra quyền thông báo của trình duyệt.');
        out(['ok' => true, 'sent' => $n, 'devices' => insPushMine($me)]);
    case 'admin_sec_report_weekly': {   // 2.48: cài đặt / gửi thử báo cáo tuần
        requirePost(); if (!vpnOwner()) fail('Chỉ chủ trang mới đổi được cài đặt này.', 403);
        $in = input();
        if (!empty($in['test'])) { if (!function_exists('ptAdminTg')) fail('Chưa cấu hình Telegram.'); ptAdminTg(insWeeklyText(insWeekly())); out(['ok' => true, 'cfg' => insWeeklyCfg()]); }
        setSetting('weekly_cfg', json_encode(['on' => !empty($in['on']), 'dow' => max(1, min(7, (int)($in['dow'] ?? 1))), 'hour' => max(0, min(23, (int)($in['hour'] ?? 1)))]));
        adminLog('ai', 'báo cáo tuần qua Telegram: ' . (!empty($in['on']) ? 'bật' : 'tắt'));
        out(['ok' => true, 'cfg' => insWeeklyCfg()]);
    }
    case 'admin_sec_audit':
        session_write_close_compat();
        $w = []; $args = [];
        if ($uid = (int)($_GET['user_id'] ?? 0)) { $w[] = 'l.user_id = ?'; $args[] = $uid; }
        if ($rid = (int)($_GET['rule_id'] ?? 0)) { $w[] = 'l.rule_id = ?'; $args[] = $rid; }
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $w[] = '(l.target LIKE ? OR a.email LIKE ? OR x.name LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%"); }
        $s = $pdo->prepare('SELECT l.*, x.name AS uname, a.email, n.name AS nname, r.name AS rname FROM px_audit_logs l LEFT JOIN px_users x ON x.id = l.user_id LEFT JOIN pt_accounts a ON a.px_user_id = l.user_id LEFT JOIN px_nodes n ON n.id = l.node_id LEFT JOIN px_audit_rules r ON r.id = l.rule_id'
            . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY l.id DESC LIMIT 300');
        $s->execute($args);
        $since = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
        $top = $pdo->prepare('SELECT l.user_id, x.name, a.email, x.enabled, COUNT(*) AS n FROM px_audit_logs l LEFT JOIN px_users x ON x.id = l.user_id LEFT JOIN pt_accounts a ON a.px_user_id = l.user_id WHERE l.created_at >= ? GROUP BY l.user_id, x.name, a.email, x.enabled ORDER BY n DESC LIMIT 10');
        $top->execute([$since]);
        // 2.55: trạng thái nhận diện lưu lượng (sniffing) — luật tên miền / giao thức phụ thuộc vào đây
        $sniffOff = [];
        foreach ($pdo->query('SELECT name, protocol_settings FROM px_nodes WHERE parent_id IS NULL AND disabled = 0')->fetchAll() as $nr) {
            $sm = (string)((json_decode((string)$nr['protocol_settings'], true) ?: [])['sniffing_mode'] ?? 'auto');
            if ($sm === 'off' || (!in_array($sm, ['on', 'route_only'], true) && !pxSniffing())) $sniffOff[] = $nr['name'];
        }
        out(['sniff' => ['global' => pxSniffing(), 'off_nodes' => array_slice($sniffOff, 0, 30), 'block_quic' => pxBlockQuic()],
            'rules' => array_map('secAuditRuleOut', $pdo->query('SELECT * FROM px_audit_rules ORDER BY id DESC')->fetchAll()), 'cfg' => secAuditCfg(),
            'logs' => array_map(fn($r) => ['id' => (int)$r['id'], 'user_id' => (int)$r['user_id'], 'user' => $r['email'] ?: ($r['uname'] ?? ('#' . $r['user_id'])), 'node' => $r['nname'] ?? ('#' . $r['node_id']),
                'rule' => $r['rname'] ?? ('#' . $r['rule_id']), 'rule_id' => (int)$r['rule_id'], 'target' => $r['target'], 'ip' => $r['ip'], 'blocked' => (bool)$r['blocked'], 'at' => iso($r['created_at'])], $s->fetchAll()),
            'top' => array_map(fn($r) => ['user_id' => (int)$r['user_id'], 'user' => $r['email'] ?: ($r['name'] ?? ('#' . $r['user_id'])), 'enabled' => (bool)$r['enabled'], 'n' => (int)$r['n']], $top->fetchAll())]);
    case 'admin_sec_audit_rule_save':
        requirePost(); $in = input();
        $kind = in_array($in['kind'] ?? '', ['domain', 'keyword', 'regex', 'ip', 'protocol'], true) ? (string)$in['kind'] : 'domain';   // 2.55: + IP / dải IP, giao thức (levals-node ≥ 0.54)
        $pat = trim(mb_substr((string)($in['pattern'] ?? ''), 0, 500));
        if ($pat === '') fail('Nhập mẫu cần chặn.');
        if ($kind === 'domain') { $pat = strtolower(trim(preg_replace('#^[a-z]+://#i', '', $pat), '/.* ')); if (!preg_match('/^[a-z0-9.-]+$/D', $pat)) fail('Tên miền không hợp lệ (vd: example.com — tự khớp cả tên miền con).'); }
        if ($kind === 'keyword') $pat = strtolower($pat);
        if ($kind === 'regex' && @preg_match('~' . str_replace('~', '\~', $pat) . '~i', '') === false) fail('Biểu thức chính quy không hợp lệ.');
        // 2.55: node dùng regex của Rust — không có nhìn trước / nhìn sau, tham chiếu ngược, nhóm nguyên tử (luật như vậy bị node bỏ qua)
        if ($kind === 'regex' && preg_match('/\(\?(?:[=!>]|<[=!])|\\\\[1-9]|\\\\k<|[*+?}]\+/', $pat)) fail('Node không hỗ trợ nhìn trước / nhìn sau (?= (?! (?<=, tham chiếu ngược \\1 hay nhóm nguyên tử (?> — viết lại biểu thức không dùng các cú pháp này.');
        if ($kind === 'ip') { $pat = trim($pat); [$ip, $bits] = array_pad(explode('/', $pat, 2), 2, null); $v6 = str_contains((string)$ip, ':');
            if (!filter_var($ip, FILTER_VALIDATE_IP) || ($bits !== null && (!ctype_digit($bits) || (int)$bits > ($v6 ? 128 : 32)))) fail('IP hoặc dải IP không hợp lệ (vd: 203.0.113.5 hoặc 10.0.0.0/8).'); }
        if ($kind === 'protocol') { $pat = strtolower(trim($pat)); if (!in_array($pat, ['bittorrent', 'tls', 'http', 'quic'], true)) fail('Giao thức: bittorrent, tls, http hoặc quic (quic cần levals-node ≥ 0.64).'); }
        $nodes = array_values(array_unique(array_filter(array_map('intval', is_array($in['node_ids'] ?? null) ? $in['node_ids'] : (preg_split('/[\s,]+/', (string)($in['node_ids'] ?? '')) ?: [])))));
        $vals = [lstr('name', 80) ?: $pat, $kind, $pat, ($in['action'] ?? '') === 'log' ? 'log' : 'block', $nodes ? json_encode($nodes) : null, empty($in['enabled']) && array_key_exists('enabled', $in) ? 0 : 1];
        if ($id = int_in('id')) $pdo->prepare('UPDATE px_audit_rules SET name = ?, kind = ?, pattern = ?, action = ?, node_ids = ?, enabled = ? WHERE id = ?')->execute([...$vals, $id]);
        else $pdo->prepare('INSERT INTO px_audit_rules (name, kind, pattern, action, node_ids, enabled, created_at) VALUES (?,?,?,?,?,?,?)')->execute([...$vals, lnow()]);
        adminLog('px_audit', ($id ? 'sửa' : 'thêm') . " luật kiểm duyệt $kind: $pat");
        out(['ok' => true]);
    case 'admin_sec_audit_rule_del':
        requirePost(); $id = int_in('id');
        $pdo->prepare('DELETE FROM px_audit_rules WHERE id = ?')->execute([$id]);
        adminLog('px_audit', "xoá luật kiểm duyệt #$id");
        out(['ok' => true]);
    case 'admin_sec_audit_cfg':
        requirePost(); $in = input();
        setSetting('px_audit_ban_hits', (string)max(0, min(100000, (int)($in['ban_hits'] ?? 0))));
        setSetting('px_audit_ban_window_h', (string)max(1, min(720, (int)($in['ban_window_h'] ?? 24))));
        setSetting('px_audit_ban_action', ($in['ban_action'] ?? '') === 'notify' ? 'notify' : 'disable');
        setSetting('px_audit_keep_days', (string)max(1, min(365, (int)($in['keep_days'] ?? 30))));
        adminLog('px_audit', 'lưu cài đặt tự khoá');
        out(['ok' => true, 'cfg' => secAuditCfg()]);
    case 'admin_sec_audit_clear':
        requirePost();
        $pdo->exec('DELETE FROM px_audit_logs'); $pdo->exec('UPDATE px_audit_rules SET hits = 0');
        adminLog('px_audit', 'xoá toàn bộ nhật ký vi phạm');
        out(['ok' => true]);
    case 'admin_sec_loginlog':
        session_write_close_compat();
        $w = []; $args = [];
        if ($aid = (int)($_GET['account_id'] ?? 0)) { $w[] = 'account_id = ?'; $args[] = $aid; }
        if (($q = trim((string)($_GET['q'] ?? ''))) !== '') { $w[] = '(email LIKE ? OR ip LIKE ?)'; array_push($args, "%$q%", "$q%"); }
        if (($_GET['only'] ?? '') === 'fail') $w[] = 'ok = 0';
        if (($_GET['only'] ?? '') === 'admin') $w[] = 'admin = 1';
        if (($_GET['only'] ?? '') === 'new') $w[] = 'new_place = 1';
        if (!vpnOwner()) $w[] = '(admin = 0 OR account_id = ' . (int)(ptMe()['id'] ?? 0) . ')';   // admin phụ không xem lịch sử của admin khác
        $s = $pdo->prepare('SELECT * FROM pt_login_log' . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY id DESC LIMIT 300'); $s->execute($args);
        $day = gmdate('Y-m-d H:i:s', time() - 86400);
        $sum = $pdo->prepare('SELECT SUM(ok) AS ok, SUM(1 - ok) AS bad, SUM(new_place) AS np FROM pt_login_log WHERE created_at >= ?'); $sum->execute([$day]); $sm = $sum->fetch() ?: [];
        out(['items' => array_map('secLoginRow', $s->fetchAll()), 'day' => ['ok' => (int)($sm['ok'] ?? 0), 'fail' => (int)($sm['bad'] ?? 0), 'new_place' => (int)($sm['np'] ?? 0)]]);
    case 'admin_sec_perms_get':   // quyền hiện tại của một admin (chỉ chủ trang thấy / sửa được)
        session_write_close_compat();
        if (!vpnOwner()) out(['owner' => false]);
        $a = ptAcc((int)($_GET['id'] ?? 0)); if (!$a) fail('Không có tài khoản này.', 404);
        out(['owner' => true, 'is_owner' => vpnOwner($a), 'perms' => ($a['admin_perms'] ?? null) === null ? null : (json_decode((string)$a['admin_perms'], true) ?: []), 'all' => SEC_PERMS]);
    case 'admin_sec_perms':   // chủ trang đặt quyền cho một admin phụ (perms = null → toàn quyền)
        requirePost(); $in = input();
        $a = ptAcc(int_in('id')); if (!$a) fail('Không có tài khoản này.', 404);
        if (($a['role'] ?? '') !== 'admin') fail('Chỉ đặt quyền cho tài khoản quản trị.');
        if (vpnOwner($a)) fail('Chủ trang luôn có toàn quyền.');
        $p = $in['perms'] ?? null;
        $val = is_array($p) ? json_encode(array_values(array_intersect(SEC_PERMS, array_map('strval', $p)))) : null;
        if ($val === '[]') fail('Chọn ít nhất một quyền (hoặc chọn Toàn quyền).');
        $pdo->prepare('UPDATE pt_accounts SET admin_perms = ? WHERE id = ?')->execute([$val, $a['id']]);
        adminLog('portal', "phân quyền {$a['email']}: " . ($val ?? 'toàn quyền'));
        out(['ok' => true, 'perms' => $val === null ? null : json_decode($val, true)]);
    }
    fail('Không có chức năng này.', 404);
}

/** Dọn dữ liệu cũ (gọi trong pxTick) */
function secTickPrune(): void {
    try {
        db()->prepare('DELETE FROM px_stat_hour WHERE hour < ?')->execute([gmdate('Y-m-d H', time() - 35 * 86400)]);
        db()->prepare('DELETE FROM px_audit_logs WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - secAuditCfg()['keep_days'] * 86400)]);
        db()->prepare('DELETE FROM pt_login_log WHERE created_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 180 * 86400)]);
    } catch (\Throwable $e) { /* bảng chưa migrate */ }
}

/* ======================= 5. Tạm ngưng khách theo thời gian (Levals PauseKit™) ======================= */
const SEC_SUSP_UNITS = ['second' => 'giây', 'minute' => 'phút', 'hour' => 'giờ', 'day' => 'ngày', 'week' => 'tuần', 'month' => 'tháng', 'year' => 'năm'];

/** Thời điểm hết tạm ngưng (UTC timestamp) từ yêu cầu: {amount, unit} | {until: ISO} | {forever: true}. null = vô thời hạn */
function secSuspendUntil(array $in, ?int $from = null): ?int {
    $from ??= time();
    if (!empty($in['forever'])) return null;
    if (!empty($in['until'])) {
        $t = strtotime((string)$in['until']);
        if ($t === false) fail('Thời điểm mở lại không hợp lệ.');
        if ($t <= time() + 5) fail('Thời điểm mở lại phải ở tương lai.');
        if ($t > time() + 100 * 366 * 86400) fail('Tối đa 100 năm.');
        return $t;
    }
    $n = (int)($in['amount'] ?? 0); $unit = (string)($in['unit'] ?? '');
    if ($n <= 0 || !isset(SEC_SUSP_UNITS[$unit])) fail('Nhập thời gian tạm ngưng (số lượng và đơn vị).');
    $max = ['second' => 3153600000, 'minute' => 52560000, 'hour' => 876000, 'day' => 36500, 'week' => 5215, 'month' => 1200, 'year' => 100][$unit];
    if ($n > $max) fail('Tối đa 100 năm.');
    $d = (new \DateTimeImmutable('@' . $from))->modify("+$n $unit");   // tháng / năm theo lịch (31/1 + 1 tháng → 3/3 như PHP)
    return $d->getTimestamp();
}
function secSuspText(?string $until): string {
    return $until ? 'đến ' . gmdate('H:i:s d/m/Y', strtotime($until . ' UTC')) . ' (UTC)' : 'cho đến khi quản trị viên mở lại';
}
/** Proxy của người dùng này có đang bị tạm ngưng không (dùng cho trang đăng ký) */
function secSuspendedPx(int $pxUid): bool {
    if (setting('pt_susp_any', '0') !== '1' || $pxUid <= 0) return false;
    try { $s = db()->prepare('SELECT 1 FROM pt_accounts WHERE px_user_id = ? AND susp_since IS NOT NULL'); $s->execute([$pxUid]); return (bool)$s->fetchColumn(); } catch (\Throwable $e) { return false; }
}
/** Điều kiện SQL loại người dùng proxy đang tạm ngưng khỏi danh sách gửi node (rỗng khi không ai bị tạm ngưng) */
function secSuspendSqlExclude(string $col = 'id'): string {
    return setting('pt_susp_any', '0') === '1' ? " AND $col NOT IN (SELECT px_user_id FROM pt_accounts WHERE susp_since IS NOT NULL AND px_user_id IS NOT NULL)" : '';
}
function secSuspendFlagSync(): void {
    try { $n = (int)db()->query('SELECT COUNT(*) FROM pt_accounts WHERE susp_since IS NOT NULL')->fetchColumn(); } catch (\Throwable $e) { return; }
    $v = $n > 0 ? '1' : '0';
    if (setting('pt_susp_any', '0') !== $v) setSetting('pt_susp_any', $v);
}
/**
 * Tạm ngưng một khách. mode: service = chỉ ngưng proxy (khách vẫn đăng nhập, nạp tiền, gửi ticket); account = khoá cả đăng nhập.
 * Đang tạm ngưng mà tạm ngưng lại → thay bằng lần mới (giữ mốc bắt đầu cũ để bù thời gian đúng).
 */
function secSuspend(array $a, ?int $until, string $mode, string $reason, string $note, bool $notify, bool $comp, string $by): void {
    if (($a['role'] ?? '') === 'admin' && vpnOwner($a)) fail('Không tạm ngưng được chủ trang.');
    if (($a['status'] ?? '') === 'banned') fail('Tài khoản đang bị khoá vĩnh viễn — mở khoá trước.');
    $mode = $mode === 'account' ? 'account' : 'service';
    $pdo = db(); $now = lnow(); $u = $until ? gmdate('Y-m-d H:i:s', $until) : null;
    $since = ($a['susp_since'] ?? null) ?: $now;
    if (!empty($a['susp_id'])) $pdo->prepare('UPDATE pt_suspensions SET ended_at = ?, ended_by = ? WHERE id = ? AND ended_at IS NULL')->execute([$now, 'thay bằng lần mới · ' . $by, $a['susp_id']]);
    $pdo->prepare('INSERT INTO pt_suspensions (account_id, mode, reason, note, started_at, until_at, by_who, compensate) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$a['id'], $mode, $reason ?: null, $note ?: null, $now, $u, mb_substr($by, 0, 190), $comp ? 1 : 0]);
    $sid = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE pt_accounts SET susp_since = ?, susp_until = ?, susp_mode = ?, susp_reason = ?, susp_id = ?, susp_comp = ? WHERE id = ?')
        ->execute([$since, $u, $mode, $reason ?: null, $sid, $comp ? 1 : 0, $a['id']]);
    if ($mode === 'account') {
        $pdo->prepare("UPDATE pt_accounts SET status = 'suspended' WHERE id = ? AND status = 'active'")->execute([$a['id']]);
        $pdo->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL')->execute([$now, $a['id']]);
    } elseif (($a['status'] ?? '') === 'suspended') {
        $pdo->prepare("UPDATE pt_accounts SET status = 'active' WHERE id = ?")->execute([$a['id']]);   // đổi từ khoá đăng nhập → chỉ ngưng proxy
    }
    if ($a['px_user_id']) $pdo->prepare('UPDATE px_users SET updated_at = ? WHERE id = ?')->execute([$now, $a['px_user_id']]);
    setSetting('pt_susp_any', '1');
    if (function_exists('pxUsersBump')) pxUsersBump();
    adminLog('suspend', "tạm ngưng {$a['email']} " . ($mode === 'account' ? '(khoá cả đăng nhập) ' : '') . secSuspText($u) . ($reason ? " · $reason" : ''));
    if ($notify) ptNotify($a, 'suspend', $mode === 'account' ? 'Tài khoản tạm ngưng' : 'Dịch vụ tạm ngưng',
        'Dịch vụ của bạn tạm ngưng ' . secSuspText($u) . '.' . ($reason ? "\nLý do: $reason" : '') . ($comp ? "\nThời gian tạm ngưng sẽ được cộng bù vào hạn gói khi mở lại." : '') . "\n\nCần hỗ trợ, hãy gửi ticket.", true, true);
}
/** Mở lại khách đang tạm ngưng ($auto = hết giờ tự mở). Trả số giây đã bù vào hạn gói. */
function secResume(array $a, string $by, bool $auto = false, bool $notify = true): int {
    if (empty($a['susp_since'])) return 0;
    $pdo = db(); $now = lnow(); $bonus = 0;
    // Giữ chỗ nguyên tử: nhiều node kéo danh sách cùng lúc đúng giờ hết hạn → chỉ một lần mở được chạy
    // (trước đây hạn gói có thể bị bù hai lần và khách nhận hai thông báo)
    $c = $pdo->prepare('UPDATE pt_accounts SET susp_since = NULL WHERE id = ? AND susp_since = ?');
    $c->execute([$a['id'], $a['susp_since']]);
    if ($c->rowCount() !== 1) return 0;
    if ((int)($a['susp_comp'] ?? 0) && $a['px_user_id']) {
        $bonus = max(0, strtotime($now . ' UTC') - strtotime($a['susp_since'] . ' UTC'));
        $e = $pdo->prepare('SELECT expired_at FROM px_users WHERE id = ?'); $e->execute([$a['px_user_id']]); $exp = $e->fetchColumn();
        if ($bonus > 0 && $exp) $pdo->prepare('UPDATE px_users SET expired_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', strtotime($exp . ' UTC') + $bonus), $a['px_user_id']]);
        else $bonus = 0;
    }
    if (!empty($a['susp_id'])) $pdo->prepare('UPDATE pt_suspensions SET ended_at = ?, ended_by = ? WHERE id = ? AND ended_at IS NULL')->execute([$now, $auto ? 'tự động (hết thời gian)' : mb_substr($by, 0, 190), $a['susp_id']]);
    $pdo->prepare("UPDATE pt_accounts SET susp_since = NULL, susp_until = NULL, susp_mode = NULL, susp_reason = NULL, susp_id = NULL, susp_comp = 0, status = CASE WHEN status = 'suspended' THEN 'active' ELSE status END WHERE id = ?")->execute([$a['id']]);
    if ($a['px_user_id']) $pdo->prepare('UPDATE px_users SET updated_at = ? WHERE id = ?')->execute([$now, $a['px_user_id']]);
    secSuspendFlagSync();
    if (function_exists('pxUsersBump')) pxUsersBump();
    if (!$auto) adminLog('suspend', "mở lại {$a['email']}" . ($bonus ? ' · bù ' . secDur($bonus) : ''));
    if ($notify) ptNotify($a, 'suspend', 'Dịch vụ đã hoạt động lại', 'Dịch vụ của bạn đã được mở lại' . ($bonus ? ', hạn gói được cộng thêm ' . secDur($bonus) : '') . '. Cảm ơn bạn đã kiên nhẫn.', true, true);
    return $bonus;
}
function secDur(int $s): string {
    $p = []; foreach ([86400 => 'ngày', 3600 => 'giờ', 60 => 'phút', 1 => 'giây'] as $k => $t) { if ($s >= $k) { $p[] = intdiv($s, $k) . " $t"; $s %= $k; } if (count($p) === 2) break; }
    return $p ? implode(' ', $p) : '0 giây';
}
/** Tự mở các khách hết thời gian tạm ngưng (vpnTick mỗi phút + khi node kéo danh sách + khi khách đăng nhập) */
function secSuspendSweep(int $accountId = 0): int {
    if (setting('pt_susp_any', '0') !== '1') return 0;
    try {
        $s = db()->prepare('SELECT * FROM pt_accounts WHERE susp_since IS NOT NULL AND susp_until IS NOT NULL AND susp_until <= ?' . ($accountId ? ' AND id = ' . $accountId : '') . ' LIMIT 500');
        $s->execute([lnow()]); $n = 0;
        foreach ($s->fetchAll() as $a) { secResume($a, 'auto', true); $n++; }
        return $n;
    } catch (\Throwable $e) { error_log('[vpn] suspend sweep ' . $e->getMessage()); return 0; }
}
/** Thao tác của admin (admin_pt_account op = suspend / resume, và thao tác hàng loạt) */
function secSuspendOp(array $a, array $in, string $me): array {
    secSuspend($a, secSuspendUntil($in), (string)($in['mode'] ?? 'service'), trim(mb_substr((string)($in['reason'] ?? ''), 0, 200)), trim(mb_substr((string)($in['note'] ?? ''), 0, 300)),
        !array_key_exists('notify', $in) || !empty($in['notify']), !empty($in['compensate']), $me);
    return ['ok' => true];
}
function secSuspendOut(array $a): ?array {
    if (empty($a['susp_since'])) return null;
    if (!empty($a['susp_until']) && strtotime($a['susp_until'] . ' UTC') <= strtotime(lnow() . ' UTC') && secSuspendSweep((int)$a['id'])) return null;   // hết giờ → mở ngay khi có người xem
    return ['mode' => $a['susp_mode'] ?: 'service', 'since' => iso($a['susp_since']), 'until' => iso($a['susp_until']), 'reason' => $a['susp_reason'], 'compensate' => (bool)$a['susp_comp']];
}
function secSuspendHistory(int $accountId): array {
    try { $s = db()->prepare('SELECT * FROM pt_suspensions WHERE account_id = ? ORDER BY id DESC LIMIT 30'); $s->execute([$accountId]); } catch (\Throwable $e) { return []; }
    return array_map(fn($r) => ['id' => (int)$r['id'], 'mode' => $r['mode'], 'reason' => $r['reason'], 'note' => $r['note'], 'started_at' => iso($r['started_at']), 'until' => iso($r['until_at']),
        'ended_at' => iso($r['ended_at']), 'by' => $r['by_who'], 'ended_by' => $r['ended_by'], 'compensate' => (bool)$r['compensate']], $s->fetchAll());
}
