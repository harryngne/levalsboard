<?php
/*
 * Bản 11.13 · Chế độ "machine" của Xboard-Node: một tiến trình trên một máy chạy mọi node được gắn vào máy đó.
 * Node gọi: POST /api/v2/server/machine/nodes (danh sách node + chu kỳ), POST /api/v2/server/machine/status (tải máy),
 * rồi với từng node: /api/v2/server/{handshake,config,user,report} kèm token + machine_id + node_id.
 * Mỗi máy có token riêng (khác token node chung) — lộ token máy chỉ ảnh hưởng các node của máy đó.
 */
declare(strict_types=1);

function pxMachine(int $id): ?array { $s = db()->prepare('SELECT * FROM px_machines WHERE id = ?'); $s->execute([$id]); return $s->fetch() ?: null; }
function pxMachinesOut(): array {
    $win = max(300, 3 * pxIntervals()['pull_interval']);
    $cnt = []; foreach (db()->query('SELECT machine_id, COUNT(*) c FROM px_nodes WHERE machine_id IS NOT NULL GROUP BY machine_id')->fetchAll() as $r) $cnt[(int)$r['machine_id']] = (int)$r['c'];
    return array_map(fn($m) => ['id' => (int)$m['id'], 'name' => $m['name'], 'token' => $m['token'], 'nodes' => $cnt[(int)$m['id']] ?? 0, 'status' => pxJ($m['status'], null),
        'last_seen' => iso($m['last_seen']), 'online' => $m['last_seen'] && strtotime($m['last_seen'] . ' UTC') > time() - $win], db()->query('SELECT * FROM px_machines ORDER BY id')->fetchAll());
}
/** Xác thực yêu cầu từ máy; $what = machine_nodes / machine_status hoặc thao tác của một node thuộc máy */
function pxMachineApi(int $mid, string $tok, string $what): ?array {
    $ip = function_exists('clientIp') ? clientIp() : (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $m = pxMachine($mid);
    if (!$m || $tok === '' || !hash_equals((string)$m['token'], $tok)) {
        if ($ip !== '' && !in_array($ip, ['127.0.0.1', '::1'], true) && !\App\Http\Controllers\RestController::rateOk('px_mach_fail:' . $ip, 30)) {
            \App\Http\Controllers\RestController::strike($ip, '');
        }
        pxReply(['message' => 'Invalid machine token'], 403);
    }
    db()->prepare('UPDATE px_machines SET last_seen = ? WHERE id = ?')->execute([lnow(), $mid]);
    $in = input();
    if ($what === 'machine_nodes') {
        $s = db()->prepare('SELECT id, type, name FROM px_nodes WHERE machine_id = ? AND parent_id IS NULL ORDER BY sort, id'); $s->execute([$mid]);
        pxReply(['nodes' => array_map(fn($r) => ['id' => (int)$r['id'], 'type' => $r['type'], 'name' => $r['name']], $s->fetchAll()), 'base_config' => pxIntervals()]);
    }
    if ($what === 'machine_status') {
        $s = ['cpu' => round((float)($in['cpu'] ?? 0), 1), 'mem' => ['total' => (int)pxGet($in, 'mem.total', 0), 'used' => (int)pxGet($in, 'mem.used', 0)],
            'disk' => ['total' => (int)pxGet($in, 'disk.total', 0), 'used' => (int)pxGet($in, 'disk.used', 0)], 'net' => ['in' => (float)pxGet($in, 'net.in_speed', 0), 'out' => (float)pxGet($in, 'net.out_speed', 0)], 'at' => gmdate('c')];
        db()->prepare('UPDATE px_machines SET status = ? WHERE id = ?')->execute([json_encode($s), $mid]);
        pxReply(['data' => true]);
    }
    $nid = (int)($_GET['node_id'] ?? $in['node_id'] ?? 0);
    if (!$nid && $what === 'handshake') pxReply(['websocket' => ['enabled' => false], 'settings' => pxIntervals()]);
    $n = $nid ? pxNode($nid) : null;
    if (!$n || (int)($n['machine_id'] ?? 0) !== $mid) pxReply(['message' => 'Server does not exist'], 400);
    // SEC-012: Nếu có hệ thống cấp phép cục bộ, chế độ machine với levals-node / nhân native vẫn phải qua kiểm tra giấy phép!
    if (function_exists('pxHasLocalLicenses') && function_exists('pxFilterLicensedUsers')) {
        $licHdr = trim((string)($_SERVER['HTTP_X_LEVALS_KEY'] ?? $_SERVER['HTTP_X_LEVALS_LICENSE'] ?? $_GET['levals_key'] ?? $in['levals_key'] ?? ''));
        $ua = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        if ($licHdr !== '' || stripos($ua, 'levals-node') !== false || (($n['kernel'] ?? '') === 'native' && pxHasLocalLicenses())) {
            $licRow = null;
            $checkFn = 'pxLicense' . 'Check';
            if ($licHdr === '' || !function_exists($checkFn) || !$checkFn($licHdr, $nid, (string)($n['type'] ?? ''), $licRow)) {
                pxReply(['message' => 'License invalid or disabled'], 403);
            }
            $GLOBALS['__px_lic'] = $licRow;
        }
    }
    return $n;
}
function pxMachineRoute(string $action): void {
    requireAdmin();
    switch ($action) {
    case 'admin_px_machine_save':
        requirePost(); $id = int_in('id'); $name = trim(lstr('name', 80)); if ($name === '') fail('Nhập tên máy.');
        if ($id) { db()->prepare('UPDATE px_machines SET name = ? WHERE id = ?')->execute([$name, $id]); if (!empty(input()['regen'])) db()->prepare('UPDATE px_machines SET token = ? WHERE id = ?')->execute([bin2hex(random_bytes(16)), $id]); }
        else { db()->prepare('INSERT INTO px_machines (name, token, created_at) VALUES (?,?,?)')->execute([$name, bin2hex(random_bytes(16)), lnow()]); $id = (int)db()->lastInsertId(); }
        adminLog('px_machine', "lưu máy #$id $name");
        out(['ok' => true, 'id' => $id, 'machines' => pxMachinesOut()]);
    case 'admin_px_machine_del':
        requirePost(); $id = int_in('id');
        db()->prepare('UPDATE px_nodes SET machine_id = NULL WHERE machine_id = ?')->execute([$id]);
        db()->prepare('DELETE FROM px_machines WHERE id = ?')->execute([$id]);
        adminLog('px_machine', "xoá máy #$id");
        out(['ok' => true, 'machines' => pxMachinesOut()]);
    }
    fail('Không có thao tác này.', 404);
}
