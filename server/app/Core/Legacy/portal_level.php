<?php
/* 2.2.0 · Cấp độ thành viên (theo tổng tiền đã nạp, kiểu hạng Shopee) + điểm danh hằng ngày.
 *
 * Cấp độ: tổng tiền nạp thành công (pt_topups.status = 'paid') ≥ mốc → lên cấp. Quyền lợi mỗi cấp:
 *   bonus    % tiền thưởng thêm vào ví mỗi lần nạp (vd nạp 100k, +4% → ví nhận 104k)
 *   discount % giảm giá khi mua / gia hạn gói (lấy mức cao hơn giữa giảm giá riêng của khách và của cấp)
 *   rate     % lưu lượng bị tính (100 = như thường; 90 = dùng 10 GB chỉ trừ 9 GB) — nhân thêm với hệ số node
 *   ck       hệ số thưởng điểm danh (1.5 = thưởng gấp rưỡi)
 * Admin sửa trong Cổng khách → Cài đặt → Cấp độ & điểm danh (setting pt_tiers dạng JSON).
 *
 * Điểm danh: mỗi ngày (giờ Việt Nam) bấm một lần → cộng thêm dung lượng vào gói đang dùng (như thẻ quà tặng:
 * hết khi gia hạn / đổi gói). Chuỗi 7 ngày, thưởng tăng dần, ngày 7 lớn nhất; bỏ một ngày thì quay về ngày 1. */

const PT_TIERS_DEF = [
    ['key' => 'member',   'name' => 'Thành viên', 'min' => 0,        'bonus' => 0,  'discount' => 0, 'rate' => 100, 'ck' => 1,   'color' => '#64748b'],
    ['key' => 'silver',   'name' => 'Bạc',        'min' => 200000,   'bonus' => 2,  'discount' => 0, 'rate' => 100, 'ck' => 1.2, 'color' => '#94a3b8'],
    ['key' => 'gold',     'name' => 'Vàng',       'min' => 1000000,  'bonus' => 4,  'discount' => 3, 'rate' => 95,  'ck' => 1.5, 'color' => '#d4a017'],
    ['key' => 'platinum', 'name' => 'Bạch kim',   'min' => 3000000,  'bonus' => 6,  'discount' => 5, 'rate' => 90,  'ck' => 2,   'color' => '#0ea5e9'],
    ['key' => 'diamond',  'name' => 'Kim cương',  'min' => 10000000, 'bonus' => 10, 'discount' => 8, 'rate' => 80,  'ck' => 3,   'color' => '#8b5cf6'],
];
const PT_CHECKIN_DEF = '100,150,200,250,300,400,1024';   // MB ngày 1 → 7 (cũ, trước 2.56)
const PT_COIN_DEF = '1,1,1,1,2,2,3';   // 2.56: xu ngày 1 → 7 (11 xu / tuần)
const PT_COIN_PLAN_DEF = 300;   // xu cần cho gói tháng rẻ nhất khi admin để trống giá trị xu (~6 tháng điểm danh đều)

/** Danh sách cấp (đã kiểm tra, sắp theo mốc tăng dần). Setting hỏng → dùng mặc định. */
function ptTiers(): array {
    static $memo = null; $raw = ptCfg('pt_tiers');
    if ($memo !== null && $memo[0] === $raw) return $memo[1];
    $list = $raw !== '' ? json_decode($raw, true) : null;
    if (!is_array($list) || !$list) $list = PT_TIERS_DEF;
    $out = [];
    foreach (array_values($list) as $i => $t) {
        if (!is_array($t)) continue;
        $out[] = ['key' => preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($t['key'] ?? 't' . $i))) ?: 't' . $i,
            'name' => mb_substr(trim((string)($t['name'] ?? '')) ?: 'Cấp ' . ($i + 1), 0, 24),
            'min' => max(0, (int)($t['min'] ?? 0)),
            'bonus' => max(0, min(50, (float)($t['bonus'] ?? 0))),
            'discount' => max(0, min(50, (int)($t['discount'] ?? 0))),
            'rate' => max(10, min(100, (int)($t['rate'] ?? 100))),
            'ck' => max(0, min(10, (float)($t['ck'] ?? 1))),
            'color' => preg_match('/^#[0-9a-f]{6}$/iD', (string)($t['color'] ?? '')) ? strtolower($t['color']) : '#64748b'];
    }
    usort($out, fn($a, $b) => $a['min'] <=> $b['min']);
    if (!$out || $out[0]['min'] > 0) array_unshift($out, PT_TIERS_DEF[0]);   // luôn có cấp khởi điểm
    $memo = [$raw, $out];
    return $out;
}
function ptLevelsOn(): bool { return ptCfg('pt_levels_on') === '1'; }
function ptCheckinOn(): bool { return ptCfg('pt_checkin_on') === '1'; }

/** Tổng tiền đã nạp thành công của tài khoản */
function ptSpend(int $acc): int {
    $s = db()->prepare("SELECT COALESCE(SUM(paid), 0) FROM pt_topups WHERE account_id = ? AND status = 'paid'"); $s->execute([$acc]);
    return (int)$s->fetchColumn();
}
/** [chỉ số, cấp hiện tại, cấp kế tiếp|null] theo tổng nạp */
function ptTierFor(int $spend): array {
    $t = ptTiers(); $i = 0;
    foreach ($t as $k => $x) if ($spend >= $x['min']) $i = $k;
    return [$i, $t[$i], $t[$i + 1] ?? null];
}
/** Cấp hiện tại của tài khoản (tắt cấp độ → cấp khởi điểm, không quyền lợi) */
function ptTierOf(array $a): array {
    if (!ptLevelsOn()) return ['key' => 'member', 'name' => '', 'min' => 0, 'bonus' => 0, 'discount' => 0, 'rate' => 100, 'ck' => 1, 'color' => '#64748b'];
    return ptTierFor(ptSpend((int)$a['id']))[1];
}

/** px_user_id → hệ số tính lưu lượng (chỉ khách có rate < 100). Dùng khi node báo lưu lượng; nhớ 120 giây. */
function ptTierRateMap(): array {
    if (!ptLevelsOn()) return [];
    $cut = array_filter(ptTiers(), fn($t) => $t['rate'] < 100);
    if (!$cut) return [];
    return \Illuminate\Support\Facades\Cache::remember('pt:tier_rate:' . md5(ptCfg('pt_tiers')), 120, function () {
        $map = [];
        $q = db()->query("SELECT a.px_user_id, COALESCE(SUM(t.paid), 0) s FROM pt_accounts a JOIN pt_topups t ON t.account_id = a.id AND t.status = 'paid' WHERE a.px_user_id IS NOT NULL GROUP BY a.px_user_id");
        foreach ($q->fetchAll() as $r) { $t = ptTierFor((int)$r['s'])[1]; if ($t['rate'] < 100) $map[(int)$r['px_user_id']] = $t['rate'] / 100; }
        return $map;
    });
}

/** Thưởng nạp tiền theo cấp (gọi sau khi tiền nạp đã vào ví). Cấp tính TRƯỚC lần nạp này. */
function ptTopupBonus(array $t, int $credit): void {
    if (!ptLevelsOn() || $credit <= 0) return;
    $spendBefore = ptSpend((int)$t['account_id']) - (int)$t['paid'];
    $tier = ptTierFor(max(0, $spendBefore))[1];
    $bonus = (int)floor($credit * $tier['bonus'] / 100);
    if ($bonus <= 0) return;
    ptLedger((int)$t['account_id'], $bonus, 'bonus', 'Thưởng cấp ' . $tier['name'] . ' +' . rtrim(rtrim(number_format($tier['bonus'], 1, '.', ''), '0'), '.') . '% cho lần nạp ' . $t['code']);
}

/* ---------- điểm danh ---------- */
function ptToday(int $offsetDays = 0): string { return (new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh')))->modify(($offsetDays >= 0 ? '+' : '') . $offsetDays . ' day')->format('Y-m-d'); }
/** MB thưởng ngày 1 → 7 */
/** 2.56: thưởng điểm danh là xu (riêng của web, chỉ dùng mua gói) */
function ptCheckinCoins(): array {
    $v = array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', ptCfg('pt_checkin_coins') ?: PT_COIN_DEF)), fn($x) => $x > 0));
    $v = array_map(fn($x) => min($x, 1000), array_slice($v, 0, 14));
    return $v ?: array_map('intval', explode(',', PT_COIN_DEF));
}
/** Giá trị 1 xu (đơn vị nhỏ nhất của tiền tệ panel). Để trống → gói tháng rẻ nhất cần 300 xu */
function ptCoinValue(): int {
    if (($v = (int)ptCfg('pt_coin_value')) > 0) return $v;
    $min = null;
    foreach (ptPlans() as $p) if (!empty($p['show']) && ($x = $p['prices']['month'] ?? null) !== null && $x > 0) $min = $min === null ? $x : min($min, $x);
    return max(1, (int)ceil(($min ?? 300 * 100) / PT_COIN_PLAN_DEF));
}
/** Số xu để mua gói theo chu kỳ (giá gốc, không giảm giá / không trừ gói cũ) */
function ptCoinCost(array $plan, string $period): ?int {
    if (!isset(PT_PERIODS[$period])) return null;
    $price = $plan['prices'][$period] ?? null;
    return ($price === null || $price <= 0) ? null : (int)ceil($price / ptCoinValue());
}
function ptCoinAdd(int $acc, int $delta, string $reason): int {
    db()->prepare('UPDATE pt_accounts SET coins = coins + ? WHERE id = ?')->execute([$delta, $acc]);
    $b = (int)db()->query('SELECT coins FROM pt_accounts WHERE id = ' . $acc)->fetchColumn();
    db()->prepare('INSERT INTO pt_coin_log (account_id, delta, balance, reason, created_at) VALUES (?,?,?,?,?)')->execute([$acc, $delta, $b, mb_substr($reason, 0, 120), lnow()]);
    return $b;
}
/** Mua gói bằng xu: trừ xu trước (chỉ khi đủ), kích hoạt gói giá 0 — lỗi thì hoàn xu */
function ptBuyCoins(array $a, int $planId, string $period): array {
    if (!ptCheckinOn()) fail('Xu điểm danh đang tắt.', 403);
    $plan = ptPlan($planId); if (!$plan || !$plan['show']) fail('Không có gói này.', 404);
    $cost = ptCoinCost($plan, $period); if ($cost === null) fail('Gói này không đổi được bằng xu theo chu kỳ đã chọn.');
    $u = db()->prepare('UPDATE pt_accounts SET coins = coins - ? WHERE id = ? AND coins >= ?'); $u->execute([$cost, $a['id'], $cost]);
    if ($u->rowCount() !== 1) fail('Chưa đủ xu — cần ' . $cost . ' xu.', 402);
    try { $o = ptBuy((int)$a['id'], $planId, $period, 'coins', null, false, 1, 0); }
    catch (\Throwable $e) { db()->prepare('UPDATE pt_accounts SET coins = coins + ? WHERE id = ?')->execute([$cost, $a['id']]); throw $e; }
    $b = (int)db()->query('SELECT coins FROM pt_accounts WHERE id = ' . (int)$a['id'])->fetchColumn();
    db()->prepare('INSERT INTO pt_coin_log (account_id, delta, balance, reason, created_at) VALUES (?,?,?,?,?)')->execute([$a['id'], -$cost, $b, mb_substr("Đổi gói {$plan['name']} (#{$o['trade_no']})", 0, 120), lnow()]);
    return $o + ['coins_spent' => $cost, 'coins' => $b];
}
function ptCheckinMb(): array {
    $v = array_values(array_filter(array_map('intval', preg_split('/[\s,;]+/', ptCfg('pt_checkin_mb') ?: PT_CHECKIN_DEF)), fn($x) => $x > 0));
    $v = array_map(fn($x) => min($x, 102400), array_slice($v, 0, 14));
    return $v ?: array_map('intval', explode(',', PT_CHECKIN_DEF));
}
/** Tình trạng điểm danh: đã điểm danh hôm nay chưa, chuỗi hiện tại, ngày kế tiếp trong vòng và thưởng tương ứng */
function ptCheckinState(array $a): array {
    $s = db()->prepare('SELECT day, streak, reward_bytes FROM pt_checkins WHERE account_id = ? AND day >= ? ORDER BY day DESC LIMIT 1');
    $s->execute([$a['id'], ptToday(-1)]); $last = $s->fetch() ?: null;
    $today = ptToday();
    $done = $last && $last['day'] === $today;
    $streak = $last ? (int)$last['streak'] : 0;   // chuỗi còn sống nếu điểm danh hôm qua hoặc hôm nay
    $mb = ptCheckinCoins(); $n = count($mb);   // 2.56: thưởng là xu (không còn cộng MB)
    $tier = ptTierOf($a);
    $nextIdx = $done ? $streak % $n : $streak % $n;   // vị trí (0..n-1) của lần điểm danh kế tiếp
    $doneInCycle = $done ? (($streak - 1) % $n) + 1 : $streak % $n;   // số ô đã tick trong vòng hiện tại
    $coins = (int)(db()->query('SELECT coins FROM pt_accounts WHERE id = ' . (int)$a['id'])->fetchColumn() ?: 0);
    $cheap = null;   // gói đổi được rẻ nhất để khách thấy mục tiêu
    foreach (ptPlans() as $p) if (!empty($p['show']) && ($c = ptCoinCost($p, 'month')) !== null && ($cheap === null || $c < $cheap['cost'])) $cheap = ['name' => $p['name'], 'cost' => $c];
    $mult = max(0, (float)$tier['ck']);
    return ['on' => ptCheckinOn(), 'done' => $done, 'streak' => $streak, 'cycle' => $mb, 'mult' => $mult, 'unit' => 'coin', 'coins' => $coins, 'goal' => $cheap,
        'ticked' => $doneInCycle, 'next_day' => $nextIdx + 1, 'next_mb' => max(1, (int)floor($mb[$nextIdx] * $mult)), 'blocked' => null];
}
function ptCheckin(array $a): array {
    if (!ptCheckinOn()) fail('Điểm danh đang tắt.', 403);
    $st = ptCheckinState($a);
    if ($st['done']) fail('Hôm nay bạn đã điểm danh rồi — quay lại vào ngày mai nhé.', 409);
    if ($st['blocked']) fail($st['blocked'], 400);
    $tier = ptTierOf($a);
    $coin = $st['next_mb'];
    $pdo = db(); $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO pt_checkins (account_id, day, streak, reward_bytes, coins, tier, created_at) VALUES (?,?,?,?,?,?,?)')
            ->execute([$a['id'], ptToday(), $st['streak'] + 1, 0, $coin, $tier['name'] ?: null, lnow()]);
        $bal = ptCoinAdd((int)$a['id'], $coin, 'Điểm danh ngày ' . $st['next_day']);
        $pdo->commit();
    } catch (\Illuminate\Database\QueryException|PDOException $e) {
        $pdo->rollBack();
        if (str_contains(strtolower($e->getMessage()), 'unique') || str_contains($e->getMessage(), '23000')) fail('Hôm nay bạn đã điểm danh rồi — quay lại vào ngày mai nhé.', 409);
        throw $e;
    }
    return ['coins' => $coin, 'balance' => $bal, 'day' => $st['next_day'], 'streak' => $st['streak'] + 1];
}

/** Dữ liệu cho thẻ "Cấp độ & điểm danh" ở trang chủ */
/* ---------- 2.60: tích xu khi thanh toán, đổi xu lấy GB / thêm ngày ---------- */
/** Số xu nhận được khi thanh toán $paid (pt_coin_earn % giá trị đơn, quy ra xu theo giá trị 1 xu) */
function ptCoinEarnFor(int $paid): int {
    $pct = min(90, max(0, (int)ptCfg('pt_coin_earn')));
    return ($pct && $paid > 0 && ptCheckinOn()) ? (int)floor($paid * $pct / 100 / ptCoinValue()) : 0;
}
function ptCoinEarn(int $acc, int $orderId, int $paid): int {
    $n = ptCoinEarnFor($paid); if ($n <= 0) return 0;
    try { ptCoinAdd($acc, $n, "Thanh toán đơn #$orderId"); } catch (\Throwable $e) { error_log('[vpn] coin earn: ' . $e->getMessage()); return 0; }
    return $n;
}
/** Bảng đổi xu: xu / 1 GB và xu / 1 ngày (0 = tắt) */
function ptCoinRates(): array { return ['gb' => max(0, (int)ptCfg('pt_coin_gb')), 'day' => max(0, (int)ptCfg('pt_coin_day')), 'earn' => min(90, max(0, (int)ptCfg('pt_coin_earn')))]; }
/** Đổi xu lấy $n GB (cộng như dung lượng mua thêm — hết khi đặt lại lưu lượng / đổi gói) hoặc $n ngày (cộng vào ngày hết hạn) */
function ptCoinRedeem(array $a, string $kind, int $n): array {
    if (!ptCheckinOn()) fail('Xu đang tắt.', 403);
    $rates = ptCoinRates(); if (!in_array($kind, ['gb', 'day'], true) || $rates[$kind] <= 0) fail($kind === 'day' ? 'Chưa cho đổi xu lấy ngày.' : 'Chưa cho đổi xu lấy GB.', 403);
    if ($n < 1 || $n > ($kind === 'gb' ? 1000 : 365)) fail('Số lượng không hợp lệ.');
    $u = ptPx($a); if (!$u || !ptActive($u) || !$a['plan_id']) fail('Cần có gói đang dùng.', 409);
    if ($kind === 'gb' && (int)$u['transfer_enable'] <= 0) fail('Gói của bạn không giới hạn lưu lượng.');
    if ($kind === 'day' && !$u['expired_at']) fail('Gói của bạn không có ngày hết hạn.');
    $cost = $rates[$kind] * $n;
    $pdo = db(); $pdo->beginTransaction();
    try {
        $d = $pdo->prepare('UPDATE pt_accounts SET coins = coins - ? WHERE id = ? AND coins >= ?'); $d->execute([$cost, $a['id'], $cost]);
        if ($d->rowCount() !== 1) fail('Chưa đủ xu — cần ' . $cost . ' xu.', 402);
        if ($kind === 'gb') { $add = $n * 1073741824; $pdo->prepare('UPDATE px_users SET transfer_enable = transfer_enable + ?, addon = addon + ?, updated_at = ? WHERE id = ?')->execute([$add, $add, lnow(), $u['id']]); }
        else $pdo->prepare('UPDATE px_users SET expired_at = ?, updated_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', strtotime($u['expired_at'] . ' UTC') + $n * 86400), lnow(), $u['id']]);
        $b = (int)$pdo->query('SELECT coins FROM pt_accounts WHERE id = ' . (int)$a['id'])->fetchColumn();
        $pdo->prepare('INSERT INTO pt_coin_log (account_id, delta, balance, reason, created_at) VALUES (?,?,?,?,?)')->execute([$a['id'], -$cost, $b, $kind === 'gb' ? "Đổi $n GB" : "Đổi $n ngày", lnow()]);
        $pdo->commit();
    } catch (\Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if (function_exists('pxUsersBump')) pxUsersBump();
    return ['kind' => $kind, 'n' => $n, 'cost' => $cost, 'coins' => $b];
}

function ptRewardsOut(array $a): array {
    $out = ['levels' => null, 'checkin' => ptCheckinOn() ? ptCheckinState($a) : null, 'cur' => ptCur(), 'dec' => PT_DEC[ptCur()], 'coin_rates' => ptCheckinOn() ? ptCoinRates() : null, 'coin_value' => ptCheckinOn() ? ptCoinValue() : null];
    if (ptLevelsOn()) {
        $spend = ptSpend((int)$a['id']); [$i, $t, $next] = ptTierFor($spend);
        $out['levels'] = ['spend' => $spend, 'index' => $i, 'tier' => $t, 'next' => $next, 'need' => $next ? max(0, $next['min'] - $spend) : 0, 'tiers' => ptTiers()];
    }
    return $out;
}
