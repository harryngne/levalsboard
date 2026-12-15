<?php
/* 11.44 · Quản lý khách hàng như Xboard Admin → Người dùng:
 * lọc / sắp xếp, sửa toàn bộ thông tin (email, mật khẩu, người mời, số dư, hoa hồng, lưu lượng u/d/tổng, tốc độ, thiết bị, hạn, gói, nhóm, chiết khấu riêng, ghi chú),
 * đặt lại UUID + link đăng ký, thiết bị đang online, đơn hàng / người được mời / lưu lượng theo ngày, thao tác hàng loạt (khoá, mở khoá, gửi thông báo, đặt lại lưu lượng). */

/** IP đang online theo px_user_id (giống pxUsersOut) */
function ptAliveMap(): array {
    $alive = [];
    $since = gmdate('Y-m-d H:i:s', time() - 3 * pxIntervals()['push_interval'] - 60);
    $s = db()->prepare('SELECT user_id, ips FROM px_alive WHERE at > ?'); $s->execute([$since]);
    foreach ($s->fetchAll() as $r) foreach (pxJ($r['ips'], []) as $ip) $alive[(int)$r['user_id']][(string)$ip] = 1;
    return array_map('array_keys', $alive);
}

/** Điều kiện lọc dùng chung cho danh sách / xuất CSV / thao tác hàng loạt */
function ptAccFilter(array $f): array {
    $w = []; $args = [];
    $q = trim((string)($f['q'] ?? ''));
    if ($q !== '') {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f-]{27}$/iD', $q)) { $w[] = 'u.uuid = ?'; $args[] = strtolower($q); }
        elseif (preg_match('/^[0-9a-f]{32}$/iD', $q)) { $w[] = 'u.token = ?'; $args[] = strtolower($q); }
        else { $w[] = '(a.email LIKE ? OR a.id = ? OR a.remarks LIKE ?)'; array_push($args, '%' . $q . '%', (int)$q, '%' . $q . '%'); }
    }
    $plan = (string)($f['plan'] ?? '');
    if ($plan === 'none') $w[] = 'a.plan_id IS NULL'; elseif ((int)$plan > 0) { $w[] = 'a.plan_id = ?'; $args[] = (int)$plan; }
    $grp = (string)($f['group'] ?? '');
    if ($grp === 'none') $w[] = 'u.group_id IS NULL'; elseif ((int)$grp > 0) { $w[] = 'u.group_id = ?'; $args[] = (int)$grp; }
    $now = lnow();
    switch ((string)($f['status'] ?? '')) {
        case 'banned': $w[] = "a.status <> 'active' AND a.status <> 'suspended'"; break;
        case 'suspended': $w[] = 'a.susp_since IS NOT NULL'; break;   // 2.37
        case 'active': $w[] = "a.status = 'active'"; break;
        case 'valid': $w[] = "a.status = 'active' AND a.plan_id IS NOT NULL AND (u.expired_at IS NULL OR u.expired_at > ?) AND (u.transfer_enable = 0 OR u.u + u.d < u.transfer_enable)"; $args[] = $now; break;
        case 'expired': $w[] = 'a.plan_id IS NOT NULL AND u.expired_at IS NOT NULL AND u.expired_at <= ?'; $args[] = $now; break;
        case 'over': $w[] = 'u.transfer_enable > 0 AND u.u + u.d >= u.transfer_enable'; break;
        case 'online':
            $ids = array_keys(ptAliveMap()); $w[] = $ids ? 'a.px_user_id IN (' . implode(',', array_map('intval', $ids)) . ')' : '1 = 0'; break;
        case 'expiring': $w[] = 'u.expired_at > ? AND u.expired_at <= ?'; array_push($args, $now, gmdate('Y-m-d H:i:s', time() + 7 * 86400)); break;
    }
    $role = (string)($f['role'] ?? ''); if (in_array($role, ['user', 'staff', 'admin', 'agent'], true)) { $w[] = 'a.role = ?'; $args[] = $role; }
    if ((int)($f['parent'] ?? 0) > 0) { $w[] = 'a.parent_id = ?'; $args[] = (int)$f['parent']; }
    if (!empty($f['ids']) && is_array($f['ids'])) { $ids = array_values(array_filter(array_map('intval', $f['ids']))); $w[] = $ids ? 'a.id IN (' . implode(',', $ids) . ')' : '1 = 0'; }
    return [$w ? 'WHERE ' . implode(' AND ', $w) : '', $args];
}
const PT_ACC_FROM = 'FROM pt_accounts a LEFT JOIN px_users u ON u.id = a.px_user_id LEFT JOIN pt_plans p ON p.id = a.plan_id LEFT JOIN px_groups g ON g.id = u.group_id LEFT JOIN pt_accounts i ON i.id = a.invited_by LEFT JOIN pt_accounts pa ON pa.id = a.parent_id';
const PT_ACC_COLS = 'a.*, u.expired_at AS u_exp, u.transfer_enable AS u_te, u.u AS u_u, u.d AS u_d, u.token AS u_tok, u.uuid AS u_uuid, u.reset_day AS u_rd, u.reset_month AS u_rm, u.addon AS u_addon,
    u.last_reset_at AS u_lr, u.reset_count AS u_rc, u.speed_limit AS u_speed, u.device_limit AS u_dev, u.tcp_limit AS u_tcp, u.group_id AS u_gid, u.last_online_at AS u_lo, p.name AS plan_name, g.name AS group_name, i.email AS inviter, pa.email AS parent_email, (SELECT COUNT(*) FROM pt_accounts ch WHERE ch.parent_id = a.id) AS kids';

function ptAccAdminOut(array $r, array $alive): array {
    $pid = $r['px_user_id'] === null ? null : (int)$r['px_user_id']; $ips = $pid ? ($alive[$pid] ?? []) : [];
    return ['id' => (int)$r['id'], 'email' => $r['email'], 'balance' => (int)$r['balance'], 'commission' => (int)$r['commission'],
        'comm_rate' => $r['comm_rate'] === null ? null : (int)$r['comm_rate'], 'comm_type' => (int)($r['comm_type'] ?? 0), 'comm_check' => (int)($r['comm_check'] ?? 0), 'parent_id' => ($r['parent_id'] ?? null) === null ? null : (int)$r['parent_id'], 'parent' => $r['parent_email'] ?? null, 'children' => (int)($r['kids'] ?? 0), 'discount' => ($r['discount'] ?? null) === null ? null : (int)$r['discount'], 'remarks' => $r['remarks'] ?? null,
        'plan_id' => $r['plan_id'] === null ? null : (int)$r['plan_id'], 'plan' => $r['plan_name'], 'expired_at' => iso($r['u_exp']),
        'transfer' => (int)$r['u_te'], 'u' => (int)$r['u_u'], 'd' => (int)$r['u_d'], 'used' => (int)$r['u_u'] + (int)$r['u_d'],
        'speed_limit' => (int)($r['u_speed'] ?? 0), 'device_limit' => (int)($r['u_dev'] ?? 0), 'tcp_limit' => (int)($r['u_tcp'] ?? 0), 'group_id' => $r['u_gid'] === null ? null : (int)$r['u_gid'], 'group' => $r['group_name'],
        'online' => count($ips), 'ips' => $ips, 'last_online_at' => iso($r['u_lo'] ?? null),
        'uuid' => $r['u_uuid'] ?? null, 'sub' => !empty($r['u_tok']) ? pxSubUrl($r['u_tok']) : null,
        'status' => $r['status'], 'ban_reason' => $r['ban_reason'], 'suspension' => function_exists('secSuspendOut') ? secSuspendOut($r) : null, 'inviter' => $r['inviter'], 'telegram' => (bool)$r['tg_id'],
        'google' => (bool)$r['google_sub'], 'auto_renew' => (bool)$r['auto_renew'], 'withdraw_lock' => (bool)($r['withdraw_lock'] ?? false), 'role' => $r['role'] ?? 'user', 'agent_disc' => ($r['agent_disc'] ?? null) === null ? null : (int)$r['agent_disc'], 'reg_ip' => $r['reg_ip'] ?? null,
        'reset_day' => (int)($r['u_rd'] ?? 0), 'reset_month' => (int)($r['u_rm'] ?? 0), 'addon' => (int)($r['u_addon'] ?? 0),
        'reset_count' => (int)($r['u_rc'] ?? 0), 'next_reset' => $r['u_rd'] ? pxNextReset(['reset_day' => $r['u_rd'], 'reset_month' => $r['u_rm'], 'last_reset_at' => $r['u_lr']]) : null, 'px_user_id' => $pid,
        'last_login_at' => iso($r['last_login_at']), 'created_at' => iso($r['created_at'])];
}

function ptUsersAdminRoute(string $action, string $me): void {
    switch ($action) {
    case 'admin_pt_accounts':
        session_write_close_compat();
        $page = max(1, (int)($_GET['page'] ?? 1)); $per = (int)($_GET['per'] ?? 30); if (!in_array($per, [10, 20, 30, 50, 100], true)) $per = 30;
        [$wh, $args] = ptAccFilter($_GET);
        $SORT = ['id' => 'a.id', 'balance' => 'a.balance', 'commission' => 'a.commission', 'used' => '(COALESCE(u.u,0) + COALESCE(u.d,0))', 'transfer' => 'u.transfer_enable',
            'expired_at' => 'u.expired_at', 'created_at' => 'a.created_at', 'last_login_at' => 'a.last_login_at', 'email' => 'a.email'];
        $sort = $SORT[(string)($_GET['sort'] ?? 'id')] ?? 'a.id'; $dir = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
        $c = db()->prepare('SELECT COUNT(*) ' . PT_ACC_FROM . " $wh"); $c->execute($args);
        $s = db()->prepare('SELECT ' . PT_ACC_COLS . ' ' . PT_ACC_FROM . " $wh ORDER BY $sort $dir, a.id DESC LIMIT $per OFFSET " . (($page - 1) * $per)); $s->execute($args);
        $alive = ptAliveMap();
        out(['total' => (int)$c->fetchColumn(), 'per' => $per, 'accounts' => array_map(fn($r) => ptAccAdminOut($r, $alive), $s->fetchAll())]);

    case 'admin_pt_accounts_export':   // 11.28 → 11.44: xuất theo bộ lọc đang chọn
        session_write_close_compat();
        [$wh, $args] = ptAccFilter($_GET);
        $s = db()->prepare('SELECT ' . PT_ACC_COLS . ' ' . PT_ACC_FROM . " $wh ORDER BY a.id LIMIT 20000"); $s->execute($args); $rows = $s->fetchAll();
        adminLog('portal', 'xuất CSV ' . count($rows) . ' khách');
        $alive = ptAliveMap();
        out(['rows' => array_map(fn($r) => ptAccAdminOut($r, $alive), $rows)]);

    case 'admin_pt_account_detail':   // đơn hàng, người được mời, lưu lượng 30 ngày, thiết bị online
        session_write_close_compat(); $a = ptAcc((int)($_GET['id'] ?? 0)); if (!$a) fail('Không có tài khoản này.', 404);
        $o = db()->prepare('SELECT * FROM pt_orders WHERE account_id = ? ORDER BY id DESC LIMIT 100'); $o->execute([$a['id']]);
        $iv = db()->prepare('SELECT a.id, a.email, a.plan_id, a.created_at, p.name AS plan FROM pt_accounts a LEFT JOIN pt_plans p ON p.id = a.plan_id WHERE a.invited_by = ? ORDER BY a.id DESC LIMIT 200'); $iv->execute([$a['id']]);
        $traffic = []; $alive = [];
        if ($a['px_user_id']) {
            $t = db()->prepare('SELECT s.day, s.node_id, n.name AS node, SUM(s.u) AS u, SUM(s.d) AS d' . (function_exists('opsHasReqs') && opsHasReqs() ? ', SUM(s.reqs) AS reqs' : ', 0 AS reqs') . (function_exists('opsHasReqsUdp') && opsHasReqsUdp() ? ', SUM(s.reqs_udp) AS reqs_udp' : ', 0 AS reqs_udp') . ' FROM px_stat s LEFT JOIN px_nodes n ON n.id = s.node_id WHERE s.user_id = ? AND s.day >= ? GROUP BY s.day, s.node_id, n.name ORDER BY s.day DESC, d DESC');
            $t->execute([$a['px_user_id'], gmdate('Y-m-d', time() - 30 * 86400)]);
            $traffic = array_map(fn($r) => ['day' => $r['day'], 'node' => $r['node'] ?? ('#' . $r['node_id']), 'u' => (int)$r['u'], 'd' => (int)$r['d'], 'reqs' => (int)$r['reqs'], 'reqs_udp' => (int)$r['reqs_udp']], $t->fetchAll());
            $since = gmdate('Y-m-d H:i:s', time() - 3 * pxIntervals()['push_interval'] - 60);
            $al = db()->prepare('SELECT a.node_id, a.ips, a.at, n.name FROM px_alive a LEFT JOIN px_nodes n ON n.id = a.node_id WHERE a.user_id = ? AND a.at > ?'); $al->execute([$a['px_user_id'], $since]);
            foreach ($al->fetchAll() as $r) foreach (pxJ($r['ips'], []) as $ip) $alive[] = ['ip' => (string)$ip, 'node' => $r['name'] ?? ('#' . $r['node_id']), 'at' => iso($r['at'])];
        }
        out(['suspensions' => function_exists('secSuspendHistory') ? secSuspendHistory((int)$a['id']) : [], 'orders' => array_map(fn($x) => ['id' => (int)$x['id'], 'trade_no' => $x['trade_no'], 'plan' => $x['plan_name'], 'period' => $x['period'], 'kind' => $x['kind'], 'price' => (int)$x['price'],
                'paid' => (int)$x['paid'], 'discount' => (int)($x['discount'] ?? 0), 'created_at' => iso($x['created_at'])], $o->fetchAll()),
            'invitees' => array_map(fn($x) => ['id' => (int)$x['id'], 'email' => $x['email'], 'plan' => $x['plan'], 'created_at' => iso($x['created_at'])], $iv->fetchAll()),
            'children' => ptChildrenOut((int)$a['id']), 'comms' => ptCommsOf((int)$a['id']),
            'traffic' => $traffic, 'alive' => $alive, 'devices' => ($pu = ptPx($a)) ? pxDevicesOut($pu) : null]);

    case 'admin_pt_comms':   // hoa hồng: chờ duyệt / đã cộng / đã huỷ (như commission_status của Xboard)
        session_write_close_compat();
        $st = (string)($_GET['status'] ?? 'pending'); $q = trim((string)($_GET['q'] ?? '')); $page = max(1, (int)($_GET['page'] ?? 1)); $per = 30;
        $w = []; $args = [];
        if (in_array($st, ['pending', 'done', 'cancelled'], true)) { $w[] = 'c.status = ?'; $args[] = $st; }
        if ($q !== '') { $w[] = '(a.email LIKE ? OR f.email LIKE ?)'; array_push($args, "%$q%", "%$q%"); }
        $wh = $w ? 'WHERE ' . implode(' AND ', $w) : '';
        $from = "FROM pt_comm_log c LEFT JOIN pt_accounts a ON a.id = c.account_id LEFT JOIN pt_accounts f ON f.id = c.from_id LEFT JOIN pt_orders o ON (o.id = c.order_id AND COALESCE(c.order_kind, 'plan') = 'plan') LEFT JOIN pt_shop_orders so ON (so.id = c.order_id AND c.order_kind = 'shop') $wh";
        $t = db()->prepare("SELECT COUNT(*), COALESCE(SUM(c.amount), 0) $from"); $t->execute($args); [$total, $sum] = $t->fetch(PDO::FETCH_NUM);
        $s = db()->prepare("SELECT c.*, a.email, a.comm_check, f.email AS from_email, COALESCE(o.trade_no, so.trade_no) AS trade_no, COALESCE(o.paid, so.total) AS order_paid $from ORDER BY c.id DESC LIMIT $per OFFSET " . (($page - 1) * $per)); $s->execute($args);
        out(['total' => (int)$total, 'sum' => (int)$sum, 'per' => $per, 'manual' => ptCfg('pt_comm_manual') === '1', 'items' => array_map('ptCommOut', $s->fetchAll())]);

    case 'admin_pt_comms_review':
        requirePost(); $in = input(); $ok = 0;
        $approve = ($in['action'] ?? '') === 'approve'; $note = trim(mb_substr((string)($in['note'] ?? ''), 0, 200));
        foreach (array_slice(array_values(array_filter(array_map('intval', (array)($in['ids'] ?? [])))), 0, 500) as $id) if (ptCommReview($id, $approve, $me, $note)) $ok++;
        adminLog('pt_comm_review', ($approve ? 'duyệt ' : 'từ chối ') . $ok . ' khoản hoa hồng');
        out(['ok' => true, 'n' => $ok]);

    case 'admin_pt_accounts_bulk':   // như Xboard ban / sendMail theo "đã chọn" hoặc "theo bộ lọc"
        requirePost(); $in = input(); $op = (string)($in['op'] ?? '');
        $f = (array)($in['filter'] ?? []); if (($in['scope'] ?? '') === 'selected') { $f = ['ids' => (array)($in['ids'] ?? [])]; if (!$f['ids']) fail('Chưa chọn khách nào.'); }
        [$wh, $args] = ptAccFilter($f);
        $s = db()->prepare('SELECT a.* ' . PT_ACC_FROM . " $wh LIMIT 5000"); $s->execute($args); $rows = $s->fetchAll();
        // admin cổng khách không đụng tài khoản quản trị
        if (!ptOwner()) $rows = array_values(array_filter($rows, fn($a) => ($a['role'] ?? 'user') !== 'admin'));
        $n = 0;
        foreach ($rows as $a) {
            switch ($op) {
                case 'ban':
                    if ($a['status'] !== 'active') break;
                    db()->prepare("UPDATE pt_accounts SET status = 'banned', ban_reason = ? WHERE id = ?")->execute([lstr('reason', 200) ?: null, $a['id']]);
                    db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL')->execute([lnow(), $a['id']]);
                    if ($a['px_user_id']) db()->prepare('UPDATE px_users SET enabled = 0 WHERE id = ?')->execute([$a['px_user_id']]);
                    ptCommCancel((int)$a['id']); $n++; break;
                case 'suspend': secSuspendOp($a, $in, $me); $n++; break;   // 2.37
                case 'resume': if (!empty($a['susp_since'])) { secResume($a, $me, false, !array_key_exists('notify', $in) || !empty($in['notify'])); $n++; } break;
                case 'unban':
                    if (!empty($a['susp_since'])) { secResume($a, $me); $n++; break; }
                    if ($a['status'] === 'active') break;
                    db()->prepare("UPDATE pt_accounts SET status = 'active', ban_reason = NULL WHERE id = ?")->execute([$a['id']]);
                    if ($a['px_user_id']) db()->prepare('UPDATE px_users SET enabled = 1 WHERE id = ?')->execute([$a['px_user_id']]);
                    $n++; break;
                case 'reset_traffic': if ($a['px_user_id']) { pxResetTraffic((int)$a['px_user_id'], 'manual', $me); $n++; } break;
                case 'mail':
                    $rawTitle = lstr('title', 160); if ($rawTitle === '') fail('Nhập tiêu đề.');
                    $rawBody = trim(mb_substr((string)($in['body'] ?? ''), 0, 5000));
                    $sendEmail = !empty($in['email']); $sendTg = !empty($in['tg']);
                    $saveInbox = !array_key_exists('inbox', $in) || !empty($in['inbox']);
                    if ($sendEmail && !$saveInbox && !$sendTg && !ptMailReady()) fail('Chưa cấu hình máy chủ gửi email (SMTP / Mail API) trong mục Cài đặt hệ thống → Email & thông báo.');
                    $pTitle = strtr($rawTitle, ['{email}' => $a['email'], '{id}' => (string)$a['id'], '{title}' => ptTitle()]);
                    $pBody = strtr($rawBody, ['{email}' => $a['email'], '{id}' => (string)$a['id'], '{title}' => ptTitle(), '{url}' => ptUrl()]);
                    $GLOBALS['PT_MAIL_QUEUE'] = 'send_email_mass';
                    try {
                        if ($saveInbox) {
                            ptNotify($a, 'system', $pTitle, $pBody, $sendEmail, $sendTg);
                        } else {
                            if ($sendEmail) { [$sub, $txt] = ptTpl('notify', ['title' => $pTitle, 'body' => $pBody, 'link' => ptUrl(), 'email' => $a['email']]); ptMail($a['email'], $sub, $txt, ['button' => ['Mở bảng điều khiển', ptUrl()], 'heading' => $pTitle]); }
                            if ($sendTg) { ptTg($a['tg_id'] ?? null, $pTitle . ($pBody !== '' ? "\n\n" . $pBody : '')); ptImUser($a, $pTitle . ($pBody !== '' ? "\n\n" . $pBody : '')); }
                        }
                    } finally { unset($GLOBALS['PT_MAIL_QUEUE']); }
                    $n++; break;
                default: fail('Thao tác không hợp lệ.');
            }
        }
        adminLog('portal', "hàng loạt $op: $n khách");
        out(['ok' => true, 'count' => $n, 'mail_ready' => ptMailReady()]);
    }
}

/** op 'edit' (như Xboard user/update) — chỉ đổi những trường được gửi lên */
function ptAccEdit(array $a, array $in, string $me): void {
    $acc = []; $px = []; $log = [];
    if (array_key_exists('email', $in)) {
        $e = ptEmailNorm((string)$in['email']);
        if ($e !== $a['email']) {
            if (!filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($e) > 190) fail('Email không hợp lệ.');
            if (($o = ptAccByEmail($e)) && (int)$o['id'] !== (int)$a['id']) fail('Email này đã có tài khoản khác dùng.');
            $acc['email'] = $e; $acc['email_canon'] = ptCanon($e); $log[] = "email → $e";
        }
    }
    if (($pw = (string)($in['password'] ?? '')) !== '') { if (mb_strlen($pw) < 8) fail('Mật khẩu tối thiểu 8 ký tự.'); $acc['pass_hash'] = password_hash($pw, PASSWORD_DEFAULT); $log[] = 'mật khẩu'; }
    if (array_key_exists('inviter', $in)) {
        $ie = ptEmailNorm((string)$in['inviter']); $iid = null;
        if ($ie !== '') { $i = ptAccByEmail($ie); if (!$i) fail('Không có người mời với email này.'); if ((int)$i['id'] === (int)$a['id']) fail('Không thể tự mời chính mình.'); $iid = (int)$i['id']; }
        if ($iid !== ($a['invited_by'] === null ? null : (int)$a['invited_by'])) { $acc['invited_by'] = $iid; $log[] = 'người mời'; }
    }
    if (array_key_exists('commission', $in) && $in['commission'] !== null && $in['commission'] !== '') { $v = max(0, (int)$in['commission']); if ($v !== (int)$a['commission']) { $acc['commission'] = $v; $log[] = 'hoa hồng'; } }
    foreach (['comm_rate', 'discount'] as $k) if (array_key_exists($k, $in)) $acc[$k] = $in[$k] === null || $in[$k] === '' ? null : max(0, min(100, (int)$in[$k]));
    if (array_key_exists('withdraw_lock', $in) && (bool)$in['withdraw_lock'] !== (bool)($a['withdraw_lock'] ?? false)) { $acc['withdraw_lock'] = !empty($in['withdraw_lock']) ? 1 : 0; $log[] = $acc['withdraw_lock'] ? 'khoá rút tiền' : 'mở rút tiền'; }   // 2.7.3
    if (array_key_exists('comm_type', $in)) $acc['comm_type'] = in_array((int)$in['comm_type'], [0, 1, 2], true) ? (int)$in['comm_type'] : 0;
    if (array_key_exists('comm_check', $in)) $acc['comm_check'] = in_array((int)$in['comm_check'], [0, 1, 2], true) ? (int)$in['comm_check'] : 0;
    if (array_key_exists('parent', $in)) {   // tài khoản chính: email, để trống = bỏ
        $pe = ptEmailNorm((string)$in['parent']); $pid = null;
        if ($pe !== '') {
            $pp = ptAccByEmail($pe); if (!$pp) fail('Không có tài khoản chính với email này.');
            if ((int)$pp['id'] === (int)$a['id']) fail('Không thể đặt chính tài khoản này làm tài khoản chính.');
            for ($x = $pp, $i = 0; $x && $x['parent_id'] !== null && $i < 10; $i++) { if ((int)$x['parent_id'] === (int)$a['id']) fail('Không được tạo vòng: tài khoản kia đang là tài khoản con của tài khoản này.'); $x = ptAcc((int)$x['parent_id']); }
            $pid = (int)$pp['id'];
        }
        if ($pid !== (($a['parent_id'] ?? null) === null ? null : (int)$a['parent_id'])) { $acc['parent_id'] = $pid; $log[] = 'tài khoản chính → ' . ($pe ?: 'không'); }
    }
    if (array_key_exists('remarks', $in)) $acc['remarks'] = mb_substr(trim((string)$in['remarks']), 0, 2000) ?: null;
    if (array_key_exists('plan_id', $in)) {
        $pid = (int)$in['plan_id']; $p = $pid ? ptPlan($pid) : null; if ($pid && !$p) fail('Không có gói này.');
        if ($pid !== (int)($a['plan_id'] ?? 0)) { $acc['plan_id'] = $p ? $p['id'] : null; $log[] = 'gói → ' . ($p['name'] ?? 'không'); if ($p && !array_key_exists('group_id', $in)) $px['group_id'] = $p['group_id']; }
    }
    $GB = 1073741824;
    if (array_key_exists('transfer_gb', $in) && $in['transfer_gb'] !== '' && $in['transfer_gb'] !== null) $px['transfer_enable'] = (int)round(max(0, (float)$in['transfer_gb']) * $GB);
    if (array_key_exists('u_gb', $in) && $in['u_gb'] !== '' && $in['u_gb'] !== null) $px['u'] = (int)round(max(0, (float)$in['u_gb']) * $GB);
    if (array_key_exists('d_gb', $in) && $in['d_gb'] !== '' && $in['d_gb'] !== null) $px['d'] = (int)round(max(0, (float)$in['d_gb']) * $GB);
    foreach (['speed_limit', 'device_limit', 'tcp_limit'] as $k) if (array_key_exists($k, $in)) $px[$k] = max(0, min(100000, (int)$in[$k]));
    if (array_key_exists('group_id', $in)) $px['group_id'] = (int)$in['group_id'] ?: null;
    if (array_key_exists('expired_at', $in)) $px['expired_at'] = !empty($in['expired_at']) ? fromIso((string)$in['expired_at']) : null;
    if ($acc) { $acc['updated_at'] = lnow(); db()->prepare('UPDATE pt_accounts SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($acc))) . ' WHERE id = ?')->execute([...array_values($acc), $a['id']]); }
    if (isset($acc['pass_hash'])) db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL')->execute([lnow(), $a['id']]);
    if ($px) {
        $u = ptPxEnsure($a);
        foreach (['transfer_enable' => 'lưu lượng', 'u' => 'tải lên', 'd' => 'tải xuống', 'speed_limit' => 'tốc độ', 'device_limit' => 'thiết bị', 'tcp_limit' => 'kết nối TCP', 'group_id' => 'nhóm', 'expired_at' => 'hạn'] as $k => $t)
            if (array_key_exists($k, $px) && (string)$px[$k] !== (string)($u[$k] ?? '')) $log[] = $t;
        $px['updated_at'] = lnow();
        if (array_key_exists('expired_at', $px) && $px['expired_at'] === null && empty($a['plan_id']) && empty($acc['plan_id'])) unset($px['expired_at']);   // không có gói: giữ hạn cũ
        db()->prepare('UPDATE px_users SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($px))) . ' WHERE id = ?')->execute([...array_values($px), $u['id']]);
    }
    // số dư: ghi sổ cái để khách thấy lịch sử (Xboard ghi đè thẳng)
    if (array_key_exists('balance', $in) && $in['balance'] !== null && $in['balance'] !== '') {
        $d = max(0, (int)$in['balance']) - (int)$a['balance'];
        if ($d !== 0) { ptLedger((int)$a['id'], $d, 'admin', 'Quản trị viên điều chỉnh'); $log[] = 'số dư'; }
    }
    adminLog('portal', "sửa khách {$a['email']}: " . ($log ? implode(', ', array_unique($log)) : 'không đổi'));
}

/** Đoán ứng dụng + hệ điều hành từ User-Agent lúc tải link đăng ký (giao thức proxy không gửi tên thiết bị) */
function pxUaDevice(string $ua): array {
    $l = strtolower($ua); $app = null; $os = null;
    foreach (['shadowrocket' => 'Shadowrocket', 'stash' => 'Stash', 'surge' => 'Surge', 'quantumult' => 'Quantumult X', 'loon' => 'Loon', 'surfboard' => 'Surfboard',
        'clash-verge' => 'Clash Verge', 'clash verge' => 'Clash Verge', 'clashmetaforandroid' => 'Clash Meta', 'flclash' => 'FlClash', 'clashx' => 'ClashX', 'mihomo' => 'Mihomo', 'clash.meta' => 'Clash Meta', 'clash' => 'Clash',
        'hiddify' => 'Hiddify', 'sfa/' => 'sing-box', 'sfi/' => 'sing-box', 'sfm/' => 'sing-box', 'sfa ' => 'sing-box', 'sing-box' => 'sing-box', 'singbox' => 'sing-box', 'v2rayng' => 'v2rayNG', 'v2rayn' => 'v2rayN',
        'nekobox' => 'NekoBox', 'nekoray' => 'NekoRay', 'karing' => 'Karing', 'streisand' => 'Streisand', 'foxray' => 'FoXray', 'v2box' => 'V2Box', 'passwall' => 'PassWall', 'openclash' => 'OpenClash',
        'happ' => 'Happ', 'v2raytun' => 'v2RayTun', 'mozilla' => 'Trình duyệt', 'curl/' => 'curl', 'wget' => 'wget'] as $k => $v) if (str_contains($l, $k)) { $app = $v; break; }
    if (preg_match('/\b(iphone|ipad)\d*/i', $ua) || str_contains($l, 'ios')) $os = str_contains($l, 'ipad') ? 'iPad' : 'iPhone';
    elseif (str_contains($l, 'android')) $os = 'Android';
    elseif (str_contains($l, 'windows')) $os = 'Windows';
    elseif (str_contains($l, 'macintosh') || str_contains($l, 'mac os') || str_contains($l, 'macos')) $os = 'macOS';
    elseif (str_contains($l, 'linux')) $os = 'Linux';
    elseif (str_contains($l, 'darwin') || str_contains($l, 'cfnetwork')) $os = in_array($app, ['Shadowrocket', 'Quantumult X', 'Loon', 'Streisand', 'FoXray', 'V2Box'], true) ? 'iPhone' : 'Apple';
    if (!$app && $ua !== '') $app = mb_substr(preg_split('/[\/\s]/', $ua)[0] ?: $ua, 0, 30);
    return [$app, $os];
}
/** Ghi lần tải link đăng ký (gộp theo user + IP + UA) */
function pxSubLog(array $u): void {
    $ip = clientIp(); $ua = mb_substr(trim((string)($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 255); [$app, $os] = pxUaDevice($ua); $now = lnow();
    try {
        $s = db()->prepare('UPDATE px_sub_log SET hits = hits + 1, last_at = ? WHERE user_id = ? AND ip = ? AND ua = ?'); $s->execute([$now, $u['id'], $ip, $ua]);
        if (!$s->rowCount()) db()->prepare('INSERT INTO px_sub_log (user_id, ip, ua, app, os, first_at, last_at) VALUES (?,?,?,?,?,?,?)')->execute([$u['id'], $ip, $ua, $app, $os, $now, $now]);
        if (random_int(1, 200) === 1) db()->prepare('DELETE FROM px_sub_log WHERE last_at < ?')->execute([gmdate('Y-m-d H:i:s', time() - 60 * 86400)]);
    } catch (Throwable $e) { error_log('pxSubLog: ' . $e->getMessage()); }
}
/** IP đang bị chặn của 1 user (hoặc tất cả, cho cấu hình node) */
function pxIpBlocks(?int $uid = null): array {
    $sql = 'SELECT * FROM px_ip_block WHERE (expires_at IS NULL OR expires_at > ?)' . ($uid ? ' AND user_id = ' . (int)$uid : '') . ' ORDER BY id DESC';
    $s = db()->prepare($sql); $s->execute([lnow()]); return $s->fetchAll();
}
function pxIpBlocked(int $uid, string $ip): bool { foreach (pxIpBlocks($uid) as $b) if ($b['ip'] === $ip) return true; return false; }
/** Luật định tuyến chặn cho nhân Xray: user@ID + IP nguồn → block (xboard-node đặt email = user@<id>) */
function pxBlockRules(): array {
    $by = []; foreach (pxIpBlocks() as $b) $by[(int)$b['user_id']][] = $b['ip'];
    $rules = []; foreach ($by as $uid => $ips) $rules[] = ['type' => 'field', 'user' => ['user@' . $uid], 'source' => array_values(array_unique($ips)), 'outboundTag' => 'block'];
    return $rules;
}
/** Danh sách thiết bị cho khách / admin: IP đang online (+ app/hệ điều hành đoán từ lần tải link cùng IP), các app đã tải link 30 ngày, IP đã chặn */
function pxDevicesOut(array $u): array {
    $since = gmdate('Y-m-d H:i:s', time() - 3 * pxIntervals()['push_interval'] - 60);
    $s = db()->prepare('SELECT a.ips, a.at, n.name, n.country AS node_cc FROM px_alive a LEFT JOIN px_nodes n ON n.id = a.node_id WHERE a.user_id = ? AND a.at > ?'); $s->execute([(int)$u['id'], $since]);
    $blocked = array_column(pxIpBlocks((int)$u['id']), 'ip');
    $logs = db()->prepare('SELECT ip, ua, app, os, hits, first_at, last_at FROM px_sub_log WHERE user_id = ? AND last_at > ? ORDER BY last_at DESC LIMIT 50');
    $logs->execute([(int)$u['id'], gmdate('Y-m-d H:i:s', time() - 30 * 86400)]); $logs = $logs->fetchAll();
    $byIp = []; foreach ($logs as $l) $byIp[$l['ip']] ??= $l;
    $ips = [];
    foreach ($s->fetchAll() as $r) foreach (pxJ($r['ips'], []) as $ip) {
        $ip = (string)$ip;
        if (preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/D', $ip, $m) || preg_match('/^\[([0-9a-f:]+)\]:\d+$/iD', $ip, $m)) $ip = $m[1];
        if (in_array($ip, $blocked, true) || isset($ips[$ip])) continue;
        $l = $byIp[$ip] ?? null;
        $ips[$ip] = ['ip' => $ip, 'node' => (string)($r['name'] ?? ''), 'node_country' => preg_match('/^[A-Z]{2}$/D', strtoupper((string)($r['node_cc'] ?? ''))) ? strtoupper((string)$r['node_cc']) : '', 'country' => pxGeo($ip), 'at' => iso($r['at']), 'app' => $l['app'] ?? null, 'os' => $l['os'] ?? null];
    }
    // 2.1.0: thiết bị không có lần tải link cùng IP (vd đang dùng 4G, còn app cập nhật link qua chính VPN / wifi khác)
    // → đoán bằng lần tải link gần nhất của app chưa khớp thiết bị nào (đánh dấu guess để giao diện ghi "có thể là")
    $used = []; foreach ($ips as $d) if ($d['app']) $used[$d['app'] . '|' . $d['os']] = true;
    // bỏ trình duyệt / curl (không phải app VPN) và lần tải từ IP đã thuộc một thiết bị đang online khác
    $pool = []; foreach ($logs as $l) { $k = ($l['app'] ?? '') . '|' . ($l['os'] ?? '');
        if (empty($l['app']) || in_array($l['app'], ['Trình duyệt', 'curl', 'wget'], true) || isset($used[$k]) || isset($pool[$k]) || isset($ips[$l['ip']]) || in_array($l['ip'], $blocked, true)) continue;
        $pool[$k] = $l; }
    $pool = array_values($pool);
    // 2.1.2: chỉ đoán khi chắc — đúng 1 app ứng viên cho đúng 1 thiết bị chưa rõ (nhiều app thì không đoán, tránh ghi sai)
    $unknown = count(array_filter($ips, fn($d) => !$d['app']));
    if (count($pool) !== 1 || $unknown !== 1) $pool = [];
    foreach ($ips as &$d) if (!$d['app'] && $pool) { $l = array_shift($pool); $d['app'] = $l['app']; $d['os'] = $l['os']; $d['guess'] = true; }
    unset($d);
    return ['online' => count($ips), 'devices' => array_values($ips),
        'apps' => array_map(fn($l) => ['ip' => $l['ip'], 'country' => pxGeoCached((string)$l['ip']), 'app' => $l['app'], 'os' => $l['os'], 'ua' => $l['ua'], 'hits' => (int)$l['hits'], 'first_at' => iso($l['first_at']), 'last_at' => iso($l['last_at']), 'blocked' => in_array($l['ip'], $blocked, true)], $logs),
        'blocked' => array_map(fn($b) => ['id' => (int)$b['id'], 'ip' => $b['ip'], 'label' => $b['label'], 'by' => $b['by_who'], 'created_at' => iso($b['created_at']), 'expires_at' => iso($b['expires_at'])], pxIpBlocks((int)$u['id']))];
}
/** Chặn 1 IP cho user (khách tự chặn: tối đa 20 IP, 5 lần / ngày; tự hết hạn sau 30 ngày) */
function pxIpBlockAdd(array $u, string $ip, string $by, ?string $label = null): void {
    $ip = trim($ip); if (!filter_var($ip, FILTER_VALIDATE_IP)) fail('Địa chỉ IP không hợp lệ.');
    if (pxIpBlocked((int)$u['id'], $ip)) return;
    if ($by === 'user') {
        if (count(pxIpBlocks((int)$u['id'])) >= 20) fail('Bạn đã chặn tối đa 20 IP — bỏ chặn bớt, hoặc bấm "Đổi liên kết" để chặn mọi thiết bị lạ cùng lúc.');
        $c = db()->prepare("SELECT COUNT(*) FROM px_ip_block WHERE user_id = ? AND by_who = 'user' AND created_at > ?"); $c->execute([$u['id'], gmdate('Y-m-d H:i:s', time() - 86400)]);
        if ((int)$c->fetchColumn() >= 5) fail('Mỗi ngày chỉ chặn được 5 IP. Nếu link đã bị lộ, hãy bấm "Đổi liên kết".', 429);
    }
    db()->prepare('INSERT INTO px_ip_block (user_id, ip, label, by_who, created_at, expires_at) VALUES (?,?,?,?,?,?)')->execute([$u['id'], $ip, $label ? mb_substr($label, 0, 80) : null, $by, lnow(), gmdate('Y-m-d H:i:s', time() + 30 * 86400)]);
}

/* ---------- Hoa hồng: dòng hiển thị cho admin ---------- */
function ptCommOut(array $c): array {
    return ['id' => (int)$c['id'], 'account_id' => (int)$c['account_id'], 'email' => $c['email'] ?? null, 'from_id' => (int)$c['from_id'], 'from_email' => $c['from_email'] ?? null,
        'order_id' => (int)$c['order_id'], 'trade_no' => $c['trade_no'] ?? null, 'order_paid' => isset($c['order_paid']) ? (int)$c['order_paid'] : null, 'amount' => (int)$c['amount'],
        'level' => (int)$c['level'], 'status' => $c['status'], 'manual' => isset($c['comm_check']) ? ptCommManual(['comm_check' => $c['comm_check']]) : null,
        'available_at' => iso($c['available_at']), 'reviewed_by' => $c['reviewed_by'] ?? null, 'reviewed_at' => iso($c['reviewed_at'] ?? null), 'note' => $c['note'] ?? null, 'created_at' => iso($c['created_at'])];
}
function ptCommsOf(int $accId): array {
    $s = db()->prepare("SELECT c.*, f.email AS from_email, COALESCE(o.trade_no, so.trade_no) AS trade_no FROM pt_comm_log c LEFT JOIN pt_accounts f ON f.id = c.from_id LEFT JOIN pt_orders o ON (o.id = c.order_id AND COALESCE(c.order_kind, 'plan') = 'plan') LEFT JOIN pt_shop_orders so ON (so.id = c.order_id AND c.order_kind = 'shop') WHERE c.account_id = ? ORDER BY c.id DESC LIMIT 50");
    $s->execute([$accId]); return array_map('ptCommOut', $s->fetchAll());
}

/* ---------- Tài khoản chính / tài khoản con (như parent_id của Xboard) ---------- */
function ptChildrenOut(int $parentId): array {
    $s = db()->prepare('SELECT a.id, a.email, a.status, a.balance, p.name AS plan, u.expired_at, u.transfer_enable, u.u, u.d FROM pt_accounts a LEFT JOIN pt_plans p ON p.id = a.plan_id LEFT JOIN px_users u ON u.id = a.px_user_id WHERE a.parent_id = ? ORDER BY a.id LIMIT 200');
    $s->execute([$parentId]);
    return array_map(fn($r) => ['id' => (int)$r['id'], 'email' => $r['email'], 'status' => $r['status'], 'balance' => (int)$r['balance'], 'plan' => $r['plan'], 'expired_at' => iso($r['expired_at']),
        'transfer' => (int)($r['transfer_enable'] ?? 0), 'used' => (int)($r['u'] ?? 0) + (int)($r['d'] ?? 0)], $s->fetchAll());
}
function ptFamilyRoute(string $action): void {
    $me = ptMe(); if (!$me) fail('Bạn cần đăng nhập.', 401);
    switch ($action) {
    case 'pt_children':
        session_write_close_compat();
        $parent = $me['parent_id'] ? ptAcc((int)$me['parent_id']) : null;
        out(['children' => ptChildrenOut((int)$me['id']), 'parent' => $parent ? ['email' => $parent['email']] : null]);
    case 'pt_child_transfer':
        requirePost(); $in = input();
        $child = ptAcc((int)($in['child_id'] ?? 0));
        if (!$child || (int)($child['parent_id'] ?? 0) !== (int)$me['id']) fail('Đây không phải tài khoản con của bạn.', 403);
        $amount = (int)($in['amount'] ?? 0); if ($amount <= 0) fail('Số tiền phải lớn hơn 0.');
        ptRate('famtx:' . $me['id'], 20);
        $pdo = db(); $pdo->beginTransaction();
        try {
            $u = $pdo->prepare('UPDATE pt_accounts SET balance = balance - ?, updated_at = ? WHERE id = ? AND balance >= ?'); $u->execute([$amount, lnow(), $me['id'], $amount]);
            if ($u->rowCount() !== 1) { $pdo->rollBack(); fail('Số dư không đủ.'); }
            $pdo->prepare('UPDATE pt_accounts SET balance = balance + ? WHERE id = ?')->execute([$amount, $me['id']]);
            ptLedger((int)$me['id'], -$amount, 'transfer', 'Chuyển cho tài khoản con ' . $child['email']);
            ptLedger((int)$child['id'], $amount, 'transfer', 'Nhận từ tài khoản chính ' . $me['email']);
            $pdo->commit();
        } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        ptNotify(ptAcc((int)$child['id']), 'order', 'Bạn nhận ' . ptMoney($amount), 'Tài khoản chính ' . $me['email'] . ' vừa chuyển vào ví của bạn.', false, true);
        out(['ok' => true, 'account' => ptAccOut(ptAcc((int)$me['id'])), 'children' => ptChildrenOut((int)$me['id'])]);
    }
}
