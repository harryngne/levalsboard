<?php
/* 2.60 · Đại lý (bán lại).
 *
 * Tài khoản có vai trò "agent" (admin cấp trong Cổng khách → Khách hàng → Vai trò) nạp tiền vào ví như khách thường,
 * rồi trong trang "Đại lý" của cổng khách: tạo tài khoản khách của mình, mua / gia hạn / đổi gói cho khách với giá
 * đã trừ chiết khấu đại lý (trừ vào ví đại lý), đổi mật khẩu / liên kết đăng ký, ghi chú.
 *
 * Khách của đại lý là tài khoản con (pt_accounts.parent_id = đại lý) — dùng lại quan hệ tài khoản chính / con có sẵn.
 * Chiết khấu: pt_accounts.agent_disc (riêng) hoặc pt_agent_disc (chung). Giới hạn số khách: pt_agent_max.
 * Đơn của khách ghi via = agent, tiền đã thu ngoài (đại lý trả) nên không trừ ví khách, không tính hoa hồng / thưởng xu. */

function agOn(): bool { return ptCfg('pt_agent_on') === '1'; }
function agIs(array $a): bool { return ($a['role'] ?? 'user') === 'agent'; }
function agDisc(array $a): int {
    $d = ($a['agent_disc'] ?? null) !== null && $a['agent_disc'] !== '' ? (int)$a['agent_disc'] : (int)ptCfg('pt_agent_disc');
    return max(0, min(90, $d));
}
function agMax(): int { return max(1, (int)ptCfg('pt_agent_max') ?: 500); }
function agPrice(int $price, int $disc): int { return max(0, (int)floor($price * (100 - $disc) / 100)); }
function agRequire(): array {
    $a = ptRequire();
    if (!agOn()) fail('Chương trình đại lý đang tắt.', 404);
    if (!agIs($a)) fail('Tài khoản của bạn chưa phải đại lý.', 403);
    if (($a['status'] ?? 'active') !== 'active') fail('Tài khoản đại lý đang bị khoá.', 403);
    return $a;
}
/** Khách của đại lý (kiểm tra quyền sở hữu) */
function agCustomer(array $ag, int $id): array {
    $c = ptAcc($id);
    if (!$c || (int)($c['parent_id'] ?? 0) !== (int)$ag['id']) fail('Đây không phải khách của bạn.', 403);
    return $c;
}

function agPlans(array $ag): array {
    $disc = agDisc($ag); $out = [];
    foreach (ptPlans() as $p) {
        if (empty($p['show'])) continue;
        $pr = [];
        foreach (array_keys(PT_PERIODS) as $per) if (($x = $p['prices'][$per] ?? null) !== null) $pr[$per] = ['price' => (int)$x, 'agent' => agPrice((int)$x, $disc)];
        if ($pr) $out[] = ['id' => (int)$p['id'], 'name' => $p['name'], 'gb' => $p['transfer_gb'] ?? null, 'devices' => (int)($p['device_limit'] ?? 0), 'prices' => $pr];
    }
    return $out;
}

function agCustomers(array $ag): array {
    $s = db()->prepare('SELECT a.id, a.email, a.status, a.agent_note, a.plan_id, a.created_at, a.last_login_at, p.name AS plan, u.expired_at, u.transfer_enable, u.u, u.d, u.token, u.enabled
        FROM pt_accounts a LEFT JOIN pt_plans p ON p.id = a.plan_id LEFT JOIN px_users u ON u.id = a.px_user_id WHERE a.parent_id = ? ORDER BY a.id DESC LIMIT 2000');
    $s->execute([$ag['id']]); $now = time();
    return array_map(function ($r) use ($now) {
        $exp = $r['expired_at'] ? strtotime($r['expired_at'] . ' UTC') : null; $te = (int)($r['transfer_enable'] ?? 0); $used = (int)($r['u'] ?? 0) + (int)($r['d'] ?? 0);
        $active = $r['plan_id'] && !empty($r['enabled']) && ($exp === null || $exp > $now) && ($te === 0 || $used < $te) && ($r['token'] ?? null);
        return ['id' => (int)$r['id'], 'email' => $r['email'], 'status' => $r['status'], 'note' => $r['agent_note'], 'plan_id' => $r['plan_id'] === null ? null : (int)$r['plan_id'], 'plan' => $r['plan'],
            'expired_at' => iso($r['expired_at']), 'days_left' => $exp ? (int)floor(($exp - $now) / 86400) : null, 'transfer' => $te, 'used' => $used, 'active' => (bool)$active,
            'sub' => !empty($r['token']) ? pxSubUrl($r['token']) : null, 'created_at' => iso($r['created_at']), 'last_login_at' => iso($r['last_login_at'])];
    }, $s->fetchAll());
}

function agOut(array $ag): array {
    $ag = ptAcc((int)$ag['id']) ?: $ag; $cs = agCustomers($ag);
    $since = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    $s = db()->prepare("SELECT COUNT(*) n, COALESCE(SUM(-delta), 0) s FROM pt_ledger WHERE account_id = ? AND kind = 'agent' AND created_at >= ?"); $s->execute([$ag['id'], $since]); $m = $s->fetch();
    return ['disc' => agDisc($ag), 'balance' => (int)$ag['balance'], 'max' => agMax(), 'customers' => $cs,
        'stats' => ['total' => count($cs), 'active' => count(array_filter($cs, fn($c) => $c['active'])), 'expiring' => count(array_filter($cs, fn($c) => $c['active'] && $c['days_left'] !== null && $c['days_left'] <= 3)),
            'orders30' => (int)$m['n'], 'spent30' => (int)$m['s']],
        'plans' => agPlans($ag), 'cur' => ptCur(), 'dec' => PT_DEC[ptCur()]];
}

/** Tạo khách mới cho đại lý (không phụ thuộc "mở đăng ký"); mật khẩu trống → tự tạo, trả về đúng một lần */
function agCreate(array $ag, string $email, string $pass, string $note): array {
    $email = strtolower(trim($email));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 120) fail('Email không hợp lệ.');
    if (ptAccByEmail($email)) fail('Email này đã có tài khoản.');
    $c = db()->prepare('SELECT COUNT(*) FROM pt_accounts WHERE parent_id = ?'); $c->execute([$ag['id']]);
    if ((int)$c->fetchColumn() >= agMax()) fail('Đã đạt số khách tối đa của đại lý (' . agMax() . ').');
    $gen = $pass === ''; if ($gen) $pass = ptRand(10, 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789');
    if (mb_strlen($pass) < 8) fail('Mật khẩu cần ít nhất 8 ký tự.');
    $now = lnow();
    db()->prepare('INSERT INTO pt_accounts (email, pass_hash, parent_id, agent_note, email_canon, reg_ip, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$email, password_hash($pass, PASSWORD_DEFAULT), $ag['id'], mb_substr(trim($note), 0, 200) ?: null, function_exists('ptCanon') ? ptCanon($email) : $email, clientIp(), $now, $now]);
    $id = (int)db()->lastInsertId();
    if (function_exists('adminLog')) { try { adminLog('portal', "đại lý {$ag['email']} tạo khách $email"); } catch (\Throwable $e) {} }
    return ['id' => $id, 'email' => $email, 'password' => $gen ? $pass : null];
}

/** Đại lý mua / gia hạn / đổi gói cho khách: trừ ví đại lý theo giá đã chiết khấu, kích hoạt gói cho khách */
function agBuy(array $ag, int $custId, int $planId, string $period): array {
    $c = agCustomer($ag, $custId);
    if (($c['status'] ?? 'active') !== 'active') fail('Tài khoản khách đang bị khoá.');
    $plan = ptPlan($planId); if (!$plan || empty($plan['show'])) fail('Không có gói này.', 404);
    if (!isset(PT_PERIODS[$period]) || ($price = $plan['prices'][$period] ?? null) === null) fail('Gói này không bán theo chu kỳ đã chọn.');
    $pay = agPrice((int)$price, agDisc($ag));
    if ($pay > 0) {
        $d = db()->prepare('UPDATE pt_accounts SET balance = balance - ?, updated_at = ? WHERE id = ? AND balance >= ?'); $d->execute([$pay, lnow(), $ag['id'], $pay]);
        if ($d->rowCount() !== 1) out(['error' => 'Số dư ví đại lý không đủ — cần ' . ptMoney($pay) . '.', 'code' => 'need_topup', 'short' => max(0, $pay - (int)(ptAcc((int)$ag['id'])['balance'] ?? 0))], 402);
    }
    try { $o = ptBuy($custId, $planId, $period, 'agent', null, false, 1, $pay, true); }
    catch (\Throwable $e) { if ($pay > 0) db()->prepare('UPDATE pt_accounts SET balance = balance + ? WHERE id = ?')->execute([$pay, $ag['id']]); throw $e; }
    if ($pay > 0) {   // trả lại rồi ghi sổ bằng ptLedger (ghi số dư sau giao dịch)
        db()->prepare('UPDATE pt_accounts SET balance = balance + ? WHERE id = ?')->execute([$pay, $ag['id']]);
        $label = ['new' => 'Mua', 'renew' => 'Gia hạn', 'change' => 'Đổi sang'][$o['kind']] ?? 'Mua';
        ptLedger((int)$ag['id'], -$pay, 'agent', "Đại lý: $label {$plan['name']} cho {$c['email']} (#{$o['trade_no']})");
    }
    return $o + ['agent_paid' => $pay];
}

function agPortalRoute(string $action): void {
    switch ($action) {
    case 'pt_agent':
        $a = agRequire(); session_write_close_compat(); out(agOut($a));
    case 'pt_agent_create': {
        $a = agRequire(); requirePost(); ptRate('agc:' . $a['id'], 30); $in = input();
        $r = agCreate($a, (string)($in['email'] ?? ''), (string)($in['password'] ?? ''), (string)($in['note'] ?? ''));
        if (!empty($in['plan_id']) && !empty($in['period'])) {
            try { $r['order'] = agBuy($a, $r['id'], (int)$in['plan_id'], (string)$in['period']); }
            catch (\App\Core\ApiResponse $e) { $r['order_error'] = json_decode((string)$e->response->getContent(), true)['error'] ?? 'Không mua được gói.'; }
        }
        out(['ok' => true, 'created' => $r] + agOut($a));
    }
    case 'pt_agent_buy': {
        $a = agRequire(); requirePost(); ptRate('agb:' . $a['id'], 30); $in = input();
        $o = agBuy($a, (int)($in['id'] ?? 0), (int)($in['plan_id'] ?? 0), (string)($in['period'] ?? ''));
        out(['ok' => true, 'order' => $o] + agOut($a));
    }
    case 'pt_agent_op': {
        $a = agRequire(); requirePost(); ptRate('ago:' . $a['id'], 30); $in = input();
        $c = agCustomer($a, (int)($in['id'] ?? 0)); $res = [];
        switch ((string)($in['op'] ?? '')) {
            case 'note': db()->prepare('UPDATE pt_accounts SET agent_note = ? WHERE id = ?')->execute([mb_substr(trim((string)($in['note'] ?? '')), 0, 200) ?: null, $c['id']]); break;
            case 'password':
                $p = ptRand(10, 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789');
                db()->prepare('UPDATE pt_accounts SET pass_hash = ?, updated_at = ? WHERE id = ?')->execute([password_hash($p, PASSWORD_DEFAULT), lnow(), $c['id']]);
                db()->prepare('UPDATE pt_sessions SET revoked_at = ? WHERE account_id = ? AND revoked_at IS NULL')->execute([lnow(), $c['id']]);
                $res['password'] = $p; break;
            case 'sub_reset':
                $u = ptPx($c); if (!$u) fail('Khách chưa có gói.');
                db()->prepare('UPDATE px_users SET token = ?, uuid = ?, updated_at = ? WHERE id = ?')->execute([bin2hex(random_bytes(16)), pxUuid(), lnow(), $u['id']]);
                if (function_exists('pxUsersBump')) pxUsersBump(); break;
            default: fail('Thao tác không hợp lệ.');
        }
        out(['ok' => true] + $res + agOut($a));
    }
    }
}
