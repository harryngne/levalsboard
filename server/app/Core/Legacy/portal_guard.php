<?php
/**
 * 2.39 · Levals AdminGuard™ + Levals SafeBackup™ + Levals RemoteOps™ + Levals SmartScheduler™
 *  1. IP Whitelist cho trang quản trị · API Token cho quản trị · Duyệt thao tác nguy hiểm (chủ trang duyệt)
 *  2. Sao lưu / khôi phục cơ sở dữ liệu ngay trên giao diện (định dạng NDJSON nén gzip, chạy được cả SQLite lẫn MySQL)
 *  3. Khởi động lại node agent từ panel (lệnh qua phản hồi API — levals-node ≥ 0.47) hoặc qua SSH của máy chủ
 *  4. Smart Node Scheduler — xếp node trong link đăng ký theo tải (CPU, RAM, băng thông, người online), sức chứa, giữ node đang dùng
 */

/* ======================= tiện ích IP ======================= */
function guardIpIn(string $ip, string $rule): bool {
    $rule = trim($rule); if ($rule === '' || !filter_var($ip, FILTER_VALIDATE_IP)) return false;
    if (!str_contains($rule, '/')) return filter_var($rule, FILTER_VALIDATE_IP) ? inet_pton($rule) === inet_pton($ip) : false;
    [$net, $bits] = explode('/', $rule, 2);
    $a = @inet_pton($ip); $b = @inet_pton($net); $bits = (int)$bits;
    if ($a === false || $b === false || strlen($a) !== strlen($b) || $bits < 0 || $bits > strlen($a) * 8) return false;
    $bytes = intdiv($bits, 8); $rem = $bits % 8;
    if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) return false;
    if ($rem === 0) return true;
    $mask = chr((0xff << (8 - $rem)) & 0xff);
    return (ord($a[$bytes]) & ord($mask)) === (ord($b[$bytes]) & ord($mask));
}
function guardIpList(string $raw): array { return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', $raw) ?: []))); }
function guardIpAllowed(string $ip, array $list): bool { foreach ($list as $r) if (guardIpIn($ip, $r)) return true; return false; }
function guardValidRule(string $r): bool {
    if (filter_var($r, FILTER_VALIDATE_IP)) return true;
    if (!str_contains($r, '/')) return false;
    [$n, $b] = explode('/', $r, 2);
    return filter_var($n, FILTER_VALIDATE_IP) && ctype_digit($b) && (int)$b <= (str_contains($n, ':') ? 128 : 32);
}

/* ======================= 1a. IP Whitelist ======================= */
function guardAdminIps(): array { return guardIpList((string)setting('admin_ip_allow', '')); }
/** Chặn trang quản trị nếu IP không nằm trong danh sách (biến môi trường ADMIN_IP_ALLOW_OFF=1 để cứu hộ khi tự khoá mình) */
function guardIpGate(string $action): void {
    $list = guardAdminIps();
    if (!$list || getenv('ADMIN_IP_ALLOW_OFF') === '1' || (function_exists('env') && (string)env('ADMIN_IP_ALLOW_OFF', '') === '1')) return;
    $ip = clientIp();
    if (guardIpAllowed($ip, $list)) return;
    try { $a = ptMe(); } catch (\Throwable $e) { $a = null; }
    if (!$a || ($a['role'] ?? '') !== 'admin') return;   // chưa đăng nhập quản trị → để requireAdmin báo
    $k = 'guard_ipblock:' . $ip;
    if (!cache()->get($k)) { cache()->put($k, 1, 3600); if (function_exists('ptAdminTg')) ptAdminTg("🛡 Chặn truy cập trang quản trị từ IP lạ $ip ({$a['email']}) — IP không nằm trong danh sách cho phép"); }
    fail('IP ' . $ip . ' không được phép vào trang quản trị. Liên hệ chủ trang để thêm IP này.', 403);
}

/* ======================= 1b. API Token ======================= */
const GUARD_TOKEN_DENY = ['admin_guard_tok', 'admin_guard_ip', 'admin_guard_appr_cfg', 'admin_guard_appr_decide', 'admin_sec_perms', 'admin_path', 'admin_ops_ai_cfg', 'admin_guard_backup_restore', 'admin_guard_backup_cfg', 'admin_guard_backup_offsite'];
/** Xác thực "Authorization: Bearer lvt_…" cho thao tác quản trị; token chỉ có quyền ≤ quyền của tài khoản tạo nó */
function guardTokenAuth(string $action): void {
    $h = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    if (!str_starts_with($action, 'admin_') || !preg_match('/^Bearer\s+(lvt_[A-Za-z0-9]{8})([A-Za-z0-9]{32})$/D', trim($h), $m)) return;
    foreach (GUARD_TOKEN_DENY as $d) if (str_starts_with($action, $d)) fail('API token không dùng được cho thao tác này.', 403);
    try { $s = db()->prepare('SELECT * FROM pt_api_tokens WHERE prefix = ? AND revoked_at IS NULL'); $s->execute([$m[1]]); $t = $s->fetch(); } catch (\Throwable $e) { $t = null; }
    if (!$t || !hash_equals((string)$t['token_hash'], hash('sha256', $m[1] . $m[2] . config('app.key')))) fail('API token không hợp lệ hoặc đã bị thu hồi.', 401);
    if ($t['expires_at'] && strtotime($t['expires_at'] . ' UTC') < time()) fail('API token đã hết hạn.', 401);
    $ip = clientIp();
    if (($lst = guardIpList((string)$t['ip_allow'])) && !guardIpAllowed($ip, $lst)) fail('API token không được dùng từ IP ' . $ip . '.', 403);
    if ((int)$t['read_only'] && ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') fail('API token chỉ đọc — không được thay đổi dữ liệu.', 403);
    $a = ptAcc((int)$t['account_id']);
    if (!$a || ($a['status'] ?? '') !== 'active' || ($a['role'] ?? '') !== 'admin') fail('Tài khoản tạo token không còn quyền quản trị.', 403);
    $a['_token'] = (int)$t['id']; $a['_token_name'] = (string)$t['name'];
    $a['_token_perms'] = $t['perms'] === null ? null : (json_decode((string)$t['perms'], true) ?: []);
    $rq = &rq(); $rq['pt_me'] = $a;
    $csrf = bin2hex(random_bytes(16)); $_SESSION['csrf'] = $csrf; $_SERVER['HTTP_X_CSRF_TOKEN'] = $csrf;   // token thay cho cookie + CSRF
    $GLOBALS['__api_token'] = (int)$t['id'];
    try { db()->prepare('UPDATE pt_api_tokens SET last_used_at = ?, last_ip = ?, uses = uses + 1 WHERE id = ?')->execute([lnow(), $ip, $t['id']]); } catch (\Throwable $e) {}
}
function guardTokenOut(array $t): array {
    return ['id' => (int)$t['id'], 'name' => $t['name'], 'prefix' => $t['prefix'], 'perms' => $t['perms'] === null ? null : (json_decode((string)$t['perms'], true) ?: []),
        'ip_allow' => (string)($t['ip_allow'] ?? ''), 'read_only' => (bool)$t['read_only'], 'expires_at' => iso($t['expires_at']), 'last_used_at' => iso($t['last_used_at']), 'last_ip' => $t['last_ip'],
        'uses' => (int)$t['uses'], 'revoked' => !empty($t['revoked_at']), 'created_at' => iso($t['created_at']), 'email' => $t['email'] ?? null];
}

/* ======================= 1c. Duyệt thao tác nguy hiểm ======================= */
const GUARD_DANGER = [
    'admin_pt_account:delete' => ['Xoá khách hàng', true], 'admin_pt_account:balance' => ['Điều chỉnh số dư khách', false], 'admin_pt_account:role' => ['Đổi vai trò tài khoản', true],
    'admin_pt_accounts_bulk:ban' => ['Khoá khách hàng loạt', true], 'admin_pt_accounts_bulk:mail' => ['Gửi email hàng loạt', false], 'admin_pt_del' => ['Xoá gói / nội dung / mã mời', false],
    'admin_px_node_del' => ['Xoá node', true], 'admin_px_machine_del' => ['Xoá máy chủ', true], 'admin_px_user_action:delete' => ['Xoá người dùng proxy', true],
    'admin_px_ssh_exec' => ['Chạy lệnh SSH', false], 'admin_ops_restart' => ['Khởi động lại node', false], 'admin_pt_withdraw' => ['Duyệt / từ chối rút tiền', false],
    'admin_sys_ota_start' => ['Cập nhật panel', true], 'admin_sys_ota_rollback' => ['Quay lại bản panel cũ', true],
    'admin_plugin_install' => ['Cài plugin', true], 'admin_plugin_upload' => ['Tải lên plugin', true], 'admin_plugin_delete' => ['Xoá plugin', true],
    'admin_theme_install_url' => ['Cài giao diện từ URL', true], 'admin_theme_upload' => ['Tải lên giao diện', true], 'admin_guard_backup_delete' => ['Xoá bản sao lưu', true],
];
function guardDangerKeys(): array {
    $j = json_decode((string)setting('appr_actions', ''), true);
    return is_array($j) ? array_values(array_intersect(array_keys(GUARD_DANGER), $j)) : array_keys(array_filter(GUARD_DANGER, fn($v) => $v[1]));
}
function guardApprKey(string $action): string {
    $in = input();
    $sub = match ($action) { 'admin_pt_account' => (string)($in['op'] ?? ''), 'admin_pt_accounts_bulk' => (string)($in['op'] ?? ''), 'admin_px_user_action' => (string)($in['what'] ?? ''), default => '' };
    return $sub !== '' ? "$action:$sub" : $action;
}
/** Thao tác nguy hiểm của quản trị viên phụ / API token → tạo yêu cầu duyệt thay vì chạy ngay */
function guardApprovalGate(string $action): void {
    if (!empty($GLOBALS['__appr_bypass']) || ($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || setting('appr_on', '0') !== '1') return;
    $key = guardApprKey($action);
    if (!in_array($key, guardDangerKeys(), true)) return;
    try { $a = ptMe(); } catch (\Throwable $e) { return; }
    if (!$a || ($a['role'] ?? '') !== 'admin') return;
    if (vpnOwner($a) && empty($a['_token'])) return;   // chủ trang thao tác trực tiếp
    requirePost();
    $payload = ['input' => input(), 'get' => $_GET];
    $sum = GUARD_DANGER[$key][0] . guardApprSummary($key, input());
    $s = db()->prepare("SELECT id FROM pt_approvals WHERE akey = ? AND requester_id = ? AND status = 'pending' AND payload = ?");
    $pj = json_encode($payload, JSON_UNESCAPED_UNICODE); $s->execute([$key, $a['id'], $pj]);
    if ($id = (int)$s->fetchColumn()) out(['error' => "Thao tác này đang chờ chủ trang duyệt (yêu cầu #$id).", 'code' => 'approval_pending', 'approval' => $id], 409);
    db()->prepare('INSERT INTO pt_approvals (action, akey, summary, payload, requester_id, requester, ip, created_at) VALUES (?,?,?,?,?,?,?,?)')
        ->execute([$action, $key, mb_substr($sum, 0, 300), $pj, $a['id'], ($a['_token_name'] ?? '') ? "token:{$a['_token_name']} · {$a['email']}" : $a['email'], clientIp(), lnow()]);
    $id = (int)db()->lastInsertId();
    if (function_exists('ptAdminTg')) ptAdminTg("🔐 Yêu cầu duyệt #$id\n{$a['email']}: $sum\nVào trang quản trị → Bảo mật quản trị để duyệt.");
    out(['error' => "Thao tác nguy hiểm cần chủ trang duyệt — đã gửi yêu cầu #$id.", 'code' => 'approval_required', 'approval' => $id], 409);
}
function guardApprSummary(string $key, array $in): string {
    $id = (int)($in['id'] ?? 0); $extra = '';
    try {
        if (str_starts_with($key, 'admin_pt_account:') && $id && ($acc = ptAcc($id))) $extra = ' · ' . $acc['email'] . ($key === 'admin_pt_account:balance' ? ' · ' . (int)($in['amount'] ?? 0) : '') . ($key === 'admin_pt_account:role' ? ' → ' . ($in['role'] ?? '') : '');
        elseif (in_array($key, ['admin_px_node_del', 'admin_ops_restart'], true) && $id) { $n = db()->prepare('SELECT name FROM px_nodes WHERE id = ?'); $n->execute([$id]); $extra = ' · ' . ($n->fetchColumn() ?: "#$id"); }
        elseif ($key === 'admin_px_ssh_exec') $extra = ' · ' . mb_substr((string)($in['cmd'] ?? ''), 0, 120);
        elseif (str_starts_with($key, 'admin_pt_accounts_bulk')) $extra = ' · ' . (($in['scope'] ?? '') === 'selected' ? count((array)($in['ids'] ?? [])) . ' khách đã chọn' : 'theo bộ lọc');
        elseif ($id) $extra = " · #$id";
    } catch (\Throwable $e) {}
    return $extra;
}
/** Chủ trang duyệt → chạy lại thao tác với dữ liệu đã lưu (ghi nhật ký tên người yêu cầu + người duyệt) */
function guardApprDecide(array $me, int $id, bool $ok, string $note): array {
    $s = db()->prepare('SELECT * FROM pt_approvals WHERE id = ?'); $s->execute([$id]); $r = $s->fetch();
    if (!$r) fail('Không có yêu cầu này.', 404);
    if ($r['status'] !== 'pending') fail('Yêu cầu đã được xử lý.');
    if (strtotime($r['created_at'] . ' UTC') < time() - 86400) { db()->prepare("UPDATE pt_approvals SET status = 'expired' WHERE id = ?")->execute([$id]); fail('Yêu cầu đã quá 24 giờ — người yêu cầu cần gửi lại.'); }
    if (!$ok) {
        $rj = db()->prepare("UPDATE pt_approvals SET status = 'rejected', result = ?, decided_by = ?, decided_at = ? WHERE id = ? AND status = 'pending'");
        $rj->execute([mb_substr($note, 0, 300) ?: null, $me['email'], lnow(), $id]);
        if ($rj->rowCount() !== 1) fail('Yêu cầu đã được xử lý.');
        adminLog('approval', "từ chối yêu cầu #$id của {$r['requester']}: {$r['summary']}");
        return ['ok' => true, 'status' => 'rejected'];
    }
    // Giữ chỗ nguyên tử: hai lần bấm duyệt cùng lúc (hoặc hai tab) không được chạy thao tác hai lần
    $claim = db()->prepare("UPDATE pt_approvals SET status = 'running', decided_by = ?, decided_at = ? WHERE id = ? AND status = 'pending'");
    $claim->execute([$me['email'], lnow(), $id]);
    if ($claim->rowCount() !== 1) fail('Yêu cầu đã được xử lý.');
    $p = json_decode((string)$r['payload'], true) ?: [];
    $GLOBALS['__rq']['input'] = (array)($p['input'] ?? []); $_GET = (array)($p['get'] ?? []);
    $GLOBALS['__appr_bypass'] = true; $GLOBALS['__appr_actor'] = mb_substr($r['requester'] . ' (duyệt: ' . $me['email'] . ')', 0, 190);
    $status = 'approved'; $res = '';
    try { vpn_dispatch((string)$r['action']); }
    catch (\App\Core\ApiResponse $x) {
        $resp = $x->response; $code = $resp->getStatusCode(); $body = json_decode((string)$resp->getContent(), true);
        if ($code >= 400) { $status = 'failed'; $res = is_array($body) ? (string)(is_string($body['error'] ?? null) ? $body['error'] : ($body['error']['message'] ?? json_encode($body))) : 'HTTP ' . $code; }
        else $res = 'OK';
    } catch (\Throwable $e) { $status = 'failed'; $res = $e->getMessage(); }
    unset($GLOBALS['__appr_bypass'], $GLOBALS['__appr_actor']);
    db()->prepare('UPDATE pt_approvals SET status = ?, result = ?, decided_by = ?, decided_at = ? WHERE id = ?')->execute([$status, mb_substr($res, 0, 500), $me['email'], lnow(), $id]);
    $GLOBALS['ADMIN_ACTOR'] = 'khách:' . $me['email'];
    adminLog('approval', ($status === 'approved' ? 'duyệt' : 'duyệt nhưng lỗi') . " yêu cầu #$id của {$r['requester']}: {$r['summary']}");
    return ['ok' => $status === 'approved', 'status' => $status, 'result' => $res];
}
function guardApprOut(array $r): array {
    return ['id' => (int)$r['id'], 'key' => $r['akey'], 'summary' => $r['summary'], 'requester' => $r['requester'], 'ip' => $r['ip'], 'status' => $r['status'], 'result' => $r['result'],
        'decided_by' => $r['decided_by'], 'decided_at' => iso($r['decided_at']), 'at' => iso($r['created_at'])];
}

/* ======================= 2. Sao lưu / khôi phục ======================= */
const GUARD_BK_SKIP = ['cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'migrations', 'px_node_metrics', 'sqlite_sequence'];
function guardBkDir(): string { $d = storage_path('app/backups/panel'); if (!is_dir($d)) @mkdir($d, 0750, true); return $d; }
function guardBkTables(): array {
    $pdo = db();
    $t = isMysql() ? $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) : $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN);
    return array_values(array_diff(array_map('strval', $t), GUARD_BK_SKIP));
}
function guardQ(string $t): string { return isMysql() ? '`' . str_replace('`', '', $t) . '`' : '"' . str_replace('"', '', $t) . '"'; }
function guardBkCreate(string $note, string $by): array {
    @set_time_limit(900);
    if (!function_exists('gzopen')) fail('Máy chủ thiếu zlib — không nén được bản sao lưu.', 500);
    $name = 'lvbk-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.ndjson.gz';
    $path = guardBkDir() . '/' . $name; $gz = gzopen($path, 'wb6');
    if (!$gz) fail('Không ghi được tệp sao lưu (kiểm tra quyền thư mục storage/app/backups).', 500);
    $pdo = db(); $tables = guardBkTables(); $rows = 0;
    $J = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    gzwrite($gz, $J(['lv' => 1, 'app' => 'levals-vpn', 'ver' => (string)config('app.version'), 'driver' => isMysql() ? 'mysql' : 'sqlite', 'at' => gmdate('c'), 'tables' => count($tables), 'note' => mb_substr($note, 0, 200), 'by' => $by]));
    try {
        if (isMysql()) $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        foreach ($tables as $t) {
            $st = $pdo->query('SELECT * FROM ' . guardQ($t));
            $first = true; $n = 0;
            while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
                if ($first) { gzwrite($gz, $J(['t' => $t, 'c' => array_keys($r)])); $first = false; }
                $vals = array_map(fn($v) => is_string($v) && !mb_check_encoding($v, 'UTF-8') ? ['b64' => base64_encode($v)] : $v, array_values($r));
                gzwrite($gz, $J(['r' => $vals])); $n++;
            }
            $st->closeCursor();
            if ($first) gzwrite($gz, $J(['t' => $t, 'c' => []]));
            $rows += $n;
        }
    } finally { if (isMysql()) $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true); gzclose($gz); }
    @chmod($path, 0640);
    guardBkPrune();
    adminLog('backup', "tạo bản sao lưu $name (" . count($tables) . " bảng, $rows dòng)" . ($note ? " · $note" : ''));
    return ['name' => $name, 'size' => filesize($path), 'tables' => count($tables), 'rows' => $rows];
}
function guardBkPrune(): void {
    $keep = max(1, min(100, (int)setting('bk_keep', '10')));
    $files = glob(guardBkDir() . '/lvbk-*.ndjson.gz') ?: []; rsort($files);
    // Bản an toàn (lvbk-safety-*) tính riêng — trước đây chúng chiếm chỗ trong số bản thường được giữ
    $regular = array_values(array_filter($files, fn($f) => !str_contains($f, '-safety-')));
    $safety = array_values(array_filter($files, fn($f) => str_contains($f, '-safety-')));
    foreach (array_slice($regular, $keep) as $f) @unlink($f);
    foreach (array_slice($safety, 3) as $f) @unlink($f);
}
function guardBkFile(string $name): string {
    if (!preg_match('/^lvbk-[0-9A-Za-z-]+\.ndjson\.gz$/D', $name)) fail('Tên tệp không hợp lệ.');
    $p = guardBkDir() . '/' . $name; if (!is_file($p)) fail('Không có bản sao lưu này.', 404);
    return $p;
}
function guardBkMeta(string $path): ?array {
    $gz = @gzopen($path, 'rb'); if (!$gz) return null;
    $line = gzgets($gz, 65536); gzclose($gz);
    $m = json_decode((string)$line, true);
    return is_array($m) && ($m['lv'] ?? 0) === 1 ? $m : null;
}
function guardBkList(): array {
    $out = [];
    foreach (glob(guardBkDir() . '/lvbk-*.ndjson.gz') ?: [] as $f) {
        $m = guardBkMeta($f);
        $out[] = ['name' => basename($f), 'size' => filesize($f), 'at' => $m['at'] ?? gmdate('c', filemtime($f)), 'ver' => $m['ver'] ?? null, 'driver' => $m['driver'] ?? null, 'tables' => $m['tables'] ?? null,
            'note' => $m['note'] ?? '', 'by' => $m['by'] ?? null, 'safety' => str_contains($f, '-safety-'), 'valid' => $m !== null];
    }
    usort($out, fn($a, $b) => strcmp($b['at'], $a['at']));
    return $out;
}
/** Khôi phục: tạo bản an toàn trước, rồi thay dữ liệu từng bảng (chỉ các cột còn tồn tại) trong giao dịch */
function guardBkRestore(string $path, string $by): array {
    @set_time_limit(1800);
    $meta = guardBkMeta($path); if (!$meta) fail('Tệp không phải bản sao lưu Levals hợp lệ.');
    $safe = guardBkCreate('Bản an toàn trước khi khôi phục', $by);
    @rename(guardBkDir() . '/' . $safe['name'], guardBkDir() . '/' . ($safeName = str_replace('lvbk-', 'lvbk-safety-', $safe['name'])));
    $pdo = db(); $have = array_flip(guardBkTables());
    $colsOf = function (string $t) use ($pdo): array {
        return isMysql() ? array_map(fn($r) => $r['Field'], $pdo->query('SHOW COLUMNS FROM ' . guardQ($t))->fetchAll()) : array_map(fn($r) => $r['name'], $pdo->query('PRAGMA table_info(' . guardQ($t) . ')')->fetchAll());
    };
    $gz = gzopen($path, 'rb'); gzgets($gz, 65536);
    $stat = ['tables' => 0, 'rows' => 0, 'skipped' => []]; $cur = null; $map = []; $buf = [];
    $flush = function () use (&$buf, &$cur, &$map, $pdo, &$stat) {
        if (!$buf || !$cur) return;
        $cols = array_values(array_filter($map, fn($x) => $x !== null));
        $sql = 'INSERT INTO ' . guardQ($cur) . ' (' . implode(',', array_map('guardQ', array_keys(array_filter($map, fn($x) => $x !== null)))) . ') VALUES ';
        $ph = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
        foreach (array_chunk($buf, 200) as $chunk) {
            $args = []; foreach ($chunk as $row) foreach ($cols as $i) $args[] = $row[$i];
            $pdo->prepare($sql . implode(',', array_fill(0, count($chunk), $ph)))->execute($args);
            $stat['rows'] += count($chunk);
        }
        $buf = [];
    };
    if (!isMysql()) $pdo->exec('PRAGMA foreign_keys = OFF'); else $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    $pdo->beginTransaction();
    try {
        while (($line = gzgets($gz, 64 * 1048576)) !== false) {
            $j = json_decode($line, true); if (!is_array($j)) continue;
            if (isset($j['t'])) {
                $flush(); $t = (string)$j['t'];
                if (!isset($have[$t]) || in_array($t, GUARD_BK_SKIP, true)) { $stat['skipped'][] = $t; $cur = null; continue; }
                $cur = $t; $exist = array_flip($colsOf($t)); $map = [];
                foreach ((array)$j['c'] as $i => $c) $map[(string)$c] = isset($exist[$c]) ? $i : null;
                $pdo->exec('DELETE FROM ' . guardQ($t)); $stat['tables']++;
                continue;
            }
            if ($cur && isset($j['r'])) { $buf[] = array_map(fn($v) => is_array($v) && isset($v['b64']) ? base64_decode($v['b64']) : $v, $j['r']); if (count($buf) >= 1000) $flush(); }
        }
        $flush();
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        gzclose($gz);
        if (!isMysql()) $pdo->exec('PRAGMA foreign_keys = ON'); else $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        fail('Khôi phục thất bại, dữ liệu giữ nguyên: ' . mb_substr($e->getMessage(), 0, 200), 500);
    }
    gzclose($gz);
    if (!isMysql()) $pdo->exec('PRAGMA foreign_keys = ON'); else $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    if (isMysql() === false) { try { $pdo->exec("DELETE FROM sqlite_sequence"); } catch (\Throwable $e) {} }
    if (function_exists('pxUsersBump')) pxUsersBump();
    try { cache()->forget('vpn:settings'); } catch (\Throwable $e) {}
    $GLOBALS['ADMIN_ACTOR'] ??= $by;
    adminLog('backup', 'khôi phục từ ' . basename($path) . " ({$stat['tables']} bảng, {$stat['rows']} dòng) · bản an toàn: $safeName");
    return $stat + ['safety' => $safeName, 'from' => $meta];
}
/* ---------- 2.45: gửi bản sao lưu ra ngoài máy chủ (Telegram), mã hoá AES-256-GCM bằng mật khẩu của chủ trang ---------- */
const GUARD_ENC_MAGIC = 'LVBKENC1';
const GUARD_TG_MAX = 49 * 1048576;   // Bot API: sendDocument tối đa 50 MB
function guardBkPass(): string {
    $v = (string)setting('bk_off_pass', ''); if ($v === '') return '';
    try { return (string)decrypt($v); } catch (\Throwable $e) { return ''; }
}
function guardBkKey(string $pass, string $salt): string { return hash_pbkdf2('sha256', $pass, $salt, 200000, 32, true); }
/** Mã hoá tệp sao lưu → tệp .lvenc (MAGIC | salt 16 | iv 12 | tag 16 | dữ liệu) */
function guardBkEncrypt(string $src, string $dst, string $pass): void {
    $plain = file_get_contents($src); if ($plain === false) throw new \RuntimeException('không đọc được tệp sao lưu');
    $salt = random_bytes(16); $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', guardBkKey($pass, $salt), OPENSSL_RAW_DATA, $iv, $tag, GUARD_ENC_MAGIC, 16);
    if ($ct === false) throw new \RuntimeException('mã hoá thất bại');
    if (file_put_contents($dst, GUARD_ENC_MAGIC . $salt . $iv . $tag . $ct) === false) throw new \RuntimeException('không ghi được tệp mã hoá');
}
function guardBkIsEnc(string $path): bool { $h = @fopen($path, 'rb'); if (!$h) return false; $m = fread($h, 8); fclose($h); return $m === GUARD_ENC_MAGIC; }
function guardBkDecrypt(string $src, string $dst, string $pass): void {
    $raw = file_get_contents($src);
    if ($raw === false || strlen($raw) < 52 || substr($raw, 0, 8) !== GUARD_ENC_MAGIC) fail('Tệp không phải bản sao lưu mã hoá của Levals.');
    $salt = substr($raw, 8, 16); $iv = substr($raw, 24, 12); $tag = substr($raw, 36, 16);
    $plain = openssl_decrypt(substr($raw, 52), 'aes-256-gcm', guardBkKey($pass, $salt), OPENSSL_RAW_DATA, $iv, $tag, GUARD_ENC_MAGIC);
    if ($plain === false) fail('Sai mật khẩu giải mã hoặc tệp đã bị sửa.');
    if (file_put_contents($dst, $plain) === false) fail('Không ghi được tệp giải mã.', 500);
}
function guardBkOffCfg(): array {
    return ['tg' => setting('bk_off_tg', '0') === '1', 'chat' => (string)setting('bk_off_chat', ''), 'has_pass' => setting('bk_off_pass', '') !== '',
        'last' => json_decode((string)setting('bk_off_last', ''), true) ?: null, 'tg_ready' => function_exists('ptCfg') && ptCfg('pt_tg_token') !== '',
        // 2.58: S3 / Cloudflare R2 / Backblaze B2 / MinIO
        's3' => setting('bk_s3', '0') === '1', 's3_endpoint' => (string)setting('bk_s3_endpoint', ''), 's3_region' => (string)setting('bk_s3_region', 'auto'),
        's3_bucket' => (string)setting('bk_s3_bucket', ''), 's3_prefix' => (string)setting('bk_s3_prefix', 'levals/'), 's3_key' => (string)setting('bk_s3_key', ''),
        's3_has_secret' => setting('bk_s3_secret', '') !== '', 's3_keep' => (int)setting('bk_s3_keep', '30'),
        's3_last' => json_decode((string)setting('bk_s3_last', ''), true) ?: null, 'verify_last' => json_decode((string)setting('bk_verify_last', ''), true) ?: null];
}

/* ---------- 2.58 · Đích S3 tương thích (AWS S3, Cloudflare R2, Backblaze B2, MinIO…) — ký AWS SigV4, đường dẫn kiểu path-style ---------- */
function guardS3Secret(): string { $v = (string)setting('bk_s3_secret', ''); if ($v === '') return ''; try { return (string)decrypt($v); } catch (\Throwable $e) { return ''; } }
/** Ký và gửi một yêu cầu S3. Trả [mã HTTP, nội dung] */
function guardS3Req(string $method, string $key, string $body = '', ?array $cfg = null): array {
    $c = $cfg ?? guardBkOffCfg(); $secret = $cfg['secret'] ?? guardS3Secret();
    $ep = rtrim($c['s3_endpoint'], '/'); $u = parse_url($ep); $host = (string)($u['host'] ?? ''); if (($u['scheme'] ?? '') !== 'https' || $host === '') throw new \RuntimeException('Endpoint S3 phải là https://…');
    $region = $c['s3_region'] ?: 'auto'; $path = '/' . rawurlencode($c['s3_bucket']) . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
    $now = gmdate('Ymd\THis\Z'); $day = substr($now, 0, 8); $hash = hash('sha256', $body);
    $hdr = ['host' => $host . (isset($u['port']) ? ':' . $u['port'] : ''), 'x-amz-content-sha256' => $hash, 'x-amz-date' => $now];
    ksort($hdr);
    $canonH = ''; foreach ($hdr as $k => $v) $canonH .= "$k:" . trim($v) . "\n";
    $signed = implode(';', array_keys($hdr));
    $creq = "$method\n$path\n\n$canonH\n$signed\n$hash";
    $scope = "$day/$region/s3/aws4_request";
    $sts = "AWS4-HMAC-SHA256\n$now\n$scope\n" . hash('sha256', $creq);
    $k = hash_hmac('sha256', $day, 'AWS4' . $secret, true); $k = hash_hmac('sha256', $region, $k, true); $k = hash_hmac('sha256', 's3', $k, true); $k = hash_hmac('sha256', 'aws4_request', $k, true);
    $sig = hash_hmac('sha256', $sts, $k);
    $auth = "AWS4-HMAC-SHA256 Credential={$c['s3_key']}/$scope, SignedHeaders=$signed, Signature=$sig";
    $headers = ["Authorization: $auth", "x-amz-content-sha256: $hash", "x-amz-date: $now"] + ($method === 'PUT' ? [3 => 'Content-Type: application/octet-stream'] : []);
    [$code, $raw] = ptHttp($ep . $path, $method, $method === 'PUT' ? $body : null, array_values($headers), 300);
    return [$code, (string)$raw];
}
/** Tải một bản đã mã hoá lên S3, xoá bớt bản cũ (giữ N bản gần nhất do panel đã tải lên) */
function guardBkS3(string $encPath, string $name): array {
    $c = guardBkOffCfg(); $key = rtrim($c['s3_prefix'], '/') . '/' . $name;
    $key = ltrim($key, '/');
    $body = file_get_contents($encPath); if ($body === false) throw new \RuntimeException('không đọc được tệp mã hoá');
    [$code, $raw] = guardS3Req('PUT', $key, $body);
    if ($code < 200 || $code >= 300) throw new \RuntimeException('S3 từ chối (HTTP ' . $code . ')' . (preg_match('#<Message>([^<]{1,160})</Message>#', $raw, $m) ? ': ' . $m[1] : ''));
    $list = json_decode((string)setting('bk_s3_keys', ''), true) ?: []; array_unshift($list, $key); $list = array_values(array_unique($list));
    $keep = max(3, min(365, $c['s3_keep'] ?: 30));
    foreach (array_slice($list, $keep) as $old) { try { guardS3Req('DELETE', $old); } catch (\Throwable $e) {} }
    setSetting('bk_s3_keys', json_encode(array_slice($list, 0, $keep)));
    return ['key' => $key, 'bytes' => strlen($body)];
}
/** Kiểm tra khôi phục: giải mã bản vừa mã hoá, so mã băm với bản gốc, đọc được phần đầu (bảng, số dòng) */
function guardBkVerify(string $src, string $enc, string $pass): array {
    $tmp = sys_get_temp_dir() . '/lvverify-' . bin2hex(random_bytes(4)) . '.gz';
    try {
        guardBkDecrypt($enc, $tmp, $pass);
        $same = hash_file('sha256', $tmp) === hash_file('sha256', $src);
        $meta = guardBkMeta($tmp);
        $r = ['ok' => $same && $meta !== null, 'same' => $same, 'tables' => (int)($meta['tables'] ?? 0), 'ver' => (string)($meta['ver'] ?? ''), 'name' => basename($src), 'at' => gmdate('c')];
    } catch (\Throwable $e) { $r = ['ok' => false, 'err' => mb_substr($e->getMessage(), 0, 160), 'name' => basename($src), 'at' => gmdate('c')]; }
    finally { @unlink($tmp); }
    setSetting('bk_verify_last', json_encode($r, JSON_UNESCAPED_UNICODE));
    return $r;
}
/** Gửi một bản sao lưu lên Telegram (đã mã hoá). Trả kết quả và lưu trạng thái lần gửi gần nhất. */
function guardBkOffsite(string $path, bool $force = false): array {
    $c = guardBkOffCfg();
    // 2.58: S3 chạy độc lập với Telegram; "gửi thử" (force) gửi tới mọi đích đã cấu hình
    $s3 = ($c['s3'] || ($force && $c['s3_bucket'] !== '')) ? guardBkOffsiteS3($path) : null;
    if (!$c['tg'] && ($s3 !== null || !$force)) return $s3 ?? ['ok' => false, 'skipped' => true];
    $res = function (bool $ok, string $msg) use ($path): array {
        $r = ['ok' => $ok, 'msg' => $msg, 'name' => basename($path), 'at' => gmdate('c')];
        setSetting('bk_off_last', json_encode($r, JSON_UNESCAPED_UNICODE));
        if (!$ok && function_exists('ptAdminTg')) ptAdminTg('⚠️ Gửi bản sao lưu ra ngoài thất bại: ' . $msg);
        return $r;
    };
    $tok = function_exists('ptCfg') ? ptCfg('pt_tg_token') : '';
    $pass = guardBkPass();
    if ($tok === '') return $res(false, 'chưa cấu hình bot Telegram');
    if ($pass === '') return $res(false, 'chưa đặt mật khẩu mã hoá');
    $chats = $c['chat'] !== '' ? [$c['chat']] : (function_exists('ptAdminChats') ? array_slice(ptAdminChats(), 0, 1) : []);
    if (!$chats) return $res(false, 'chưa có chat Telegram nhận bản sao lưu');
    $enc = sys_get_temp_dir() . '/' . basename($path, '.ndjson.gz') . '.lvenc';
    try {
        guardBkEncrypt($path, $enc, $pass);
        if (filesize($enc) > GUARD_TG_MAX) return $res(false, 'bản sao lưu ' . round(filesize($enc) / 1048576, 1) . ' MB vượt giới hạn 50 MB của Telegram');
        $meta = guardBkMeta($path) ?? [];
        $cap = "🗄 Sao lưu Levals · " . ($meta['at'] ?? gmdate('c')) . "\nBản {$meta['ver']} · {$meta['tables']} bảng" . (!empty($meta['note']) ? " · {$meta['note']}" : '') . "\nĐã mã hoá AES-256-GCM. Khôi phục: Bảo mật → Sao lưu → tải tệp này lên + nhập mật khẩu.";
        [$code, , $j] = ptHttp("https://api.telegram.org/bot$tok/sendDocument", 'POST',
            ['chat_id' => $chats[0], 'caption' => mb_substr($cap, 0, 1000), 'document' => new \CURLFile($enc, 'application/octet-stream', basename($enc))], [], 180);
        if (empty($j['ok'])) return $res(false, 'Telegram từ chối: ' . (is_array($j) ? (string)($j['description'] ?? 'HTTP ' . $code) : 'không kết nối được (HTTP ' . $code . ')'));
        adminLog('backup', 'đã gửi bản sao lưu ' . basename($path) . ' lên Telegram (mã hoá)');
        return $res(true, 'đã gửi lên Telegram');
    } catch (\Throwable $e) { return $res(false, mb_substr($e->getMessage(), 0, 200)); }
    finally { @unlink($enc); }
}

/** 2.58: mã hoá → kiểm tra khôi phục → tải lên S3. Lỗi thì báo Telegram */
function guardBkOffsiteS3(string $path): array {
    $pass = guardBkPass();
    $res = function (bool $ok, string $msg, array $extra = []) use ($path): array {
        $r = ['ok' => $ok, 'msg' => $msg, 'name' => basename($path), 'at' => gmdate('c')] + $extra;
        setSetting('bk_s3_last', json_encode($r, JSON_UNESCAPED_UNICODE));
        if (!$ok && function_exists('ptAdminTg')) ptAdminTg('⚠️ Sao lưu lên S3 thất bại: ' . $msg);
        return $r;
    };
    if ($pass === '') return $res(false, 'chưa đặt mật khẩu mã hoá');
    $c = guardBkOffCfg(); if ($c['s3_bucket'] === '' || $c['s3_key'] === '' || guardS3Secret() === '') return $res(false, 'chưa cấu hình đủ S3 (endpoint, bucket, khoá)');
    $enc = sys_get_temp_dir() . '/' . basename($path, '.ndjson.gz') . '.lvenc';
    try {
        guardBkEncrypt($path, $enc, $pass);
        $v = guardBkVerify($path, $enc, $pass);
        if (!$v['ok']) return $res(false, 'kiểm tra khôi phục không đạt — không tải lên', ['verify' => $v]);
        $up = guardBkS3($enc, basename($enc));
        adminLog('backup', 'đã tải bản sao lưu ' . basename($path) . ' lên S3 (' . $up['key'] . ', mã hoá, đã kiểm tra khôi phục)');
        return $res(true, 'đã tải lên ' . $up['key'], ['bytes' => $up['bytes'], 'verify' => $v]);
    } catch (\Throwable $e) { return $res(false, mb_substr($e->getMessage(), 0, 200)); }
    finally { @unlink($enc); }
}

/** Sao lưu tự động hằng ngày (gọi trong vpnTick) */
function guardBkTick(): array {
    if (setting('bk_auto', '0') !== '1') return [];
    $h = max(0, min(23, (int)setting('bk_hour', '19')));   // 19 UTC = 02:00 giờ Việt Nam
    if ((int)gmdate('G') !== $h || setting('bk_last_day', '') === gmdate('Y-m-d')) return [];
    setSetting('bk_last_day', gmdate('Y-m-d'));
    try { $r = guardBkCreate('Tự động hằng ngày', 'auto'); guardBkOffsite(guardBkDir() . '/' . $r['name']); return ['backup:' . $r['name']]; }
    catch (\Throwable $e) { if (function_exists('ptAdminTg')) ptAdminTg('⚠️ Sao lưu tự động thất bại: ' . $e->getMessage()); return []; }
}

/* ======================= 3. Khởi động lại node ======================= */
/** Đặt lệnh chờ cho node; panel gửi kèm phản hồi API kế tiếp (header X-Levals-Cmd) */
function guardNodeCmd(int $nodeId, string $cmd): void {
    // 2.46: gộp nhiều lệnh chờ (vd. "flush_dns;reprobe"), restart luôn chạy cuối
    $k = 'node_cmd:' . $nodeId; $cur = array_filter(explode(';', (string)cache()->get($k)));
    if (!in_array($cmd, $cur, true)) $cur[] = $cmd;
    usort($cur, fn($a, $b) => ($a === 'restart') <=> ($b === 'restart'));
    cache()->put($k, implode(';', array_slice($cur, 0, 8)), 600);
}
function guardNodeCmdTake(int $nodeId): ?string {
    $c = cache()->pull('node_cmd:' . $nodeId); if (!$c) return null;   // lấy và xoá trong một bước
    if (function_exists('opsEvent')) opsEvent($nodeId, 'restart', 'info', 'Node đã nhận lệnh: ' . preg_replace('/\b(diag|access|speedtest):[^;]*/', '$1', (string)$c));
    return (string)$c;
}
function guardRestart(int $id, string $via, string $by): array {
    $s = db()->prepare('SELECT * FROM px_nodes WHERE id = ?'); $s->execute([$id]); $n = $s->fetch();
    if (!$n) fail('Không có node này.', 404);
    if ($n['parent_id']) fail('Node trung chuyển không có agent riêng — khởi động lại node cha.');
    if ($via === 'ssh') {
        $mid = (int)($n['machine_id'] ?? 0); if (!$mid) fail('Node chưa gắn máy chủ có SSH — dùng cách "qua kênh node".');
        $creds = function_exists('pxMachineSshCreds') ? pxMachineSshCreds($mid) : null; if (!$creds) fail('Máy chủ chưa lưu thông tin SSH.');
        $kernel = (string)($n['kernel'] ?? '');
        $cmd = $kernel === 'xray' ? 'systemctl restart xray 2>&1; systemctl is-active xray'
            : 'u=$(systemctl list-units --type=service --all --no-legend "levals-node*" "levalsnode*" 2>/dev/null | awk \'{print $1}\' | head -n 5); [ -z "$u" ] && u=levals-node; for x in $u; do systemctl restart "$x" 2>&1; echo "$x: $(systemctl is-active "$x")"; done';
        try {
            $ssh = \App\WebSocket\SshBridge::connectAndLogin($creds, 8); $ssh->setTimeout(40);
            $outp = (string)$ssh->exec($cmd); $code = (int)$ssh->getExitStatus(); $ssh->disconnect();
        } catch (\Throwable $e) { fail('SSH lỗi: ' . $e->getMessage(), 502); }
        opsEvent($id, 'restart', $code === 0 ? 'info' : 'warn', 'Khởi động lại qua SSH · ' . $by . ' · ' . mb_substr(trim($outp), 0, 150));
        adminLog('px_node', "khởi động lại node #$id {$n['name']} qua SSH");
        return ['ok' => $code === 0, 'output' => mb_substr($outp, 0, 2000), 'via' => 'ssh'];
    }
    if (($n['kernel'] ?? '') === 'xray') fail('Node Xray không nhận lệnh qua kênh node — dùng SSH.');
    guardNodeCmd($id, 'restart');
    opsEvent($id, 'restart', 'info', 'Đã gửi lệnh khởi động lại agent · ' . $by . ' (node nhận ở lần gọi API kế tiếp)');
    adminLog('px_node', "gửi lệnh khởi động lại node #$id {$n['name']}");
    return ['ok' => true, 'via' => 'agent', 'message' => 'Đã xếp lệnh — node levals-node ≥ 0.47 sẽ khởi động lại trong khoảng ' . pxIntervals()['push_interval'] . ' giây.'];
}

/* ======================= 4. Smart Node Scheduler ======================= */
function schedCfg(): array {
    $d = ['on' => false, 'w_cpu' => 30, 'w_mem' => 15, 'w_bw' => 25, 'w_users' => 30, 'cap_users' => 0, 'cap_cpu' => 95, 'hide_full' => false, 'sticky' => true, 'top' => 0, 'same_country' => true, 'caps' => []];
    $j = json_decode((string)setting('sched_cfg', ''), true);
    $c = is_array($j) ? array_merge($d, array_intersect_key($j, $d)) : $d;
    $c['caps'] = array_map('intval', (array)$c['caps']);
    return $c;
}
/** Điểm tải từng node gốc (0 = rảnh, 100 = quá tải) và trạng thái đầy */
function schedScores(?array $cfg = null): array {
    $cfg ??= schedCfg();
    $rq = &rq(); if (isset($rq['sched_scores'])) return $rq['sched_scores'];
    $nodes = array_values(array_filter(opsNodes(), fn($n) => $n['parent_id'] === null));
    $bwMax = max(1, ...array_map(fn($n) => $n['up'] + $n['down'], $nodes ?: [['up' => 1, 'down' => 0]]));
    $uMax = max(1, ...array_map(fn($n) => $n['users'], $nodes ?: [['users' => 1]]));
    $wSum = max(1, $cfg['w_cpu'] + $cfg['w_mem'] + $cfg['w_bw'] + $cfg['w_users']);
    $out = [];
    foreach ($nodes as $n) {
        $cap = (int)($cfg['caps'][$n['id']] ?? $cfg['cap_users']);
        $usersPct = $cap > 0 ? min(100, $n['users'] / $cap * 100) : $n['users'] / $uMax * 100;
        $score = $n['state'] === 'online' ? round(($cfg['w_cpu'] * $n['cpu'] + $cfg['w_mem'] * $n['mem'] + $cfg['w_bw'] * (($n['up'] + $n['down']) / $bwMax * 100) + $cfg['w_users'] * $usersPct) / $wSum, 1) : 999.0;
        $full = $n['state'] === 'online' && (($cap > 0 && $n['users'] >= $cap) || ($cfg['cap_cpu'] > 0 && $n['cpu'] >= $cfg['cap_cpu']));
        $out[$n['id']] = ['id' => $n['id'], 'name' => $n['name'], 'country' => $n['country'], 'state' => $n['state'], 'maintenance' => $n['maintenance'], 'cpu' => $n['cpu'], 'mem' => $n['mem'],
            'bw' => $n['up'] + $n['down'], 'users' => $n['users'], 'cap' => $cap, 'score' => $score, 'full' => $full];
    }
    return $rq['sched_scores'] = $out;
}
/** Xếp node trong link đăng ký: node đang dùng (giữ kết nối) → node chưa đầy theo điểm tăng dần → node đầy / chết cuối cùng */
function schedOrder(array $servers, ?array $u): ?array {
    $cfg = schedCfg(); if (!$cfg['on'] || count($servers) < 2) return null;
    $sc = schedScores($cfg); $cc = function_exists('ptVisitorCountry') ? strtoupper((string)(ptVisitorCountry() ?? '')) : '';
    $mine = [];
    if ($cfg['sticky'] && $u && !empty($u['id'])) {
        try { $s = db()->prepare('SELECT node_id FROM px_alive WHERE user_id = ? AND at >= ?'); $s->execute([(int)$u['id'], gmdate('Y-m-d H:i:s', time() - 3 * pxIntervals()['push_interval'] - 60)]); $mine = array_flip(array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN))); } catch (\Throwable $e) {}
    }
    $rows = [];
    foreach ($servers as $i => $n) {
        $root = (int)(!empty($n['parent_id']) ? $n['parent_id'] : ($n['id'] ?? 0)); $x = $sc[$root] ?? null;
        $isMine = isset($mine[$root]);
        $rows[] = ['n' => $n, 'i' => $i, 'mine' => $isMine ? 1 : 0, 'dead' => $x && $x['state'] !== 'online' ? 1 : 0, 'full' => $x && $x['full'] && !$isMine ? 1 : 0,
            'same' => $cfg['same_country'] && $cc !== '' && strtoupper((string)($n['country'] ?? '')) === $cc ? 1 : 0, 'score' => $x['score'] ?? 50.0];
    }
    $alive = array_filter($rows, fn($r) => !$r['dead']);
    if ($alive) $rows = array_values($alive);
    if ($cfg['hide_full'] && array_filter($rows, fn($r) => !$r['full'])) $rows = array_values(array_filter($rows, fn($r) => !$r['full']));
    usort($rows, fn($a, $b) => [$b['mine'], $a['full'], $b['same'], $a['score'], $a['i']] <=> [$a['mine'], $b['full'], $a['same'], $b['score'], $b['i']]);
    if ($cfg['top'] > 0) $rows = array_slice($rows, 0, max($cfg['top'], count(array_filter($rows, fn($r) => $r['mine']))));
    return array_map(function ($r) { $n = $r['n']; unset($n['__last_check'], $n['__load'], $n['__cpu']); return $n; }, $rows);
}
/** Đề xuất cân bằng: node quá tải → node còn trống, kèm số người nên chuyển */
function schedPlan(): array {
    $sc = array_values(array_filter(schedScores(), fn($x) => $x['state'] === 'online' && !$x['maintenance']));
    if (count($sc) < 2) return [];
    $avg = array_sum(array_column($sc, 'users')) / count($sc); $plan = [];
    $hot = array_filter($sc, fn($x) => $x['full'] || ($avg >= 3 && $x['users'] > 1.5 * $avg) || $x['score'] >= 75);
    $cold = array_values(array_filter($sc, fn($x) => !$x['full'] && $x['score'] < 60 && $x['users'] < $avg));
    usort($cold, fn($a, $b) => $a['score'] <=> $b['score']);
    foreach ($hot as $h) {
        if (!$cold) break;
        $move = max(1, (int)round($h['users'] - $avg));
        $to = $cold[0];
        $plan[] = ['from' => $h['name'], 'from_id' => $h['id'], 'to' => $to['name'], 'to_id' => $to['id'], 'users' => $move, 'why' => $h['full'] ? 'đầy sức chứa' : ($h['score'] >= 75 ? "điểm tải {$h['score']}" : "gánh {$h['users']} người (trung bình " . round($avg) . ')')];
    }
    return $plan;
}

/* ======================= Định tuyến admin_guard_* ======================= */
function guardAdminRoute(string $action): never {
    requireAdmin(); $me = ptMe(); $pdo = db(); $owner = vpnOwner($me) && empty($me['_token']);
    $mustOwner = function () use ($owner) { if (!$owner) fail('Chỉ chủ trang mới làm được thao tác này.', 403); };
    switch ($action) {
    case 'admin_guard_info':
        session_write_close_compat();
        $tq = $owner ? 'SELECT t.*, a.email FROM pt_api_tokens t LEFT JOIN pt_accounts a ON a.id = t.account_id ORDER BY t.id DESC' : 'SELECT t.*, a.email FROM pt_api_tokens t LEFT JOIN pt_accounts a ON a.id = t.account_id WHERE t.account_id = ' . (int)$me['id'] . ' ORDER BY t.id DESC';
        $ap = $pdo->query('SELECT * FROM pt_approvals ORDER BY id DESC LIMIT 100')->fetchAll();
        if (!$owner) $ap = array_values(array_filter($ap, fn($r) => (int)$r['requester_id'] === (int)$me['id']));
        out(['owner' => $owner, 'ip' => clientIp(), 'ips' => implode("\n", guardAdminIps()), 'tokens' => array_map('guardTokenOut', $pdo->query($tq)->fetchAll()),
            'appr_on' => setting('appr_on', '0') === '1', 'danger' => array_map(fn($k, $v) => ['key' => $k, 'title' => $v[0]], array_keys(GUARD_DANGER), GUARD_DANGER), 'danger_on' => guardDangerKeys(),
            'approvals' => array_map('guardApprOut', $ap), 'perms' => SEC_PERMS, 'my_perms' => secPermsOf($me), 'api_base' => vpnSafeOrigin() . '/api/v1']);
    case 'admin_guard_ip':
        requirePost(); $mustOwner();
        $list = guardIpList((string)(input()['ips'] ?? ''));
        foreach ($list as $r) if (!guardValidRule($r)) fail("\"$r\" không phải IP hoặc dải CIDR hợp lệ.");
        if ($list && !guardIpAllowed(clientIp(), $list) && empty(input()['force'])) fail('IP hiện tại của bạn (' . clientIp() . ') không có trong danh sách — lưu sẽ khoá chính bạn. Thêm IP này hoặc xác nhận lưu.', 409);
        setSetting('admin_ip_allow', implode("\n", array_slice($list, 0, 200)));
        adminLog('guard', 'IP whitelist quản trị: ' . ($list ? count($list) . ' mục' : 'tắt'));
        out(['ok' => true]);
    case 'admin_guard_tok_new':
        requirePost(); $in = input();
        $name = lstr('name', 80); if ($name === '') fail('Đặt tên cho token (vd: script giám sát).');
        $mine = secPermsOf($me);
        $perms = is_array($in['perms'] ?? null) ? array_values(array_intersect(SEC_PERMS, $in['perms'], $mine ?? SEC_PERMS)) : null;
        if ($perms !== null && !$perms) fail('Chọn ít nhất một quyền.');
        foreach (($ips = guardIpList((string)($in['ip_allow'] ?? ''))) as $r) if (!guardValidRule($r)) fail("\"$r\" không phải IP hoặc dải CIDR hợp lệ.");
        $days = max(0, min(3650, (int)($in['days'] ?? 90)));
        $prefix = 'lvt_' . substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(12))), 0, 8);
        $secret = substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(40))), 0, 32);
        if (!preg_match('/^lvt_[A-Za-z0-9]{8}$/D', $prefix) || strlen($secret) !== 32) fail('Thử lại.');
        $pdo->prepare('INSERT INTO pt_api_tokens (account_id, name, prefix, token_hash, perms, ip_allow, read_only, expires_at, created_at) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([$me['id'], $name, $prefix, hash('sha256', $prefix . $secret . config('app.key')), $perms === null ? null : json_encode($perms), $ips ? implode("\n", $ips) : null, empty($in['read_only']) ? 0 : 1, $days ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null, lnow()]);
        adminLog('guard', "tạo API token \"$name\" ({$prefix}…)");
        out(['ok' => true, 'token' => $prefix . $secret]);
    case 'admin_guard_tok_revoke':
        requirePost(); $id = int_in('id');
        $s = $pdo->prepare('SELECT * FROM pt_api_tokens WHERE id = ?'); $s->execute([$id]); $t = $s->fetch();
        if (!$t || (!$owner && (int)$t['account_id'] !== (int)$me['id'])) fail('Không có token này.', 404);
        $pdo->prepare('UPDATE pt_api_tokens SET revoked_at = ? WHERE id = ?')->execute([lnow(), $id]);
        adminLog('guard', "thu hồi API token \"{$t['name']}\""); out(['ok' => true]);
    case 'admin_guard_appr_cfg':
        requirePost(); $mustOwner(); $in = input();
        setSetting('appr_on', empty($in['on']) ? '0' : '1');
        if (isset($in['actions'])) setSetting('appr_actions', json_encode(array_values(array_intersect(array_keys(GUARD_DANGER), (array)$in['actions']))));
        adminLog('guard', 'duyệt thao tác nguy hiểm: ' . (empty($in['on']) ? 'tắt' : 'bật')); out(['ok' => true]);
    case 'admin_guard_appr_decide':
        requirePost(); $mustOwner(); $in = input();
        out(guardApprDecide($me, int_in('id'), !empty($in['approve']), (string)($in['note'] ?? '')));
    case 'admin_guard_backup':
        session_write_close_compat(); $mustOwner();
        out(['items' => guardBkList(), 'auto' => setting('bk_auto', '0') === '1', 'hour' => (int)setting('bk_hour', '19'), 'keep' => (int)setting('bk_keep', '10'), 'driver' => isMysql() ? 'mysql' : 'sqlite', 'dir' => 'storage/app/backups/panel', 'offsite' => guardBkOffCfg()]);
    case 'admin_guard_backup_new':
        requirePost(); $mustOwner(); $r = guardBkCreate(lstr('note', 200), (string)$me['email']);
        $off = guardBkOffsite(guardBkDir() . '/' . $r['name']);
        out(['ok' => true] + $r + (empty($off['skipped']) ? ['offsite' => $off] : []));
    case 'admin_guard_backup_offsite':   // 2.45: lưu cấu hình gửi ra ngoài / gửi thử một bản
        requirePost(); $mustOwner(); $in = input();
        if (array_key_exists('tg', $in)) setSetting('bk_off_tg', empty($in['tg']) ? '0' : '1');
        if (array_key_exists('chat', $in)) { $ch = trim((string)$in['chat']); if ($ch !== '' && !preg_match('/^(-?\d{3,20}|@[A-Za-z0-9_]{5,32})$/D', $ch)) fail('Chat ID không hợp lệ (số, ví dụ -1001234567890, hoặc @tenkenh).'); setSetting('bk_off_chat', $ch); }
        if (isset($in['pass']) && (string)$in['pass'] !== '') { if (mb_strlen((string)$in['pass']) < 10) fail('Mật khẩu mã hoá cần ít nhất 10 ký tự.'); setSetting('bk_off_pass', encrypt((string)$in['pass'])); adminLog('backup', 'đổi mật khẩu mã hoá bản sao lưu gửi ra ngoài'); }
        // 2.58: S3 / R2
        if (array_key_exists('s3', $in)) setSetting('bk_s3', empty($in['s3']) ? '0' : '1');
        if (array_key_exists('s3_endpoint', $in)) { $ep = rtrim(trim((string)$in['s3_endpoint']), '/'); if ($ep !== '' && !preg_match('#^https://[A-Za-z0-9.\-]+(:\d{2,5})?$#D', $ep)) fail('Endpoint S3 phải dạng https://tên-miền (vd https://<account>.r2.cloudflarestorage.com).'); setSetting('bk_s3_endpoint', $ep); }
        if (array_key_exists('s3_region', $in)) { $rg = trim((string)$in['s3_region']) ?: 'auto'; if (!preg_match('/^[a-z0-9-]{2,30}$/D', $rg)) fail('Region không hợp lệ (vd auto, us-east-1).'); setSetting('bk_s3_region', $rg); }
        if (array_key_exists('s3_bucket', $in)) { $bk = trim((string)$in['s3_bucket']); if ($bk !== '' && !preg_match('/^[a-z0-9][a-z0-9.\-]{1,62}$/D', $bk)) fail('Tên bucket không hợp lệ.'); setSetting('bk_s3_bucket', $bk); }
        if (array_key_exists('s3_prefix', $in)) { $pf = trim((string)$in['s3_prefix']); if ($pf !== '' && !preg_match('#^[A-Za-z0-9_\-./]{1,80}$#D', $pf)) fail('Thư mục trong bucket chỉ gồm chữ, số, - _ . /'); setSetting('bk_s3_prefix', $pf); }
        if (array_key_exists('s3_key', $in)) setSetting('bk_s3_key', mb_substr(trim((string)$in['s3_key']), 0, 128));
        if (isset($in['s3_secret']) && (string)$in['s3_secret'] !== '' && (string)$in['s3_secret'] !== '••••••') setSetting('bk_s3_secret', encrypt(trim((string)$in['s3_secret'])));
        if (array_key_exists('s3_keep', $in)) setSetting('bk_s3_keep', (string)max(3, min(365, (int)$in['s3_keep'])));
        if (!empty($in['s3']) && (guardBkOffCfg()['s3_bucket'] === '' || guardBkOffCfg()['s3_endpoint'] === '')) fail('Bật S3 cần nhập endpoint và bucket.');
        if (!empty($in['send'])) {
            $name = (string)($in['name'] ?? ''); $items = array_values(array_filter(guardBkList(), fn($x) => $x['valid']));
            $p = $name !== '' ? guardBkFile($name) : ($items ? guardBkDir() . '/' . $items[0]['name'] : null);
            if (!$p) fail('Chưa có bản sao lưu nào để gửi.');
            out(['ok' => true, 'result' => guardBkOffsite($p, true), 'offsite' => guardBkOffCfg()]);
        }
        out(['ok' => true, 'offsite' => guardBkOffCfg()]);
    case 'admin_guard_backup_dl':
        $mustOwner(); $p = guardBkFile((string)($_GET['name'] ?? ''));
        adminLog('backup', 'tải xuống ' . basename($p));
        $res = new \Symfony\Component\HttpFoundation\BinaryFileResponse($p, 200, ['Content-Type' => 'application/gzip', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']);
        $res->setContentDisposition('attachment', basename($p));
        throw new \App\Core\ApiResponse($res);
    case 'admin_guard_backup_delete':
        requirePost(); $mustOwner(); $p = guardBkFile((string)(input()['name'] ?? '')); @unlink($p); adminLog('backup', 'xoá ' . basename($p)); out(['ok' => true]);
    case 'admin_guard_backup_cfg':
        requirePost(); $mustOwner(); $in = input();
        setSetting('bk_auto', empty($in['auto']) ? '0' : '1'); setSetting('bk_hour', (string)max(0, min(23, (int)($in['hour'] ?? 19)))); setSetting('bk_keep', (string)max(1, min(100, (int)($in['keep'] ?? 10))));
        out(['ok' => true]);
    case 'admin_guard_backup_restore':
        requirePost(); $mustOwner();
        if (trim((string)(input()['confirm'] ?? request()->input('confirm', ''))) !== 'KHÔI PHỤC') fail('Gõ KHÔI PHỤC để xác nhận.');
        $name = (string)(input()['name'] ?? request()->input('name', ''));
        if ($name !== '') $path = guardBkFile($name);
        else {
            $up = uploaded('file', 2048 * 1048576); if (!$up) fail('Chọn tệp sao lưu (.ndjson.gz hoặc .lvenc).');
            $path = guardBkDir() . '/lvbk-' . gmdate('Ymd-His') . '-upload.ndjson.gz';
            if (guardBkIsEnc($up['tmp'])) {   // 2.45: bản đã mã hoá (gửi từ Telegram) → giải mã bằng mật khẩu
                $pw = (string)(input()['pass'] ?? request()->input('pass', ''));
                if ($pw === '') fail('Tệp đã mã hoá — nhập mật khẩu giải mã.');
                guardBkDecrypt($up['tmp'], $path, $pw);
            } elseif (!@copy($up['tmp'], $path)) fail('Không lưu được tệp tải lên.', 500);
        }
        out(['ok' => true] + guardBkRestore($path, (string)$me['email']));
    case 'admin_guard_sched':
        session_write_close_compat();
        out(['cfg' => schedCfg(), 'scores' => array_values(schedScores()), 'plan' => schedPlan()]);
    case 'admin_guard_sched_save':
        requirePost(); $in = input(); $d = schedCfg(); $c = [];
        foreach ($d as $k => $v) {
            if ($k === 'caps') { $c[$k] = []; foreach ((array)($in['caps'] ?? []) as $nid => $cap) if ((int)$cap > 0) $c[$k][(string)(int)$nid] = min(100000, (int)$cap); continue; }
            $c[$k] = is_bool($v) ? !empty($in[$k]) : max(0, min($k === 'cap_users' ? 100000 : 100, (int)($in[$k] ?? $v)));
        }
        setSetting('sched_cfg', json_encode($c)); adminLog('sched', 'Smart Node Scheduler: ' . ($c['on'] ? 'bật' : 'tắt'));
        out(['ok' => true, 'cfg' => schedCfg()]);
    }
    fail('Không có chức năng này.', 404);
}
