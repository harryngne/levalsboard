<?php
/* 2.3.0 · Trang trạng thái hệ thống công khai (#/status) + nhắc điểm danh qua Telegram.
 * Mỗi phút ghi node gốc nào đang hoạt động (node báo về trong khoảng 3 × chu kỳ kéo, tối thiểu 5 phút) vào px_uptime theo ô 30 phút;
 * trang trạng thái hiện tình trạng hiện tại + 48 ô của 24 giờ qua + % hoạt động. Node con theo trạng thái node gốc. */

function pxUptimeRecord(): void {
    $min = gmdate('YmdHi'); if (setting('px_up_min', '') === $min) return; setSetting('px_up_min', $min);
    $slot = gmdate('Y-m-d H:', time()) . (gmdate('i') < 30 ? '00' : '30');
    $win = max(300, 3 * pxIntervals()['pull_interval']);
    $pdo = db();
    foreach ($pdo->query('SELECT id, last_check_at FROM px_nodes WHERE parent_id IS NULL')->fetchAll() as $n) {
        $up = $n['last_check_at'] && strtotime($n['last_check_at'] . ' UTC') > time() - $win ? 1 : 0;
        $u = $pdo->prepare('UPDATE px_uptime SET up = up + ?, total = total + 1 WHERE node_id = ? AND slot = ?'); $u->execute([$up, $n['id'], $slot]);
        if ($u->rowCount() === 0) { try { $pdo->prepare('INSERT INTO px_uptime (node_id, slot, up, total) VALUES (?,?,?,1)')->execute([$n['id'], $slot, $up]); } catch (Throwable $e) {} }
    }
    if (substr($min, -2) === '00') $pdo->prepare('DELETE FROM px_uptime WHERE slot < ?')->execute([gmdate('Y-m-d H:i', time() - 8 * 86400)]);
}

/** Dữ liệu trang trạng thái (công khai — chỉ tên, quốc gia, loại; không lộ địa chỉ node) */
function ptStatusOut(): array {
    return \Illuminate\Support\Facades\Cache::remember('pt:status', 30, function () {
        $all = pxNodes(); $byId = array_column($all, null, 'id'); $win = max(300, 3 * pxIntervals()['pull_interval']);
        $since = gmdate('Y-m-d H:i', time() - 24 * 3600);
        $slots = []; for ($i = 47; $i >= 0; $i--) { $t = time() - $i * 1800; $slots[] = gmdate('Y-m-d H:', $t) . (gmdate('i', $t) < 30 ? '00' : '30'); }
        $hist = [];
        $s = db()->prepare('SELECT node_id, slot, up, total FROM px_uptime WHERE slot >= ?'); $s->execute([$since]);
        foreach ($s->fetchAll() as $r) $hist[(int)$r['node_id']][$r['slot']] = [(int)$r['up'], (int)$r['total']];
        $out = []; $upN = 0;
        foreach ($all as $n) {
            if (!$n['show']) continue;
            $root = $n['parent_id'] ? ($byId[$n['parent_id']] ?? null) : $n; if (!$root) continue;
            $online = $root['last_check_at'] && strtotime($root['last_check_at'] . ' UTC') > time() - $win;
            $h = $hist[(int)$root['id']] ?? []; $up = 0; $tot = 0; $bars = [];
            foreach ($slots as $sl) { [$a, $b] = $h[$sl] ?? [0, 0]; $up += $a; $tot += $b; $bars[] = $b ? round($a / $b, 2) : null; }
            $out[] = ['name' => $n['name'], 'country' => strtoupper((string)($n['country'] ?? '')), 'type' => $n['type'], 'online' => $online,
                'uptime' => $tot ? round($up / $tot * 100, 2) : null, 'bars' => $bars, 'since' => $root['last_check_at'] ? iso($root['last_check_at']) : null,
                'maintenance' => function_exists('opsMaintSet') && isset(opsMaintSet()[(int)$root['id']]),   // 2.50
                'unlock' => function_exists('insStatusUnlock') && ptCfg('pt_status_unlock') !== '0' ? insStatusUnlock($root) : []];
            if ($online) $upN++;
        }
        return ['nodes' => $out, 'up' => $upN, 'total' => count($out), 'at' => iso(lnow()), 'title' => ptTitle()] + (function_exists('insStatusExtra') ? insStatusExtra($all) : []);
    });
}

/** 20:00 giờ Việt Nam: nhắc khách (đã liên kết Telegram, có gói còn hạn, bật nhắc) chưa điểm danh hôm nay. Gọi mỗi giờ. */
function ptCheckinRemind(): array {
    if (!function_exists('ptCheckinOn') || !ptCheckinOn() || ptCfg('pt_checkin_remind') === '0') return [];
    $vn = new DateTimeImmutable('now', new DateTimeZone('Asia/Ho_Chi_Minh'));
    if ((int)$vn->format('G') !== 20 || setting('pt_ck_remind', '') === $vn->format('Y-m-d')) return [];
    setSetting('pt_ck_remind', $vn->format('Y-m-d'));
    $today = $vn->format('Y-m-d'); $n = 0;
    $q = db()->prepare("SELECT a.* FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id
        WHERE a.status = 'active' AND a.tg_id IS NOT NULL AND a.remind_checkin = 1 AND u.transfer_enable > 0 AND (u.expired_at IS NULL OR u.expired_at > ?)
        AND NOT EXISTS (SELECT 1 FROM pt_checkins c WHERE c.account_id = a.id AND c.day = ?)
        AND EXISTS (SELECT 1 FROM pt_checkins c2 WHERE c2.account_id = a.id)");
    $q->execute([lnow(), $today]);
    foreach ($q->fetchAll() as $a) {
        try { $st = ptCheckinState($a); if ($st['done'] || $st['blocked']) continue;
            ptTg($a['tg_id'], "🎁 Bạn chưa điểm danh hôm nay\nĐiểm danh để nhận " . ($st['next_mb'] >= 1024 ? round($st['next_mb'] / 1024, 1) . ' GB' : $st['next_mb'] . ' MB') . ($st['streak'] ? ' — giữ chuỗi ' . $st['streak'] . ' ngày' : '') . ".\n" . ptUrl('home')); $n++;
        } catch (Throwable $e) {}
    }
    return $n ? ['pt_ck_remind:' . $n] : [];
}
