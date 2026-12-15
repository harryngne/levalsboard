<?php
/* 2.61 · Tăng trưởng: Flash sale có đếm ngược, Telegram Mini App, báo cáo giữ chân & LTV.
 *
 * Flash sale (bảng pt_flash, pt_flash_uses): đợt giảm % theo khung giờ cho các gói / chu kỳ được chọn, giới hạn số suất
 * và số lần mỗi khách, tuỳ chọn chỉ cho khách mới. Tự áp khi mua gói không nhập mã giảm giá (mã giảm giá không cộng dồn
 * với flash sale); suất được giữ trong cùng giao dịch với đơn hàng nên không bán quá số suất.
 *
 * Telegram Mini App: bot (đã cấu hình ở Cài đặt → Telegram) có nút mở cổng khách ngay trong Telegram. Cổng khách nhận
 * initData Telegram gửi kèm, panel kiểm chữ ký (HMAC "WebAppData") rồi đăng nhập tài khoản đã liên kết Telegram đó;
 * chưa liên kết thì khách đăng nhập một lần bằng email và tài khoản được liên kết luôn.
 *
 * Giữ chân & LTV: nhóm khách theo tháng thanh toán đầu tiên; một khách "còn ở lại" ở tháng thứ k nếu có gói đã trả tiền
 * còn hiệu lực trong tháng đó (theo chu kỳ của đơn). LTV = tổng tiền đã trả / số khách, theo nhóm, gói đầu và kênh. */

/* ============================== Flash sale ============================== */
function fsNow(): string { return gmdate('Y-m-d H:i:s', function_exists('auNow') ? auNow() : time()); }
function fsRow(array $r): array {
    return ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'percent' => (int)$r['percent'], 'plan_ids' => array_map('intval', json_decode((string)($r['plan_ids'] ?? '[]'), true) ?: []),
        'periods' => array_values(array_map('strval', json_decode((string)($r['periods'] ?? '[]'), true) ?: [])), 'starts_at' => (string)$r['starts_at'], 'ends_at' => (string)$r['ends_at'],
        'quota' => (int)$r['quota'], 'sold' => (int)$r['sold'], 'per_user' => (int)$r['per_user'], 'new_only' => (bool)$r['new_only'], 'enabled' => (bool)$r['enabled']];
}
/** Đợt đang chạy (đang trong khung giờ, còn suất) */
function fsLive(): array {
    try { $s = db()->prepare('SELECT * FROM pt_flash WHERE enabled = 1 AND starts_at <= ? AND ends_at > ? AND (quota = 0 OR sold < quota) ORDER BY percent DESC, id'); $s->execute([fsNow(), fsNow()]); }
    catch (\Throwable $e) { return []; }
    return array_map('fsRow', $s->fetchAll());
}
/** Đợt áp cho khách $a khi mua $plan / $period (loại đơn $kind) — đợt giảm nhiều nhất thoả điều kiện, hoặc null */
function fsFor(array $a, array $plan, string $period, string $kind): ?array {
    if (!isset(PT_PERIODS[$period])) return null;
    foreach (fsLive() as $f) {
        if ($f['plan_ids'] && !in_array((int)$plan['id'], $f['plan_ids'], true)) continue;
        if ($f['periods'] && !in_array($period, $f['periods'], true)) continue;
        if (!empty($a['id'])) {
            if ($f['new_only']) {
                if ($kind !== 'new') continue;
                $c = db()->prepare('SELECT COUNT(*) FROM pt_orders WHERE account_id = ? AND paid > 0'); $c->execute([$a['id']]); if ((int)$c->fetchColumn() > 0) continue;
            }
            if ($f['per_user'] > 0) { $c = db()->prepare('SELECT COUNT(*) FROM pt_flash_uses WHERE flash_id = ? AND account_id = ?'); $c->execute([$f['id'], $a['id']]); if ((int)$c->fetchColumn() >= $f['per_user']) continue; }
        }
        return $f;
    }
    return null;
}
/** Giữ 1 suất trong giao dịch mua (gọi trong ptBuy) — hết suất / đã kết thúc thì báo lỗi để huỷ giao dịch */
function fsClaim(\PDO $pdo, int $flashId, int $accId, int $orderId, int $amount): void {
    $u = $pdo->prepare('UPDATE pt_flash SET sold = sold + 1 WHERE id = ? AND enabled = 1 AND ends_at > ? AND (quota = 0 OR sold < quota)'); $u->execute([$flashId, fsNow()]);
    if ($u->rowCount() !== 1) fail('Flash sale vừa hết suất hoặc đã kết thúc — tải lại để xem giá mới.', 409);
    $pdo->prepare('INSERT INTO pt_flash_uses (flash_id, account_id, order_id, amount, created_at) VALUES (?,?,?,?,?)')->execute([$flashId, $accId, $orderId, $amount, fsNow()]);
}
/** Banner cho cổng khách: đợt đang chạy + đợt sắp mở trong 48 giờ */
function fsPublic(?array $a = null): array {
    try { $s = db()->prepare('SELECT * FROM pt_flash WHERE enabled = 1 AND ends_at > ? AND starts_at <= ? ORDER BY starts_at, percent DESC LIMIT 5'); $s->execute([fsNow(), gmdate('Y-m-d H:i:s', strtotime(fsNow() . ' UTC') + 48 * 3600)]); }
    catch (\Throwable $e) { return []; }
    $names = []; foreach (ptPlans() as $p) $names[(int)$p['id']] = $p['name'];
    $out = [];
    foreach (array_map('fsRow', $s->fetchAll()) as $f) {
        if ($f['quota'] > 0 && $f['sold'] >= $f['quota']) continue;
        $live = $f['starts_at'] <= fsNow();
        $mine = null;
        if ($a && $f['per_user'] > 0) { $c = db()->prepare('SELECT COUNT(*) FROM pt_flash_uses WHERE flash_id = ? AND account_id = ?'); $c->execute([$f['id'], $a['id']]); $mine = max(0, $f['per_user'] - (int)$c->fetchColumn()); }
        if ($mine === 0) continue;
        $out[] = ['id' => $f['id'], 'name' => $f['name'], 'percent' => $f['percent'], 'state' => $live ? 'live' : 'soon', 'starts_at' => iso($f['starts_at']), 'ends_at' => iso($f['ends_at']),
            'quota' => $f['quota'], 'left' => $f['quota'] > 0 ? $f['quota'] - $f['sold'] : null, 'plans' => array_values(array_filter(array_map(fn($id) => $names[$id] ?? null, $f['plan_ids']))),
            'plan_ids' => $f['plan_ids'], 'periods' => $f['periods'], 'new_only' => $f['new_only']];
    }
    return $out;
}
function fsSave(array $in): array {
    $id = (int)($in['id'] ?? 0);
    $name = trim(mb_substr((string)($in['name'] ?? ''), 0, 80)); if ($name === '') fail('Đặt tên cho đợt flash sale.');
    $pct = (int)($in['percent'] ?? 0); if ($pct < 1 || $pct > 90) fail('Mức giảm từ 1% đến 90%.');
    $t0 = strtotime((string)($in['starts_at'] ?? '')); $t1 = strtotime((string)($in['ends_at'] ?? ''));
    if (!$t0 || !$t1) fail('Chọn thời gian bắt đầu và kết thúc.');
    if ($t1 <= $t0) fail('Thời gian kết thúc phải sau thời gian bắt đầu.');
    if ($t1 - $t0 > 31 * 86400) fail('Một đợt flash sale dài tối đa 31 ngày.');
    $valid = array_map(fn($p) => (int)$p['id'], ptPlans());
    $plans = array_values(array_unique(array_intersect(array_map('intval', (array)($in['plan_ids'] ?? [])), $valid)));
    $periods = array_values(array_unique(array_intersect(array_map('strval', (array)($in['periods'] ?? [])), array_keys(PT_PERIODS))));
    $quota = max(0, min(1000000, (int)($in['quota'] ?? 0))); $per = max(0, min(100, (int)($in['per_user'] ?? 1)));
    $row = [$name, $pct, json_encode($plans), json_encode($periods), gmdate('Y-m-d H:i:s', $t0), gmdate('Y-m-d H:i:s', $t1), $quota, $per, !empty($in['new_only']) ? 1 : 0, array_key_exists('enabled', $in) ? (!empty($in['enabled']) ? 1 : 0) : 1, fsNow()];
    if ($id) {
        $u = db()->prepare('UPDATE pt_flash SET name = ?, percent = ?, plan_ids = ?, periods = ?, starts_at = ?, ends_at = ?, quota = ?, per_user = ?, new_only = ?, enabled = ?, updated_at = ? WHERE id = ?');
        $u->execute([...$row, $id]); if (!$u->rowCount()) fail('Không có đợt này.', 404);
    } else {
        db()->prepare('INSERT INTO pt_flash (name, percent, plan_ids, periods, starts_at, ends_at, quota, per_user, new_only, enabled, updated_at, sold, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,0,?)')->execute([...$row, fsNow()]);
        $id = (int)db()->lastInsertId();
    }
    return ['id' => $id];
}
function fsAdminOut(): array {
    $rows = db()->query('SELECT f.*, (SELECT COALESCE(SUM(o.paid), 0) FROM pt_flash_uses x JOIN pt_orders o ON o.id = x.order_id WHERE x.flash_id = f.id) AS revenue,
        (SELECT COALESCE(SUM(x.amount), 0) FROM pt_flash_uses x WHERE x.flash_id = f.id) AS given FROM pt_flash f ORDER BY f.starts_at DESC LIMIT 100')->fetchAll();
    $now = fsNow();
    return ['items' => array_map(fn($r) => fsRow($r) + ['starts_at' => iso($r['starts_at']), 'ends_at' => iso($r['ends_at']), 'revenue' => (int)$r['revenue'], 'given' => (int)$r['given'],
        'state' => !$r['enabled'] ? 'off' : ($r['ends_at'] <= $now ? 'ended' : ($r['starts_at'] > $now ? 'soon' : ((int)$r['quota'] > 0 && (int)$r['sold'] >= (int)$r['quota'] ? 'soldout' : 'live')))], $rows),
        'plans' => array_map(fn($p) => ['id' => (int)$p['id'], 'name' => $p['name']], ptPlans()), 'periods' => array_keys(PT_PERIODS)];
}

/* ============================== Telegram Mini App ============================== */
function tgaOn(): bool { return ptCfg('pt_tgapp_on') === '1' && ptCfg('pt_tg_token') !== ''; }
function tgaUrl(): string { return ptBase() . (str_contains(ptBase(), '?') ? '&' : '?') . 'tgapp=1'; }
/** Kiểm initData của Telegram Mini App (https://core.telegram.org/bots/webapps#validating-data-received-via-the-mini-app) */
function tgaCheck(string $init): array {
    if (!tgaOn()) fail('Telegram Mini App đang tắt.', 400);
    if ($init === '' || strlen($init) > 8192) fail('Thiếu dữ liệu Telegram.', 400);
    parse_str($init, $d); $hash = (string)($d['hash'] ?? ''); unset($d['hash']);
    ksort($d); $dcs = implode("\n", array_map(fn($k, $v) => "$k=$v", array_keys($d), $d));
    $secret = hash_hmac('sha256', ptCfg('pt_tg_token'), 'WebAppData', true);
    if ($hash === '' || !hash_equals(hash_hmac('sha256', $dcs, $secret), $hash)) fail('Dữ liệu Telegram không hợp lệ.', 400);
    if ((int)($d['auth_date'] ?? 0) < time() - 86400) fail('Phiên Telegram đã cũ — đóng rồi mở lại Mini App.', 400);
    $u = json_decode((string)($d['user'] ?? ''), true);
    if (!is_array($u) || empty($u['id'])) fail('Thiếu thông tin người dùng Telegram.', 400);
    return ['id' => (string)(int)$u['id'], 'name' => mb_substr(trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')) ?: (string)($u['username'] ?? ''), 0, 64)];
}
/** Gắn nút "Mở cổng" vào menu bot + mô tả ngắn */
function tgaSetup(): array {
    if (ptCfg('pt_tg_token') === '') fail('Chưa nhập Bot token ở Cài đặt → Telegram.');
    if (!str_starts_with(tgaUrl(), 'https://')) fail('Mini App cần địa chỉ HTTPS — cấu hình tên miền có HTTPS cho cổng khách trước.');
    $r = ptTgApi('setChatMenuButton', ['menu_button' => ['type' => 'web_app', 'text' => mb_substr(ptCfg('pt_tgapp_label') ?: 'Mở cổng', 0, 24), 'web_app' => ['url' => tgaUrl()]]]);
    if (!($r['ok'] ?? false)) fail('Telegram từ chối: ' . ($r['description'] ?? 'không kết nối được'), 502);
    if (ptCfg('pt_tgapp_on') !== '1') setSetting('pt_tgapp_on', '1');   // 2.61.1: gắn nút = bật Mini App
    return ['ok' => true, 'url' => tgaUrl()];
}
/** Bàn phím có nút mở Mini App (gửi kèm /start) */
function tgaKeyboard(): ?array {
    if (!tgaOn() || !str_starts_with(tgaUrl(), 'https://')) return null;
    return ['inline_keyboard' => [[['text' => '🚀 ' . (ptCfg('pt_tgapp_label') ?: 'Mở cổng'), 'web_app' => ['url' => tgaUrl()]]]]];
}

/* ============================== Giữ chân & LTV ============================== */
function cohMonth(string $dt): string { return substr($dt, 0, 7); }
function cohAddMonths(string $ym, int $k): string { [$y, $m] = array_map('intval', explode('-', $ym)); $t = $y * 12 + ($m - 1) + $k; return sprintf('%04d-%02d', intdiv($t, 12), $t % 12 + 1); }
function cohDiff(string $a, string $b): int { [$y1, $m1] = array_map('intval', explode('-', $a)); [$y2, $m2] = array_map('intval', explode('-', $b)); return ($y2 * 12 + $m2) - ($y1 * 12 + $m1); }
/** Số tháng một đơn giữ khách ở lại (theo chu kỳ; một lần / đặt lại / mua thêm = chỉ tháng mua) */
function cohSpan(string $period): int { return max(1, (int)(PT_PERIODS[$period] ?? 1)); }

function cohReport(int $months = 12, ?string $now = null): array {
    $months = max(3, min(24, $months)); $nowYm = cohMonth($now ?? fsNow());
    $from = cohAddMonths($nowYm, -($months - 1)) . '-01 00:00:00';
    // mọi đơn đã trả của các khách có đơn đầu tiên trong cửa sổ
    $first = db()->query('SELECT account_id, MIN(created_at) AS f FROM pt_orders WHERE paid > 0 GROUP BY account_id')->fetchAll();
    $cohOf = []; foreach ($first as $r) if ($r['f'] >= $from) $cohOf[(int)$r['account_id']] = cohMonth($r['f']);
    $allFirst = count($first);
    $orders = db()->query("SELECT account_id, plan_id, plan_name, period, kind, paid, created_at FROM pt_orders WHERE paid > 0 ORDER BY created_at, id")->fetchAll();
    $acc = []; $chan = [];
    if ($cohOf) {
        $ids = implode(',', array_map('intval', array_keys($cohOf)));
        foreach (db()->query("SELECT a.id, a.invited_by, a.parent_id, p.role AS parent_role FROM pt_accounts a LEFT JOIN pt_accounts p ON p.id = a.parent_id WHERE a.id IN ($ids)")->fetchAll() as $r)
            $chan[(int)$r['id']] = ($r['parent_role'] ?? '') === 'agent' ? 'agent' : (!empty($r['invited_by']) ? 'referral' : 'direct');
    }
    $paidAll = 0; $payers = [];
    foreach ($orders as $o) {
        $id = (int)$o['account_id']; $paidAll += (int)$o['paid']; $payers[$id] = true;
        if (!isset($cohOf[$id])) continue;
        $acc[$id] ??= ['paid' => 0, 'first_plan' => $o['plan_name'], 'active' => []];
        $acc[$id]['paid'] += (int)$o['paid'];
        $m0 = cohMonth($o['created_at']); $span = in_array($o['kind'], ['reset', 'addon'], true) ? 1 : cohSpan((string)$o['period']);
        for ($k = 0; $k < $span; $k++) $acc[$id]['active'][cohAddMonths($m0, $k)] = true;
    }
    // ma trận giữ chân
    $rows = [];
    for ($i = 0; $i < $months; $i++) {
        $ym = cohAddMonths($nowYm, -($months - 1) + $i); $mem = array_keys(array_filter($cohOf, fn($c) => $c === $ym)); $n = count($mem);
        $ret = []; $maxK = cohDiff($ym, $nowYm);
        for ($k = 0; $k <= $maxK && $k < 12; $k++) {
            $m = cohAddMonths($ym, $k); $c = 0; foreach ($mem as $id) if (isset($acc[$id]['active'][$m])) $c++;
            $ret[] = $n ? round($c * 100 / $n, 1) : null;
        }
        $rev = 0; foreach ($mem as $id) $rev += $acc[$id]['paid'];
        $rows[] = ['month' => $ym, 'customers' => $n, 'retention' => $ret, 'revenue' => $rev, 'ltv' => $n ? (int)round($rev / $n) : 0];
    }
    // trung bình có trọng số theo từng tháng thứ k
    $avg = [];
    for ($k = 0; $k < 12; $k++) {
        $num = 0; $den = 0;
        foreach ($rows as $r) if (isset($r['retention'][$k]) && $r['retention'][$k] !== null) { $num += $r['retention'][$k] * $r['customers']; $den += $r['customers']; }
        if ($den) $avg[] = round($num / $den, 1);
    }
    $still = fn(int $id): bool => isset($acc[$id]['active'][$nowYm]);   // còn gói hiệu lực tháng này
    $grp = function (callable $key) use ($acc, $still): array {
        $g = [];
        foreach ($acc as $id => $x) {
            $k = $key($id, $x); $g[$k] ??= ['key' => $k, 'customers' => 0, 'revenue' => 0, 'still' => 0];
            $g[$k]['customers']++; $g[$k]['revenue'] += $x['paid']; if ($still($id)) $g[$k]['still']++;
        }
        foreach ($g as &$v) $v['ltv'] = (int)round($v['revenue'] / max(1, $v['customers']));
        unset($v); usort($g, fn($a, $b) => $b['revenue'] <=> $a['revenue']); return array_values($g);
    };
    $byPlan = $grp(fn($id, $x) => (string)$x['first_plan']);
    $byChan = $grp(fn($id, $x) => $chan[$id] ?? 'direct');
    $n = count($acc); $rev = array_sum(array_column($acc, 'paid'));
    $m1 = $avg[1] ?? null; $churn = $m1 !== null ? round(100 - $m1, 1) : null;
    return ['months' => $months, 'now' => $nowYm, 'rows' => $rows, 'avg' => $avg, 'by_plan' => $byPlan, 'by_channel' => $byChan,
        'summary' => ['customers' => $n, 'revenue' => $rev, 'ltv' => $n ? (int)round($rev / $n) : 0, 'ltv_all' => $payers ? (int)round($paidAll / count($payers)) : 0, 'payers_all' => count($payers),
            'm1' => $m1, 'm3' => $avg[3] ?? null, 'm6' => $avg[6] ?? null, 'churn_m1' => $churn, 'still' => count(array_filter(array_keys($acc), $still))],
        'cur' => ptCur(), 'dec' => PT_DEC[ptCur()]];
}

/* ============================== Routes ============================== */
function grPortalRoute(string $action): void {
    switch ($action) {
    case 'pt_flash':
        ptRate('fs:' . clientIp(), 60); session_write_close_compat();
        out(['items' => fsPublic(function_exists('ptMe') ? ptMe() : null), 'now' => gmdate('c')]);
    case 'pt_tgapp_login': {
        requirePost(); ptRate('tga:' . clientIp(), 20);
        $t = tgaCheck((string)(input()['init_data'] ?? ''));
        $s = db()->prepare('SELECT * FROM pt_accounts WHERE tg_id = ?'); $s->execute([$t['id']]); $a = $s->fetch();
        if (!$a) out(['error' => 'Telegram này chưa liên kết tài khoản — đăng nhập một lần để liên kết.', 'code' => 'tg_unlinked', 'tg_name' => $t['name']], 404);
        ptLogin($a, 'Telegram Mini App');
    }
    case 'pt_tgapp_link': {
        $a = ptRequire(); requirePost(); ptRate('tgal:' . $a['id'], 10);
        $t = tgaCheck((string)(input()['init_data'] ?? ''));
        db()->prepare('UPDATE pt_accounts SET tg_id = NULL, tg_name = NULL WHERE tg_id = ? AND id <> ?')->execute([$t['id'], $a['id']]);
        db()->prepare('UPDATE pt_accounts SET tg_id = ?, tg_name = ? WHERE id = ?')->execute([$t['id'], $t['name'], $a['id']]);
        out(['ok' => true, 'account' => ptAccOut(ptAcc((int)$a['id']))]);
    }
    }
}
function grAdminRoute(string $action, string $me): void {
    switch ($action) {
    case 'admin_pt_flash':
        session_write_close_compat(); out(fsAdminOut());
    case 'admin_pt_flash_save':
        requirePost(); $r = fsSave(input()); adminLog('portal', 'flash sale #' . $r['id'] . ': ' . (string)(input()['name'] ?? '')); out(['ok' => true] + fsAdminOut());
    case 'admin_pt_flash_del': {
        requirePost(); $id = (int)(input()['id'] ?? 0);
        $c = db()->prepare('SELECT COUNT(*) FROM pt_flash_uses WHERE flash_id = ?'); $c->execute([$id]);
        if ((int)$c->fetchColumn() > 0) db()->prepare('UPDATE pt_flash SET enabled = 0 WHERE id = ?')->execute([$id]);   // đã có đơn → chỉ tắt, giữ số liệu
        else db()->prepare('DELETE FROM pt_flash WHERE id = ?')->execute([$id]);
        adminLog('portal', "xoá / tắt flash sale #$id"); out(['ok' => true] + fsAdminOut());
    }
    case 'admin_pt_cohort':
        session_write_close_compat(); out(cohReport((int)($_GET['months'] ?? 12)));
    case 'admin_pt_tgapp_setup':
        requirePost(); $r = tgaSetup(); adminLog('portal', 'gắn nút Telegram Mini App vào menu bot'); out($r);
    }
}
