<?php
/* 2.4.0 · DDNS cho node (như ProxyPanel): tên miền của node (trường "Địa chỉ") luôn trỏ đúng IP node.
 *   Chế độ 1 · tự động: IP lấy từ chính lần node gọi về panel (qua Cloudflare là CF-Connecting-IP) — VPS đổi IP, máy nhà đổi IP mạng…
 *              → bản ghi A (IPv4) / AAAA (IPv6) được sửa trong vòng ~1 phút. Chỉ node gốc (node trung chuyển không tự gọi về).
 *   Chế độ 2 · danh sách IP tự nhập: đưa bản ghi về đúng danh sách (thêm thiếu, xoá thừa).
 * Gọi API nhà DNS ở tiến trình vpn:tick (không làm chậm lần node báo cáo). Đổi tên miền node → bản ghi web đã tạo ở tên cũ bị xoá;
 * xoá node → xoá bản ghi web đã tạo. Không bao giờ đụng tên miền của chính panel / link đăng ký. */

use App\Ddns\Ddns;

function pxDdnsOn(): bool { return setting('px_ddns_mode', '') !== ''; }
function pxDdnsProvider(): \App\Ddns\Provider { return Ddns::make((string)setting('px_ddns_mode', ''), (string)setting('px_ddns_key', ''), (string)setting('px_ddns_secret', '')); }
function pxDdnsState(array $n): array { $s = json_decode((string)($n['ddns_state'] ?? ''), true); return is_array($s) ? $s : []; }
/** Tên miền hợp lệ để DDNS (không phải IP, không trùng tên miền panel / link đăng ký / cổng khách) */
function pxDdnsHost(array $n): ?string {
    $h = strtolower(trim((string)($n['host'] ?? ''), ". \t"));
    if ($h === '' || filter_var($h, FILTER_VALIDATE_IP) || str_contains($h, '*') || !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $h)) return null;
    $own = [parse_url(pxPanelUrl(), PHP_URL_HOST), function_exists('ptHost') ? ptHost() : null];
    foreach (explode(',', (string)setting('px_sub_url', '')) as $u) $own[] = parse_url(trim($u), PHP_URL_HOST);
    return in_array($h, array_filter(array_map('strtolower', array_filter($own))), true) ? null : $h;
}
/** Danh sách IP mong muốn theo loại bản ghi */
function pxDdnsWant(array $n): array {
    $want = [];
    if ((int)($n['ddns'] ?? 0) === 1) {
        if (!empty($n['node_ip4'])) $want['A'] = [$n['node_ip4']];
        if (!empty($n['node_ip6'])) $want['AAAA'] = [$n['node_ip6']];
    } elseif ((int)($n['ddns'] ?? 0) === 2) {
        $want = ['A' => [], 'AAAA' => []];
        foreach (preg_split('/[\s,;]+/', (string)($n['ddns_ips'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) $want['A'][] = $ip; elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) $want['AAAA'][] = $ip;
        }
    }
    return $want;
}

/** Gọi ở mỗi lần node gọi về (pxTouch / WebSocket): ghi IP thực của VPS node khi đổi; chế độ tự động → hẹn đồng bộ */
function pxNodeSeenIp(array $n, string $overrideIp = ''): void {
    if (!empty($n['parent_id'])) return;
    $ip = $overrideIp !== '' ? $overrideIp : clientIp();
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return;
    $col = str_contains($ip, ':') ? 'node_ip6' : 'node_ip4';
    if (($n[$col] ?? null) === $ip) return;
    db()->prepare("UPDATE px_nodes SET $col = ?" . ((int)($n['ddns'] ?? 0) === 1 && pxDdnsOn() ? ', ddns_due = 1' : '') . ' WHERE id = ?')->execute([$ip, $n['id']]);
}

/** Đồng bộ một node ngay. Trả trạng thái đã lưu. */
function pxDdnsRun(array $n): array {
    $st = pxDdnsState($n); $host = pxDdnsHost($n); $want = pxDdnsWant($n);
    $new = ['at' => gmdate('c'), 'host' => $host, 'applied' => [], 'log' => [], 'err' => null];
    try {
        if (!pxDdnsOn()) throw new RuntimeException('Chưa chọn nhà cung cấp DNS trong Cài đặt → DDNS.');
        $p = pxDdnsProvider();
        // tên miền đổi (hoặc tắt DDNS) → xoá bản ghi web đã tạo ở tên cũ
        $oldHost = $st['host'] ?? null;
        if ($oldHost && ($oldHost !== $host || !(int)$n['ddns'])) foreach (($st['applied'] ?? []) as $type => $ips) if ($ips) { $p->sync($oldHost, $type, []); $new['log'][] = "xoá $type $oldHost"; }
        if ((int)$n['ddns'] && !$host) throw new RuntimeException('Địa chỉ node phải là tên miền riêng của node (không phải IP, không trùng tên miền panel / link đăng ký).');
        if ((int)$n['ddns'] === 1 && !$want) throw new RuntimeException('Chưa biết IP node — node cần gọi về panel ít nhất một lần.');
        if ((int)$n['ddns']) foreach ($want as $type => $ips) {
            $r = $p->sync($host, $type, $ips); $new['applied'][$type] = $ips;
            foreach ($r['add'] as $ip) $new['log'][] = "thêm $type $ip"; foreach ($r['del'] as $ip) $new['log'][] = "xoá $type $ip";
        }
        if (!(int)$n['ddns']) $new['host'] = null;
    } catch (Throwable $e) {
        $new['err'] = mb_substr($e->getMessage(), 0, 400); $new['applied'] = $st['applied'] ?? []; $new['host'] = $st['host'] ?? $host;
        error_log('[vpn] ddns node ' . $n['id'] . ': ' . $new['err']);
    }
    db()->prepare('UPDATE px_nodes SET ddns_state = ?, ddns_due = 0 WHERE id = ?')->execute([json_encode($new, JSON_UNESCAPED_UNICODE), $n['id']]);
    if ($new['log'] || $new['err']) adminLog('ddns', 'node #' . $n['id'] . ' ' . ($host ?? '') . ': ' . ($new['err'] ?? implode(', ', $new['log'])));
    return $new;
}

/** vpn:tick (mỗi vài giây): node chờ đồng bộ — giãn 30 giây giữa 2 lần, lỗi thì thử lại sau 5 phút */
function pxDdnsTick(): array {
    if (!pxDdnsOn()) return [];
    $done = [];
    foreach (db()->query('SELECT * FROM px_nodes WHERE ddns_due = 1 LIMIT 5')->fetchAll() as $row) {
        $n = pxNodeRow($row); $st = pxDdnsState($n); $last = isset($st['at']) ? strtotime($st['at']) : 0;
        if (time() - $last < (!empty($st['err']) ? 300 : 30)) continue;
        pxDdnsRun($n); $done[] = 'ddns:' . $n['id'];
    }
    return $done;
}
/** Xoá node → xoá bản ghi web đã tạo */
function pxDdnsForget(array $n): void {
    $st = pxDdnsState($n); if (!pxDdnsOn() || empty($st['host']) || empty($st['applied'])) return;
    try { $p = pxDdnsProvider(); foreach ($st['applied'] as $type => $ips) if ($ips) $p->sync($st['host'], $type, []); adminLog('ddns', 'xoá bản ghi ' . $st['host'] . ' (xoá node #' . $n['id'] . ')'); }
    catch (Throwable $e) { adminLog('ddns', 'không xoá được bản ghi ' . $st['host'] . ': ' . mb_substr($e->getMessage(), 0, 200)); }
}
function pxDdnsOut(array $n): array {
    return ['mode' => (int)($n['ddns'] ?? 0), 'ips' => (string)($n['ddns_ips'] ?? ''), 'ip4' => $n['node_ip4'] ?? null, 'ip6' => $n['node_ip6'] ?? null,
        'due' => !empty($n['ddns_due']), 'state' => pxDdnsState($n) ?: null, 'host_ok' => pxDdnsHost($n) !== null];
}
