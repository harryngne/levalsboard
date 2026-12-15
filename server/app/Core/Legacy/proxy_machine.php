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
        'last_seen' => iso($m['last_seen']), 'online' => $m['last_seen'] && strtotime($m['last_seen'] . ' UTC') > time() - $win,
        // WebSSH: chỉ lộ thông tin không bí mật (bí mật mk/key không bao giờ gửi ra client)
        'ssh_enabled' => !empty($m['ssh_enabled']), 'ssh_host' => (string)($m['ssh_host'] ?? ''), 'ssh_port' => (int)($m['ssh_port'] ?? 22),
        'ssh_user' => (string)($m['ssh_user'] ?? ''), 'ssh_auth' => (string)($m['ssh_auth'] ?? 'password'),
        'ssh_has_pass' => !empty($m['ssh_pass']), 'ssh_has_key' => !empty($m['ssh_key'])], db()->query('SELECT * FROM px_machines ORDER BY id')->fetchAll());
}

/** Bí mật ký token WebSSH (sinh một lần, độc lập token node). */
function pxSshSecret(): string {
    $s = (string)setting('px_ssh_secret', '');
    if ($s === '') { $s = bin2hex(random_bytes(32)); setSetting('px_ssh_secret', $s); }
    return $s;
}
/** Mint token ngắn hạn cho một phiên WebSSH tới máy $mid (chỉ dùng mở kết nối WS). */
function pxSshToken(int $mid, int $ttl = 60): string {
    $exp = time() + max(15, $ttl);
    $msg = $mid . '.' . $exp;
    return $msg . '.' . hash_hmac('sha256', $msg, pxSshSecret());
}
/** Kiểm token WebSSH (dùng ở WS server). Trả machine_id nếu hợp lệ, 0 nếu không. */
function pxSshVerify(string $token): int {
    $p = explode('.', $token);
    if (count($p) !== 3) return 0;
    [$mid, $exp, $mac] = $p;
    if (!ctype_digit($mid) || !ctype_digit($exp) || (int)$exp < time()) return 0;
    $calc = hash_hmac('sha256', $mid . '.' . $exp, pxSshSecret());
    return hash_equals($calc, $mac) ? (int)$mid : 0;
}
/** Lấy thông tin đăng nhập SSH đã giải mã của máy (dùng ở WS server sau khi token hợp lệ). */
function pxMachineSshCreds(int $mid): ?array {
    $m = pxMachine($mid);
    if (!$m || empty($m['ssh_enabled'])) return null;
    $dec = function ($v) { if ($v === null || $v === '') return ''; try { return (string)\Illuminate\Support\Facades\Crypt::decryptString((string)$v); } catch (\Throwable $e) { return ''; } };
    $host = trim((string)($m['ssh_host'] ?? ''));
    if ($host === '') { $n = db()->prepare('SELECT host FROM px_nodes WHERE machine_id = ? ORDER BY id LIMIT 1'); $n->execute([$mid]); $host = (string)($n->fetchColumn() ?: ''); }
    return ['host' => $host, 'port' => (int)($m['ssh_port'] ?? 22) ?: 22, 'user' => trim((string)($m['ssh_user'] ?? 'root')) ?: 'root',
        'auth' => (string)($m['ssh_auth'] ?? 'password'), 'pass' => $dec($m['ssh_pass'] ?? ''), 'key' => $dec($m['ssh_key'] ?? ''), 'name' => (string)$m['name']];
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
/** URL WebSocket cho trình duyệt admin: ưu tiên `px_ws_url` nếu có, trống thì tự suy từ chính tên miền trang quản trị đang mở (`wss://<host>/ws`). */
function pxWsClientUrl(): string {
    $u = trim((string)setting('px_ws_url', ''));
    if ($u !== '') return $u;
    try {
        $reqHost = request()->getSchemeAndHttpHost();
        $h = strtolower((string)parse_url((string)$reqHost, PHP_URL_HOST));
        // Sau Nginx/Octane không chuyển Host thật, host nội bộ (127.0.0.1/localhost) là vô dụng với trình duyệt →
        // trả rỗng để trình duyệt tự suy từ location.origin (resolveWsBase ở frontend).
        if ($h === '' || $h === 'localhost' || $h === '[::1]' || $h === '::1' || str_starts_with($h, '127.') || $h === '0.0.0.0') return '';
        if (is_string($reqHost) && $reqHost !== '') {
            return preg_replace('#^http#i', 'ws', rtrim($reqHost, '/')) . '/ws';
        }
    } catch (\Throwable $e) {}
    $orig = vpnSafeOrigin((string)setting('px_panel_host', ''));
    return preg_replace('#^http#i', 'ws', rtrim($orig, '/')) . '/ws';
}

/** Đảm bảo tiến trình `ws-server` đang chạy trước khi mở terminal — báo lỗi rõ ràng ở tầng HTTP thay vì treo WebSocket. */
function pxEnsureWsRunning(): void {
    $ok = false;
    try { $ok = \Illuminate\Support\Facades\Cache::has(\App\WebSocket\NodeWorker::HEARTBEAT_CACHE_KEY); } catch (\Throwable $e) {}
    if (!$ok) {
        fail('Máy chủ WebSocket (ws-server) chưa chạy — hãy khởi động lại chương trình levals-vpn trong Supervisor (và kiểm tra khối location = /ws trong cấu hình Nginx).', 503);
    }
}

function pxMachineRoute(string $action): void {
    requireAdmin();
    switch ($action) {
    case 'admin_px_machine_save':
        requirePost(); $id = int_in('id'); $name = trim(lstr('name', 80)); if ($name === '') fail('Nhập tên máy.');
        if ($id) { db()->prepare('UPDATE px_machines SET name = ? WHERE id = ?')->execute([$name, $id]); if (!empty(input()['regen'])) db()->prepare('UPDATE px_machines SET token = ? WHERE id = ?')->execute([bin2hex(random_bytes(16)), $id]); }
        else { db()->prepare('INSERT INTO px_machines (name, token, created_at) VALUES (?,?,?)')->execute([$name, bin2hex(random_bytes(16)), lnow()]); $id = (int)db()->lastInsertId(); }
        // WebSSH: lưu thông tin đăng nhập SSH (chỉ chủ trang mới sửa được thông tin đăng nhập SSH; mã hoá mk/key; giữ nguyên nếu gửi ••••••)
        $in = input();
        if (array_key_exists('ssh_enabled', $in) || array_key_exists('ssh_user', $in)) {
            if (!vpnOwner()) fail('Chỉ chủ trang mới cấu hình được thông tin SSH.', 403);
            $enc = fn($v) => \Illuminate\Support\Facades\Crypt::encryptString((string)$v);
            $sets = ['ssh_enabled = ?', 'ssh_host = ?', 'ssh_port = ?', 'ssh_user = ?', 'ssh_auth = ?'];
            $auth = ($in['ssh_auth'] ?? 'password') === 'key' ? 'key' : 'password';
            $vals = [!empty($in['ssh_enabled']) ? 1 : 0, mb_substr(trim((string)($in['ssh_host'] ?? '')), 0, 255),
                max(1, min(65535, (int)($in['ssh_port'] ?? 22))), mb_substr(trim((string)($in['ssh_user'] ?? 'root')), 0, 64) ?: 'root', $auth];
            if (array_key_exists('ssh_pass', $in) && (string)$in['ssh_pass'] !== '••••••') { $sets[] = 'ssh_pass = ?'; $vals[] = (string)$in['ssh_pass'] === '' ? null : $enc($in['ssh_pass']); }
            if (array_key_exists('ssh_key', $in) && (string)$in['ssh_key'] !== '••••••') { $sets[] = 'ssh_key = ?'; $vals[] = trim((string)$in['ssh_key']) === '' ? null : $enc($in['ssh_key']); }
            $vals[] = $id;
            db()->prepare('UPDATE px_machines SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
            if (!empty($in['ssh_enabled'])) adminLog('px_machine', "cấu hình SSH máy #$id");
        }
        adminLog('px_machine', "lưu máy #$id $name");
        out(['ok' => true, 'id' => $id, 'machines' => pxMachinesOut()]);
    case 'admin_px_machine_ssh':   // WebSSH: kiểm tra SSH tại HTTP + cấp token phiên một-lần (chỉ chủ trang)
        requirePost();
        if (!vpnOwner()) fail('Chỉ chủ trang mới dùng được Terminal SSH.', 403);
        $id = int_in('id'); $m = pxMachine($id);
        if (!$m) fail('Không có máy này.', 404);
        if (empty($m['ssh_enabled'])) fail('Máy chưa bật SSH. Bật đăng nhập SSH và bấm Lưu trước.');
        $creds = pxMachineSshCreds($id);
        if (!$creds || $creds['host'] === '') fail('Thiếu địa chỉ host SSH cho máy này.');
        if ($creds['auth'] === 'key' ? $creds['key'] === '' : $creds['pass'] === '') fail('Chưa có ' . ($creds['auth'] === 'key' ? 'private key' : 'mật khẩu') . ' SSH cho máy này.');
        pxEnsureWsRunning();
        if ($err = pxSshProbe($creds)) fail($err, 400);
        adminLog('px_machine', "mở WebSSH máy #$id " . ($m['name'] ?? ''));
        out(['ok' => true, 'token' => pxSshSessionMint($creds), 'host' => $creds['host'], 'port' => $creds['port'], 'user' => $creds['user'], 'ws' => pxWsClientUrl()]);
    case 'admin_px_machine_del':
        requirePost(); $id = int_in('id');
        db()->prepare('UPDATE px_nodes SET machine_id = NULL WHERE machine_id = ?')->execute([$id]);
        db()->prepare('DELETE FROM px_machines WHERE id = ?')->execute([$id]);
        adminLog('px_machine', "xoá máy #$id");
        out(['ok' => true, 'machines' => pxMachinesOut()]);
    }
    fail('Không có thao tác này.', 404);
}

/* ===== Levals Terminal: SSH độc lập (host lưu sẵn + gõ host tạm thời) — như terminal aaPanel ===== */

/** Phiên SSH tạm: cất creds đã mã hoá vào Cache (dùng chung Octane ⇄ WS server), trả token ký ngắn hạn, dùng-một-lần. */
function pxSshSessionMint(array $creds): string {
    $ref = bin2hex(random_bytes(16));
    $exp = time() + 60;
    try { \Illuminate\Support\Facades\Cache::put('ssh_sess:' . $ref, \Illuminate\Support\Facades\Crypt::encryptString(json_encode($creds)), 90); }
    catch (\Throwable $e) { fail('Không lưu được phiên SSH tạm (cache).', 500); }
    $msg = 's.' . $ref . '.' . $exp;
    return $msg . '.' . hash_hmac('sha256', $msg, pxSshSecret());
}
/** WS server: lấy creds của phiên SSH tạm từ token (dùng-một-lần: lấy xong xoá). */
function pxSshSessionTake(string $token): ?array {
    $p = explode('.', $token);
    if (count($p) !== 4 || $p[0] !== 's') return null;
    [, $ref, $exp, $mac] = $p;
    if (!ctype_alnum($ref) || !ctype_digit($exp) || (int)$exp < time()) return null;
    if (!hash_equals(hash_hmac('sha256', 's.' . $ref . '.' . $exp, pxSshSecret()), $mac)) return null;
    try { $blob = \Illuminate\Support\Facades\Cache::pull('ssh_sess:' . $ref); } catch (\Throwable $e) { return null; }
    if (!$blob) return null;
    try { $data = json_decode((string)\Illuminate\Support\Facades\Crypt::decryptString((string)$blob), true); } catch (\Throwable $e) { return null; }
    return is_array($data) ? $data : null;
}
/** WS server: token → creds (hỗ trợ cả terminal độc lập lẫn WebSSH theo máy). */
function pxSshResolveToken(string $token): ?array {
    $c = pxSshSessionTake($token);
    if ($c) return $c;
    $mid = pxSshVerify($token);
    return $mid ? pxMachineSshCreds($mid) : null;
}

function pxSshHost(int $id): ?array { $s = db()->prepare('SELECT * FROM px_ssh_hosts WHERE id = ?'); $s->execute([$id]); return $s->fetch() ?: null; }
function pxSshHostsOut(): array {
    return array_map(fn($h) => ['id' => (int)$h['id'], 'name' => (string)$h['name'], 'host' => (string)$h['host'],
        'port' => (int)$h['port'], 'user' => (string)$h['user'], 'auth' => (string)($h['auth'] ?? 'password'),
        'has_pass' => !empty($h['pass']), 'has_key' => !empty($h['key'])],
        db()->query('SELECT * FROM px_ssh_hosts ORDER BY sort, id')->fetchAll());
}
/** Giải mã creds của host đã lưu cho WS server. */
function pxSshHostCreds(array $h): array {
    $dec = function ($v) { if ($v === null || $v === '') return ''; try { return (string)\Illuminate\Support\Facades\Crypt::decryptString((string)$v); } catch (\Throwable $e) { return ''; } };
    return ['host' => (string)$h['host'], 'port' => (int)($h['port'] ?? 22) ?: 22, 'user' => trim((string)($h['user'] ?? 'root')) ?: 'root',
        'auth' => (string)($h['auth'] ?? 'password'), 'pass' => $dec($h['pass'] ?? ''), 'key' => $dec($h['key'] ?? ''), 'name' => (string)$h['name']];
}

/** Thử kết nối + đăng nhập SSH (đồng bộ, tại HTTP, dùng chung SshBridge). Trả null nếu OK, hoặc câu lỗi rõ ràng để hiện cho admin. */
function pxSshProbe(array $creds): ?string {
    try {
        $ssh = \App\WebSocket\SshBridge::connectAndLogin($creds, 6);
        try { $ssh->disconnect(); } catch (\Throwable $e) {}
        return null;
    } catch (\RuntimeException $e) {
        return $e->getMessage();
    } catch (\Throwable $e) {
        $port = max(1, min(65535, (int)($creds['port'] ?? 22))) ?: 22;
        return 'Không kết nối được tới ' . ($creds['host'] ?? '') . ':' . $port . ' — ' . $e->getMessage() . '. Kiểm tra: máy đích còn sống, cổng SSH (' . $port . ') đúng, và tường lửa cho phép IP máy chủ panel kết nối vào.';
    }
}

/* ===== Levals SFTP™ (Levals tự phát triển): duyệt / tải lên / tải xuống tệp trên máy SSH ngay trong Terminal ===== */

const PX_SFTP_TTL = 1800;                       // token phiên tệp sống 30 phút (gia hạn mỗi lần dùng)
const PX_SFTP_MAX_DOWNLOAD = 512 * 1048576;     // 512 MB
const PX_SFTP_MAX_LIST = 3000;
const PX_SFTP_MAX_UPLOAD = 2048 * 1048576;   // 2 GB (tải lên theo phần)
const PX_SFTP_CHUNK = 4 * 1048576;          // 4 MB/phần — dưới post_max_size mặc định

/** creds SSH từ yêu cầu: host đã lưu (host_id), máy proxy (machine_id) hoặc host gõ tay. */
function pxSshCredsFromInput(array $in): array {
    if ($hostId = (int)($in['host_id'] ?? 0)) {
        $h = pxSshHost($hostId); if (!$h) fail('Không có host này.', 404);
        $creds = pxSshHostCreds($h);
    } elseif ($mid = (int)($in['machine_id'] ?? 0)) {
        $creds = pxMachineSshCreds($mid);
        if (!$creds) fail('Máy chưa bật SSH. Bật đăng nhập SSH và bấm Lưu trước.');
    } else {
        $host = trim((string)($in['host'] ?? '')); if ($host === '') fail('Nhập địa chỉ host.');
        $auth = ($in['ssh_auth'] ?? $in['auth'] ?? 'password') === 'key' ? 'key' : 'password';
        $creds = ['host' => $host, 'port' => max(1, min(65535, (int)($in['port'] ?? 22))) ?: 22,
            'user' => trim((string)($in['user'] ?? 'root')) ?: 'root', 'auth' => $auth,
            'pass' => (string)($in['pass'] ?? ''), 'key' => (string)($in['key'] ?? ''), 'name' => $host];
    }
    if (($creds['host'] ?? '') === '') fail('Thiếu địa chỉ host.');
    if ($creds['auth'] === 'key' ? $creds['key'] === '' : $creds['pass'] === '') fail('Chưa có ' . ($creds['auth'] === 'key' ? 'private key' : 'mật khẩu') . ' SSH.');
    return $creds;
}

/** Mở SFTP, đổi lỗi thành câu tiếng Việt rõ ràng. */
function pxSftpConnect(array $creds): \phpseclib3\Net\SFTP {
    try { return \App\WebSocket\SshBridge::sftpLogin($creds, 8); }
    catch (\RuntimeException $e) { fail($e->getMessage(), 400); }
    catch (\Throwable $e) { fail('Không mở được SFTP: ' . $e->getMessage(), 400); }
}

/** Token phiên tệp: creds mã hoá trong Cache, gắn với quản trị viên đã mở (người khác cầm token cũng không dùng được). */
function pxSftpMint(array $creds, string $actor): string {
    $tok = bin2hex(random_bytes(24));
    \Illuminate\Support\Facades\Cache::put('vpn:sftp:' . $tok, \Illuminate\Support\Facades\Crypt::encryptString(json_encode(['c' => $creds, 'a' => $actor])), PX_SFTP_TTL);
    return $tok;
}
function pxSftpFromToken(string $actor): \phpseclib3\Net\SFTP {
    $tok = (string)(input()['token'] ?? request()->input('token', ''));
    if (!preg_match('/^[a-f0-9]{48}$/D', $tok)) fail('Phiên tệp không hợp lệ — mở lại Tệp.', 401);
    $raw = \Illuminate\Support\Facades\Cache::get('vpn:sftp:' . $tok);
    $d = null; try { $d = $raw ? json_decode(\Illuminate\Support\Facades\Crypt::decryptString((string)$raw), true) : null; } catch (\Throwable $e) {}
    if (!is_array($d) || !hash_equals((string)($d['a'] ?? ''), $actor)) fail('Phiên tệp đã hết hạn — mở lại Tệp.', 401);
    \Illuminate\Support\Facades\Cache::put('vpn:sftp:' . $tok, $raw, PX_SFTP_TTL);   // gia hạn
    return pxSftpConnect((array)$d['c']);
}
function pxSftpPath(string $key, bool $required = true): string {
    $p = (string)(input()[$key] ?? request()->input($key, ''));
    if (str_contains($p, "\0") || strlen($p) > 4096) fail('Đường dẫn không hợp lệ.');
    if ($required && trim($p) === '') fail('Thiếu đường dẫn.');
    return $p;
}
function pxSftpJoin(string $dir, string $name): string { return rtrim($dir, '/') . '/' . ltrim($name, '/'); }

function pxSftpList(\phpseclib3\Net\SFTP $sftp, string $path): array {
    $real = $sftp->realpath($path === '' ? '.' : $path);
    if ($real === false || !$sftp->is_dir($real)) fail('Không mở được thư mục: ' . $path, 404);
    $raw = $sftp->rawlist($real);
    if (!is_array($raw)) fail('Không đọc được thư mục (thiếu quyền?): ' . $real, 403);
    $items = [];
    foreach ($raw as $name => $a) {
        if ($name === '.' || $name === '..') continue;
        $t = (int)($a['type'] ?? 0);
        $items[] = ['name' => (string)$name,
            'type' => $t === 2 ? 'dir' : ($t === 3 ? 'link' : 'file'),
            'size' => (int)($a['size'] ?? 0), 'mtime' => (int)($a['mtime'] ?? 0),
            'perms' => isset($a['mode']) || isset($a['permissions']) ? substr(sprintf('%o', (int)($a['mode'] ?? $a['permissions'])), -4) : ''];
        if (count($items) >= PX_SFTP_MAX_LIST) break;
    }
    usort($items, fn($x, $y) => [$x['type'] !== 'dir', strtolower($x['name'])] <=> [$y['type'] !== 'dir', strtolower($y['name'])]);
    return ['path' => $real, 'items' => $items, 'truncated' => count($raw) - 2 > PX_SFTP_MAX_LIST];
}

function pxSftpRoute(string $action, string $actor): never {
    switch ($action) {
    case 'admin_px_ssh_sftp_open':
        requirePost();
        $creds = pxSshCredsFromInput(input());
        $sftp = pxSftpConnect($creds);
        $home = $sftp->realpath('.') ?: '/';
        adminLog('px_ssh', 'mở SFTP ' . $creds['user'] . '@' . $creds['host']);
        out(['ok' => true, 'token' => pxSftpMint($creds, $actor), 'home' => $home, 'host' => $creds['host'], 'user' => $creds['user']] + pxSftpList($sftp, $home));
    case 'admin_px_ssh_sftp_list':
        requirePost();
        out(pxSftpList(pxSftpFromToken($actor), pxSftpPath('path', false)));
    case 'admin_px_ssh_sftp_download':
        requirePost();
        $sftp = pxSftpFromToken($actor); $path = pxSftpPath('path');
        $st = $sftp->stat($path);
        if (!$st || (int)($st['type'] ?? 0) === 2) fail('Không phải tệp: ' . $path, 404);
        if ((int)($st['size'] ?? 0) > PX_SFTP_MAX_DOWNLOAD) fail('Tệp lớn hơn 512 MB — hãy tải bằng scp/rsync.', 413);
        $tmp = tempnam(sys_get_temp_dir(), 'lvsftp');
        if ($tmp === false || !$sftp->get($path, $tmp)) { if ($tmp) @unlink($tmp); fail('Không tải được tệp (thiếu quyền đọc?).', 403); }
        adminLog('px_ssh', 'SFTP tải xuống ' . mb_substr($path, 0, 200));
        $res = new \Symfony\Component\HttpFoundation\BinaryFileResponse($tmp, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
        $res->setContentDisposition('attachment', basename($path) ?: 'download', preg_replace('/[^A-Za-z0-9._-]/', '_', basename($path)) ?: 'download');
        $res->deleteFileAfterSend(true);
        throw new \App\Core\ApiResponse($res);
    case 'admin_px_ssh_sftp_upload':
        requirePost();
        $sftp = pxSftpFromToken($actor); $dir = pxSftpPath('dir');
        $f = request()->file('file');
        if (!$f || !$f->isValid()) fail('Chưa chọn tệp hoặc tệp vượt giới hạn tải lên của PHP (upload_max_filesize / post_max_size).');
        $name = basename(str_replace('\\', '/', (string)$f->getClientOriginalName()));
        if ($name === '' || $name === '.' || $name === '..') fail('Tên tệp không hợp lệ.');
        $dest = pxSftpJoin($dir, $name);
        if (empty(input()['overwrite']) && !request()->boolean('overwrite') && $sftp->file_exists($dest)) out(['exists' => true, 'path' => $dest], 409);
        if (!$sftp->put($dest, $f->getRealPath(), \phpseclib3\Net\SFTP::SOURCE_LOCAL_FILE)) fail('Không ghi được tệp lên máy đích (thiếu quyền ghi / hết dung lượng?).', 403);
        adminLog('px_ssh', 'SFTP tải lên ' . mb_substr($dest, 0, 200));
        out(['ok' => true, 'path' => $dest]);
    // Tải lên theo từng phần (vượt giới hạn post_max_size của PHP, có thanh tiến trình): init → chunk… (phần cuối thì đẩy lên máy đích)
    case 'admin_px_ssh_sftp_init':
        requirePost();
        $sftp = pxSftpFromToken($actor); $dir = pxSftpPath('dir'); $in = input();
        $name = basename(str_replace('\\', '/', (string)($in['name'] ?? '')));
        $size = (int)($in['size'] ?? -1);
        if ($name === '' || $name === '.' || $name === '..' || mb_strlen($name) > 255) fail('Tên tệp không hợp lệ.');
        if ($size < 0 || $size > PX_SFTP_MAX_UPLOAD) fail('Tệp lớn hơn 2 GB — hãy dùng scp/rsync.', 413);
        $dest = pxSftpJoin($dir, $name);
        if (empty($in['overwrite']) && $sftp->file_exists($dest)) out(['exists' => true, 'path' => $dest], 409);
        $free = @disk_free_space(storage_path());
        if (is_numeric($free) && $free < $size + 200 * 1048576) fail('Máy chủ panel không đủ dung lượng tạm cho tệp này.', 507);
        $id = bin2hex(random_bytes(16));
        @mkdir(storage_path('app/sftp-up'), 0700, true);
        foreach (glob(storage_path('app/sftp-up/*.part')) ?: [] as $old) if (@filemtime($old) < time() - 10800) @unlink($old);   // dọn phần bỏ dở > 3 giờ
        file_put_contents(storage_path("app/sftp-up/$id.part"), '');
        \Illuminate\Support\Facades\Cache::put("vpn:sftpup:$id", ['a' => $actor, 'dest' => $dest, 'size' => $size, 'got' => 0, 'idx' => 0], 7200);
        out(['upload_id' => $id, 'chunk' => PX_SFTP_CHUNK, 'path' => $dest]);
    case 'admin_px_ssh_sftp_chunk':
        requirePost();
        $id = (string)request()->input('upload_id', '');
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) fail('Mã tải lên không hợp lệ.');
        $u = \Illuminate\Support\Facades\Cache::get("vpn:sftpup:$id");
        if (!is_array($u) || !hash_equals((string)$u['a'], $actor)) fail('Phiên tải lên đã hết hạn — chọn lại tệp.', 410);
        $idx = (int)request()->input('index', -1);
        $part = storage_path("app/sftp-up/$id.part");
        if ($idx !== (int)$u['idx']) out(['ok' => true, 'got' => (int)$u['got'], 'next' => (int)$u['idx']]);   // phần gửi lại (mạng chập chờn) → bỏ qua
        $f = request()->file('blob');
        if (!$f || !$f->isValid()) fail('Phần tệp không hợp lệ (vượt upload_max_filesize?).');
        $len = (int)$f->getSize();
        if ($len <= 0 || $len > PX_SFTP_CHUNK || (int)$u['got'] + $len > (int)$u['size']) fail('Kích thước phần tệp không khớp.');
        if (@file_put_contents($part, (string)file_get_contents($f->getRealPath()), FILE_APPEND) !== $len) fail('Không ghi được tệp tạm trên panel.', 500);
        $u['got'] += $len; $u['idx']++;
        if ($u['got'] < (int)$u['size']) { \Illuminate\Support\Facades\Cache::put("vpn:sftpup:$id", $u, 7200); out(['ok' => true, 'got' => $u['got'], 'next' => $u['idx']]); }
        // đủ dữ liệu → đẩy lên máy đích qua SFTP
        \Illuminate\Support\Facades\Cache::forget("vpn:sftpup:$id");
        @set_time_limit(1800);
        $sftp = pxSftpFromToken($actor);
        $ok = $sftp->put((string)$u['dest'], $part, \phpseclib3\Net\SFTP::SOURCE_LOCAL_FILE);
        @unlink($part);
        if (!$ok) fail('Không ghi được tệp lên máy đích (thiếu quyền ghi / hết dung lượng?).', 403);
        adminLog('px_ssh', 'SFTP tải lên ' . mb_substr((string)$u['dest'], 0, 200) . ' (' . (int)$u['size'] . ' B)');
        out(['ok' => true, 'done' => true, 'got' => $u['got'], 'path' => $u['dest']]);
    // Tải cả thư mục: nén .tar.gz ngay trên máy đích (tar qua kênh exec của cùng phiên SSH) rồi gửi về trình duyệt
    case 'admin_px_ssh_sftp_zip':
        requirePost();
        $sftp = pxSftpFromToken($actor); $path = rtrim(pxSftpPath('path'), '/');
        if ($path === '' || !$sftp->is_dir($path)) fail('Không phải thư mục: ' . $path, 404);
        $parent = dirname($path); $base = basename($path);
        $tmp = tempnam(sys_get_temp_dir(), 'lvtgz');
        $fh = $tmp ? fopen($tmp, 'wb') : false;
        if (!$fh) fail('Không tạo được tệp tạm trên panel.', 500);
        @set_time_limit(1800);
        $sftp->setTimeout(900);
        $written = 0; $over = false;
        $sftp->exec('cd ' . escapeshellarg($parent) . ' && tar -czf - -- ' . escapeshellarg($base) . ' 2>/dev/null', function ($chunk) use ($fh, &$written, &$over) {
            if ($over) return true;
            $written += strlen($chunk);
            if ($written > PX_SFTP_MAX_DOWNLOAD) { $over = true; return true; }   // trả true → phpseclib dừng đọc
            fwrite($fh, $chunk);
        });
        fclose($fh);
        if ($over) { @unlink($tmp); fail('Thư mục nén lớn hơn 512 MB — hãy dùng scp/rsync.', 413); }
        if ($written === 0) { @unlink($tmp); fail('Không nén được thư mục (máy đích thiếu tar hoặc thiếu quyền đọc).', 400); }
        adminLog('px_ssh', 'SFTP tải thư mục ' . mb_substr($path, 0, 200) . ' (' . $written . ' B)');
        $fname = ($base ?: 'folder') . '.tar.gz';
        $res = new \Symfony\Component\HttpFoundation\BinaryFileResponse($tmp, 200, ['Content-Type' => 'application/gzip', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
        $res->setContentDisposition('attachment', $fname, preg_replace('/[^A-Za-z0-9._-]/', '_', $fname) ?: 'folder.tar.gz');
        $res->deleteFileAfterSend(true);
        throw new \App\Core\ApiResponse($res);
    case 'admin_px_ssh_sftp_mkdir':
        requirePost();
        $sftp = pxSftpFromToken($actor); $path = pxSftpPath('path');
        if (!$sftp->mkdir($path)) fail('Không tạo được thư mục (đã tồn tại hoặc thiếu quyền).', 400);
        out(['ok' => true]);
    case 'admin_px_ssh_sftp_rename':
        requirePost();
        $sftp = pxSftpFromToken($actor); $from = pxSftpPath('from'); $to = pxSftpPath('to');
        if (!$sftp->rename($from, $to)) fail('Không đổi tên được (đích đã tồn tại hoặc thiếu quyền).', 400);
        adminLog('px_ssh', 'SFTP đổi tên ' . mb_substr($from, 0, 120) . ' → ' . mb_substr($to, 0, 120));
        out(['ok' => true]);
    case 'admin_px_ssh_sftp_delete':
        requirePost();
        $sftp = pxSftpFromToken($actor); $path = pxSftpPath('path');
        if (in_array(rtrim($path, '/'), ['', '/', '/root', '/home', '/etc', '/usr', '/var', '/bin', '/boot'], true)) fail('Không cho xoá thư mục hệ thống.', 400);
        $isDir = $sftp->is_dir($path);
        // Chỉ xoá tệp hoặc thư mục RỖNG — xoá đệ quy qua web quá nguy hiểm, hãy dùng Terminal.
        if (!($isDir ? $sftp->rmdir($path) : $sftp->delete($path, false))) fail($isDir ? 'Không xoá được — thư mục chưa rỗng hoặc thiếu quyền.' : 'Không xoá được tệp (thiếu quyền?).', 400);
        adminLog('px_ssh', 'SFTP xoá ' . mb_substr($path, 0, 200));
        out(['ok' => true]);
    }
    fail('Không có thao tác này.', 404);
}

/** Lệnh lưu sẵn cho FleetExec (mặc định vài lệnh hay dùng khi chưa lưu gì). */
function pxSshSnippets(): array {
    $raw = (string)setting('px_ssh_snippets', '');
    if ($raw !== '') { $l = json_decode($raw, true); if (is_array($l)) return $l; }
    return [
        ['name' => 'Trạng thái levals-node', 'cmd' => 'lvnode status 2>/dev/null || systemctl status levals-node --no-pager | head -20'],
        ['name' => 'Phiên bản node', 'cmd' => 'levals-node --version 2>/dev/null || /usr/local/bin/levals-node --version'],
        ['name' => 'Ổ đĩa / RAM / tải', 'cmd' => 'df -h / | tail -1; free -m | sed -n 2p; uptime'],
        ['name' => 'Log node 30 dòng cuối', 'cmd' => 'journalctl -u levals-node -n 30 --no-pager'],
        ['name' => 'Cập nhật node (lvnode update)', 'cmd' => 'lvnode update'],
    ];
}

function pxSshRoute(string $action): void {
    $actor = requireAdmin();
    if (!vpnOwner()) fail('Chỉ chủ trang mới dùng được Terminal SSH.', 403);
    if (str_starts_with($action, 'admin_px_ssh_sftp_')) pxSftpRoute($action, $actor);
    switch ($action) {
    case 'admin_px_ssh_hosts':
        session_write_close_compat();
        out(['hosts' => pxSshHostsOut(), 'ws' => pxWsClientUrl()]);
    // Levals FleetExec™ (Levals tự phát triển): chạy một lệnh trên một máy (frontend gọi song song cho nhiều máy)
    case 'admin_px_ssh_targets':
        session_write_close_compat();
        $machines = array_values(array_filter(pxMachinesOut(), fn($m) => $m['ssh_enabled']));
        out(['hosts' => array_map(fn($h) => ['key' => 'h' . $h['id'], 'host_id' => $h['id'], 'name' => $h['name'], 'addr' => $h['user'] . '@' . $h['host']], pxSshHostsOut()),
            'machines' => array_map(fn($m) => ['key' => 'm' . $m['id'], 'machine_id' => $m['id'], 'name' => $m['name'], 'addr' => $m['ssh_user'] . '@' . $m['ssh_host'], 'online' => $m['online']], $machines),
            'snippets' => pxSshSnippets()]);
    case 'admin_px_ssh_exec':
        requirePost();
        session_write_close_compat();
        $in = input();
        $cmd = (string)($in['cmd'] ?? '');
        if (trim($cmd) === '' || strlen($cmd) > 4000 || str_contains($cmd, "\0")) fail('Nhập lệnh (tối đa 4000 ký tự).');
        $timeout = max(5, min(120, (int)($in['timeout'] ?? 30)));
        $creds = pxSshCredsFromInput(array_intersect_key($in, array_flip(['host_id', 'machine_id'])));
        @set_time_limit($timeout + 20);
        $t0 = microtime(true);
        try {
            $ssh = \App\WebSocket\SshBridge::connectAndLogin($creds, 8);
        } catch (\RuntimeException $e) { out(['ok' => false, 'error' => $e->getMessage(), 'ms' => (int)((microtime(true) - $t0) * 1000)]); }
        catch (\Throwable $e) { out(['ok' => false, 'error' => 'Không kết nối được: ' . $e->getMessage(), 'ms' => (int)((microtime(true) - $t0) * 1000)]); }
        $ssh->setTimeout($timeout);
        $buf = ''; $max = 65536; $cut = false;
        try {
            $ssh->exec($cmd, function ($chunk) use (&$buf, $max, &$cut) { if (strlen($buf) < $max) $buf .= $chunk; else $cut = true; });
        } catch (\Throwable $e) { $buf .= "\n[lỗi: " . $e->getMessage() . ']'; }
        $timedOut = $ssh->isTimeout();
        $code = $ssh->getExitStatus();
        try { $ssh->disconnect(); } catch (\Throwable $e) {}
        if (strlen($buf) > $max) { $buf = substr($buf, 0, $max); $cut = true; }
        $buf = mb_convert_encoding($buf, 'UTF-8', 'UTF-8');
        adminLog('px_ssh', 'FleetExec ' . $creds['user'] . '@' . $creds['host'] . ': ' . mb_substr($cmd, 0, 160));
        out(['ok' => !$timedOut && ($code === false || (int)$code === 0), 'code' => $code === false ? null : (int)$code, 'timeout' => $timedOut,
            'output' => $buf, 'truncated' => $cut, 'ms' => (int)((microtime(true) - $t0) * 1000)]);
    case 'admin_px_ssh_snippets_save':
        requirePost();
        $list = [];
        foreach (array_slice((array)(input()['snippets'] ?? []), 0, 50) as $sn) {
            if (!is_array($sn)) continue;
            $name = mb_substr(trim((string)($sn['name'] ?? '')), 0, 60); $cmd = mb_substr((string)($sn['cmd'] ?? ''), 0, 4000);
            if ($name !== '' && trim($cmd) !== '') $list[] = ['name' => $name, 'cmd' => $cmd];
        }
        setSetting('px_ssh_snippets', json_encode($list, JSON_UNESCAPED_UNICODE));
        out(['ok' => true, 'snippets' => $list]);
    case 'admin_px_ssh_host_save':
        requirePost();
        $in = input();
        $id = (int)($in['id'] ?? 0);
        $name = trim(lstr('name', 80)); if ($name === '') fail('Nhập tên.');
        $host = mb_substr(trim((string)($in['host'] ?? '')), 0, 255); if ($host === '') fail('Nhập địa chỉ host.');
        $port = max(1, min(65535, (int)($in['port'] ?? 22))) ?: 22;
        $user = mb_substr(trim((string)($in['user'] ?? 'root')), 0, 64) ?: 'root';
        $auth = ($in['ssh_auth'] ?? $in['auth'] ?? 'password') === 'key' ? 'key' : 'password';
        $enc = fn($v) => \Illuminate\Support\Facades\Crypt::encryptString((string)$v);
        if ($id) {
            // `user` và `key` là từ khoá dành riêng của MySQL → phải bọc backtick
            $sets = ['name = ?', 'host = ?', 'port = ?', '`user` = ?', 'auth = ?']; $vals = [$name, $host, $port, $user, $auth];
            if (array_key_exists('pass', $in) && (string)$in['pass'] !== '••••••') { $sets[] = 'pass = ?'; $vals[] = (string)$in['pass'] === '' ? null : $enc($in['pass']); }
            if (array_key_exists('key', $in) && (string)$in['key'] !== '••••••') { $sets[] = '`key` = ?'; $vals[] = trim((string)$in['key']) === '' ? null : $enc($in['key']); }
            $vals[] = $id; db()->prepare('UPDATE px_ssh_hosts SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($vals);
        } else {
            // Cho phép lưu cả passphrase (`pass`) khi `auth === 'key'` (khoá OpenSSH có đặt mật khẩu bảo vệ)
            $pass = (string)($in['pass'] ?? '') !== '' ? $enc($in['pass']) : null;
            $key = trim((string)($in['key'] ?? '')) !== '' ? $enc($in['key']) : null;
            db()->prepare('INSERT INTO px_ssh_hosts (name, host, port, `user`, auth, pass, `key`, created_at) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$name, $host, $port, $user, $auth, $pass, $key, lnow()]);
            $id = (int)db()->lastInsertId();
        }
        adminLog('px_ssh', "lưu host SSH #$id $name");
        out(['ok' => true, 'id' => $id, 'hosts' => pxSshHostsOut()]);
    case 'admin_px_ssh_host_del':
        requirePost(); $id = (int)(input()['id'] ?? 0);
        db()->prepare('DELETE FROM px_ssh_hosts WHERE id = ?')->execute([$id]);
        adminLog('px_ssh', "xoá host SSH #$id");
        out(['ok' => true, 'hosts' => pxSshHostsOut()]);
    case 'admin_px_ssh_open':
        requirePost();
        $in = input();
        $hostId = (int)($in['host_id'] ?? 0);
        if ($hostId) {
            $h = pxSshHost($hostId); if (!$h) fail('Không có host này.', 404);
            $creds = pxSshHostCreds($h);
        } else {
            $host = trim((string)($in['host'] ?? '')); if ($host === '') fail('Nhập địa chỉ host.');
            $auth = ($in['ssh_auth'] ?? $in['auth'] ?? 'password') === 'key' ? 'key' : 'password';
            $creds = ['host' => $host, 'port' => max(1, min(65535, (int)($in['port'] ?? 22))) ?: 22,
                'user' => trim((string)($in['user'] ?? 'root')) ?: 'root', 'auth' => $auth,
                'pass' => (string)($in['pass'] ?? ''), 'key' => (string)($in['key'] ?? ''), 'name' => $host];
        }
        if ($creds['host'] === '') fail('Thiếu địa chỉ host.');
        if ($creds['auth'] === 'key' ? $creds['key'] === '' : $creds['pass'] === '') fail('Chưa có ' . ($creds['auth'] === 'key' ? 'private key' : 'mật khẩu') . ' SSH.');
        pxEnsureWsRunning();
        // Kiểm tra kết nối NGAY tại HTTP (kênh ổn định) → báo lỗi rõ ràng, không phụ thuộc ws-server
        if ($err = pxSshProbe($creds)) fail($err, 400);
        adminLog('px_ssh', 'mở terminal ' . $creds['user'] . '@' . $creds['host']);
        out(['ok' => true, 'token' => pxSshSessionMint($creds), 'host' => $creds['host'], 'port' => $creds['port'], 'user' => $creds['user'], 'ws' => pxWsClientUrl()]);
    }
    fail('Không có thao tác này.', 404);
}
