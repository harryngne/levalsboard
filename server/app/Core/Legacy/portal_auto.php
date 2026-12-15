<?php
/**
 * 2.54 · Levals AutoOps™ — AI & tự động hoá:
 *  1. AI Autopilot: AI rà toàn hệ thống định kỳ và tự xử lý (mức "an toàn" hoặc "toàn quyền"), có giới hạn, nhật ký, hoàn tác
 *  2. AI tự trả lời khách: gửi thẳng trả lời ticket khi AI đủ chắc chắn + khung chat AI trên cổng khách (chuyển nhân viên khi cần)
 *  3. Tự thuê / trả VPS (Vultr · DigitalOcean · Hetzner): quá tải → thuê thêm, tự cài node qua link đăng ký; rảnh lâu → trả
 *  4. AI giữ khách & chống gian lận: chấm điểm rủi ro khi đăng ký, tự gửi ưu đãi giữ chân khách sắp hết hạn / dùng ít đi
 *  5. levals-node 0.63: cài node 1 lệnh (link đăng ký dùng một lần), tự né chặn (đổi cổng), AutoTune, AbuseGuard
 * Cấu hình chung lưu trong setting `auto_cfg` (JSON). Khoá bí mật không bao giờ trả về trình duyệt.
 */

const AU_DEF = [
    'autopilot' => ['on' => false, 'level' => 'safe', 'max_hour' => 6, 'sweep_min' => 30, 'quiet' => ''],
    'tickets' => ['autosend' => false, 'min_conf' => 85, 'max_per_ticket' => 2],
    'chat' => ['on' => false, 'per_hour' => 20, 'tg' => false],
    'sub' => ['personal' => false],   // 2.56: link đăng ký cá nhân hoá
    'weekly' => ['ai' => true],   // 2.56: báo cáo tuần có nhận định AI
    'forecast' => ['alert_days' => 14],   // 2.56: dự báo dung lượng
    'cloud' => ['on' => false, 'provider' => 'vultr', 'token' => '', 'region' => '', 'plan' => '', 'image' => '', 'template_id' => 0, 'max_servers' => 2, 'up_pct' => 80, 'idle_hours' => 24, 'name' => 'auto'],
    'retain' => ['on' => false, 'days_before' => 3, 'drop_pct' => 70, 'coupon_pct' => 15, 'coupon_days' => 7, 'ai_text' => true],
    'risk' => ['on' => false, 'alert_at' => 60, 'block_trial_at' => 50],
    'enroll' => ['license' => ''],
];
const AU_SECRETS = ['cloud.token', 'enroll.license'];
/** 2.56: SNI REALITY phổ biến để node thử khi pool của node ít */
const AU_SNI_DEFAULTS = ['www.microsoft.com', 'www.apple.com', 'dl.google.com', 'www.cloudflare.com', 'addons.mozilla.org', 'www.amazon.com', 'gateway.icloud.com', 'swdist.apple.com', 'www.samsung.com', 'www.nvidia.com', 'www.oracle.com'];
/** Hành động Autopilot được tự chạy theo mức */
const AU_LEVEL_ACTIONS = [
    'safe' => ['node_flush_dns', 'node_reprobe', 'node_sync', 'notify_admin'],
    'full' => ['node_flush_dns', 'node_reprobe', 'node_sync', 'notify_admin', 'node_restart', 'node_maintenance', 'node_evade_port', 'cloud_scale_up'],
];
/** Ticket có các từ này luôn để nhân viên trả lời (tiền bạc / pháp lý) */
const AU_SENSITIVE = '/(hoàn\s*tiền|refund|chargeback|khiếu\s*nại|kiện|luật\s*sư|lawyer|lừa\s*đảo|scam|police|công\s*an|退款|投诉)/iu';
const AU_DISPOSABLE = ['mailinator.com', 'guerrillamail.com', '10minutemail.com', 'tempmail.com', 'temp-mail.org', 'yopmail.com', 'trashmail.com', 'getnada.com', 'sharklasers.com', 'dispostable.com', 'maildrop.cc', 'mohmal.com', 'emailondeck.com', 'fakeinbox.com', 'throwawaymail.com', 'mintemail.com', 'tempail.com', 'moakt.com', 'spamgourmet.com', 'mailnesia.com'];

/* ======================= Cấu hình ======================= */
function auCfg(): array {
    $r = &rq();
    if (!isset($r['au_cfg'])) {
        $j = json_decode((string)setting('auto_cfg', ''), true); $j = is_array($j) ? $j : [];
        $o = [];
        foreach (AU_DEF as $sec => $def) { $cur = is_array($j[$sec] ?? null) ? $j[$sec] : []; $o[$sec] = array_intersect_key($cur, $def) + $def; }
        $r['au_cfg'] = $o;
    }
    return $r['au_cfg'];
}
/** Giới hạn theo giờ (bộ đếm trong cache) */
function auRateHour(string $key, int $max): bool {
    $k = 'au_rl:' . $key . ':' . intdiv(auNow(), 3600);
    cache()->add($k, 0, 3700);
    return (int)cache()->increment($k) <= $max;
}
function auCfgOut(): array {
    $c = auCfg();
    foreach (AU_SECRETS as $p) { [$s, $k] = explode('.', $p); $c[$s][$k] = $c[$s][$k] !== '' ? '••••••' : ''; }
    return $c;
}
/** Lưu một mục cấu hình (đã kiểm tra) */
function auCfgSave(string $sec, array $in): array {
    if (!isset(AU_DEF[$sec])) fail('Mục cấu hình không hợp lệ.');
    $all = json_decode((string)setting('auto_cfg', ''), true); $all = is_array($all) ? $all : [];
    $cur = auCfg()[$sec]; $new = $cur;
    foreach (AU_DEF[$sec] as $k => $def) {
        if (!array_key_exists($k, $in)) continue;
        $v = $in[$k];
        if (in_array("$sec.$k", AU_SECRETS, true)) { $v = trim((string)$v); if ($v === '••••••') continue; $new[$k] = mb_substr($v, 0, 300); continue; }
        $new[$k] = match (true) { is_bool($def) => !empty($v) && $v !== '0', is_int($def) => (int)$v, default => trim(mb_substr((string)$v, 0, 200)) };
    }
    $clamp = function ($k, $lo, $hi) use (&$new) { $new[$k] = max($lo, min($hi, (int)$new[$k])); };
    switch ($sec) {
        case 'autopilot': if (!in_array($new['level'], ['safe', 'full'], true)) $new['level'] = 'safe'; $clamp('max_hour', 1, 30); $clamp('sweep_min', 10, 720);
            if ($new['quiet'] !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/D', $new['quiet'])) fail('Giờ yên lặng dạng HH:MM-HH:MM (UTC).');
            if ($new['on'] && (!function_exists('ptAiOn') || !ptAiOn())) fail('Cấu hình Trợ lý AI (nhà cung cấp + API key) trước khi bật Autopilot.'); break;
        case 'tickets': $clamp('min_conf', 50, 100); $clamp('max_per_ticket', 1, 5);
            if ($new['autosend'] && (!function_exists('ptAiOn') || !ptAiOn())) fail('Cấu hình Trợ lý AI trước.'); break;
        case 'chat': $clamp('per_hour', 3, 200); if (($new['on'] || $new['tg']) && (!function_exists('ptAiOn') || !ptAiOn())) fail('Cấu hình Trợ lý AI trước.'); break;
        case 'forecast': $clamp('alert_days', 3, 60); break;
        case 'sub': case 'weekly': break;
        case 'cloud':
            if (!isset(AU_CLOUD[$new['provider']])) fail('Nhà cung cấp VPS không hỗ trợ.');
            foreach (['region', 'plan', 'image'] as $k) if ($new[$k] !== '' && !preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $new[$k])) fail('Vùng / gói / hệ điều hành chỉ gồm chữ, số, . _ : -');
            $new['name'] = preg_replace('/[^a-z0-9-]/', '', strtolower($new['name'])) ?: 'auto';
            $clamp('template_id', 0, PHP_INT_MAX); $clamp('max_servers', 0, 20); $clamp('up_pct', 30, 100); $clamp('idle_hours', 1, 720);
            if ($new['provider'] !== $cur['provider'] && ($in['token'] ?? '') === '••••••') $new['token'] = '';
            if ($new['on']) {
                if ($new['token'] === '' || $new['region'] === '' || $new['plan'] === '') fail('Nhập API token, vùng và gói VPS trước khi bật.');
                if (!$new['template_id'] || !auNodeRow((int)$new['template_id'])) fail('Chọn node mẫu (VPS mới sẽ chép cấu hình của node này).');
                if (auCfg()['enroll']['license'] === '') fail('Nhập mã giấy phép node ở mục "Cài node 1 lệnh" trước.');
            }
            break;
        case 'retain': $clamp('days_before', 1, 14); $clamp('drop_pct', 30, 95); $clamp('coupon_pct', 0, 90); $clamp('coupon_days', 1, 60); break;
        case 'risk': $clamp('alert_at', 10, 100); $clamp('block_trial_at', 10, 101); break;
        case 'enroll': break;
    }
    $all[$sec] = $new; setSetting('auto_cfg', json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    rqForget('au_cfg');
    adminLog('auto', "cài đặt tự động hoá: $sec");
    return auCfgOut();
}
function rqForget(string $k): void { unset($GLOBALS['__rq'][$k]); }
function auNodeRow(int $id): ?array { $s = db()->prepare('SELECT * FROM px_nodes WHERE id = ?'); $s->execute([$id]); return $s->fetch() ?: null; }
function auNow(): int { return (int)($GLOBALS['__au_now'] ?? time()); }
function auTg(string $key, string $msg, int $ttl = 3600): void { if (function_exists('ptAdminTg') && cache()->add('au:' . $key, 1, $ttl)) ptAdminTg($msg); }

/* ======================= 1. AI Autopilot ======================= */
function auQuietNow(string $q): bool {
    if (!preg_match('/^(\d\d):(\d\d)-(\d\d):(\d\d)$/D', $q, $m)) return false;
    $now = (int)gmdate('G', auNow()) * 60 + (int)gmdate('i', auNow()); $a = $m[1] * 60 + $m[2]; $b = $m[3] * 60 + $m[4];
    return $a <= $b ? ($now >= $a && $now < $b) : ($now >= $a || $now < $b);
}
/** Số hành động Autopilot đã tự chạy trong 1 giờ qua */
function auPilotDoneHour(): int {
    $s = db()->prepare("SELECT results FROM pt_ai_actions WHERE agent IN ('autopilot','triage') AND created_at >= ?"); $s->execute([gmdate('Y-m-d H:i:s', auNow() - 3600)]);
    $n = 0; foreach ($s->fetchAll() as $r) foreach ((array)json_decode((string)$r['results'], true) as $x) if (($x['by'] ?? '') === 'autopilot' && !empty($x['ok'])) $n++;
    return $n;
}
/** Autopilot có được tự chạy hành động này không (mức + giới hạn an toàn). `null` = được; chuỗi = lý do không */
function auPilotGuard(array $a): ?string {
    $c = auCfg()['autopilot'];
    if (!$c['on']) return 'Autopilot đang tắt';
    if (!in_array($a['type'], AU_LEVEL_ACTIONS[$c['level']] ?? [], true)) return 'ngoài mức cho phép (' . ($c['level'] === 'full' ? 'toàn quyền' : 'an toàn') . ')';
    if ($c['quiet'] !== '' && $a['type'] !== 'notify_admin' && auQuietNow($c['quiet'])) return 'đang trong giờ yên lặng';
    if (auPilotDoneHour() >= $c['max_hour']) return "đã đạt giới hạn {$c['max_hour']} việc / giờ";
    if (!empty($a['node_id'])) {
        $n = auNodeRow((int)$a['node_id']); if (!$n) return 'không còn node này';
        if (!empty($n['disabled'])) return 'node đang tắt';
        if (cache()->has('au_node_cool:' . $a['node_id'] . ':' . $a['type'])) return 'node vừa được xử lý (chờ 30 phút)';
        if ($a['type'] === 'node_maintenance' && !empty($a['on'])) {
            $roots = (int)db()->query('SELECT COUNT(*) FROM px_nodes WHERE parent_id IS NULL AND disabled = 0')->fetchColumn();
            $maint = (int)db()->query('SELECT COUNT(*) FROM px_nodes WHERE parent_id IS NULL AND disabled = 0 AND maintenance = 1')->fetchColumn();
            if (($maint + 1) * 3 > max(1, $roots)) return 'quá 1/3 số node sẽ ở trạng thái bảo trì';
        }
    }
    if ($a['type'] === 'cloud_scale_up' && !auCfg()['cloud']['on']) return 'chưa bật tự thuê VPS';
    return null;
}
/** Chạy một hành động thay Autopilot (đã qua auPilotGuard). Trả về kết quả để ghi nhật ký */
function auPilotRun(array $a): array {
    if (($why = auPilotGuard($a)) !== null) return ['ok' => false, 'msg' => 'Không tự chạy: ' . $why, 'by' => 'skipped', 'at' => gmdate('c', auNow())];
    if (!empty($a['node_id'])) cache()->put('au_node_cool:' . $a['node_id'] . ':' . $a['type'], 1, 1800);
    try {
        if ($a['type'] === 'node_evade_port') {
            $old = auEvadeApply((int)$a['node_id'], (int)$a['port'], 'AI Autopilot');
            return ['ok' => true, 'msg' => "Đổi {$a['node']} cổng $old → {$a['port']}", 'by' => 'autopilot', 'at' => gmdate('c', auNow()), 'undo' => true, 'from_port' => $old];
        }
        if ($a['type'] === 'node_maintenance' && !empty($a['on'])) {   // bảo trì do Autopilot luôn có hạn 30 phút (tự tắt)
            opsMaintenance((int)$a['node_id'], true, $a['reason'], auNow() + 1800, 'AI Autopilot'); $msg = "Đã bật bảo trì {$a['node']} 30 phút";
        } else $msg = opsAiRun($a, 'AI Autopilot');
        return ['ok' => true, 'msg' => $msg, 'by' => 'autopilot', 'at' => gmdate('c', auNow()), 'undo' => $a['type'] === 'node_maintenance'];
    } catch (\Throwable $e) { return ['ok' => false, 'msg' => mb_substr($e->getMessage(), 0, 200), 'by' => 'autopilot', 'at' => gmdate('c', auNow())]; }
}
/** Rà soát định kỳ: AI xem toàn hệ thống rồi tự xử lý trong phạm vi được phép */
function auPilotTick(): array {
    $c = auCfg()['autopilot'];
    if (!$c['on'] || !function_exists('ptAiOn') || !ptAiOn()) return [];
    $last = (int)setting('au_pilot_last', '0');
    if (auNow() - $last < $c['sweep_min'] * 60) return [];
    setSetting('au_pilot_last', (string)auNow());   // ghi trước: AI lỗi cũng không gọi lại liên tục
    return ($r = auPilotSweep()) ? ['autopilot:' . $r['id']] : [];
}
function auPilotSweep(): ?array {
    $c = auCfg()['autopilot'];
    $ctx = opsAiContext(['nodes', 'alerts', 'events', 'mind', 'metrics']);
    $ctx['cloud'] = auCloudState();
    $allowed = array_values(array_filter(AU_LEVEL_ACTIONS[$c['level']], fn($k) => isset(OPS_AI_ACTIONS[$k])));
    $acts = implode("\n", array_map(fn($k) => "- $k: " . OPS_AI_ACTIONS[$k][1], $allowed));
    $sys = "Bạn là AI Autopilot vận hành hệ thống VPN Levals. Mỗi {$c['sweep_min']} phút bạn rà soát DỮ LIỆU JSON bên dưới (số liệu thật, UTC; cpu/mem/disk là %).\n"
        . "Nhiệm vụ: tìm sự cố đang diễn ra (node mất kết nối, quá tải, outbound rớt, cổng bị chặn, lỗi lặp lại) và tự xử lý bằng hành động được phép. Hệ thống ổn thì trả lời đúng một dòng \"Ổn định\" và không đề xuất gì.\n"
        . "Trả lời tiếng Việt, tối đa 6 gạch đầu dòng. Không bịa số liệu. Mỗi hành động phải có căn cứ cụ thể trong dữ liệu.\n"
        . "Hành động sẽ được TỰ CHẠY ngay (có giới hạn an toàn) — chỉ đề xuất khi thật cần. Thêm ở CUỐI một khối:\n```actions\n[{\"type\":\"node_sync\",\"node_id\":1,\"reason\":\"...\"}]\n```\n"
        . "Tham số: node_id cho node_*; on true/false cho node_maintenance; port cho node_evade_port (lấy từ evade.candidates của node); text cho notify_admin; reason luôn có.\n"
        . "Hành động được phép:\n$acts\n\nDỮ LIỆU:\n" . json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    try { $ans = ptAiChat(mb_substr($sys, 0, 50000), [['role' => 'user', 'content' => 'Rà soát hệ thống và xử lý nếu cần.']], 1200); }
    catch (\Throwable $e) { error_log('[vpn] autopilot ' . $e->getMessage()); return null; }
    $actions = [];
    if (preg_match('/```actions\s*(\[.*?\])\s*```/s', $ans, $m)) {
        $ans = trim(str_replace($m[0], '', $ans));
        foreach (array_slice(json_decode($m[1], true) ?: [], 0, 5) as $a) if (is_array($a) && in_array($a['type'] ?? '', $allowed, true) && ($x = opsAiNormAction($a))) $actions[] = $x;
    }
    $res = array_map('auPilotRun', $actions);
    db()->prepare('INSERT INTO pt_ai_actions (account_id, agent, question, answer, actions, results, created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([0, 'autopilot', 'Rà soát định kỳ', $ans, $actions ? json_encode($actions, JSON_UNESCAPED_UNICODE) : null, $res ? json_encode($res, JSON_UNESCAPED_UNICODE) : null, gmdate('Y-m-d H:i:s', auNow())]);
    $id = (int)db()->lastInsertId();
    $done = array_filter($res, fn($r) => !empty($r['ok']));
    if ($done) auTg('pilot:' . $id, "🤖 AI Autopilot\n" . mb_substr($ans, 0, 1200) . "\n\nĐã tự làm: " . implode('; ', array_map(fn($r) => $r['msg'], $done)) . "\nHoàn tác được trong Tự động hoá → Autopilot.", 60);
    return ['id' => $id, 'answer' => $ans, 'actions' => $actions, 'results' => $res];
}
/** Nhật ký Autopilot + AI NodeMind (tự chạy / bỏ qua / chờ duyệt) */
function auPilotLog(int $limit = 40): array {
    $s = db()->prepare("SELECT * FROM pt_ai_actions WHERE agent IN ('autopilot','triage') ORDER BY id DESC LIMIT " . max(1, min(200, $limit))); $s->execute();
    return array_map(fn($r) => ['id' => (int)$r['id'], 'agent' => $r['agent'], 'at' => iso($r['created_at']), 'question' => $r['question'], 'answer' => mb_substr((string)$r['answer'], 0, 2000),
        'actions' => json_decode((string)$r['actions'], true) ?: [], 'results' => json_decode((string)$r['results'], true) ?: (object)[]], $s->fetchAll());
}
/** Hoàn tác một việc Autopilot đã làm (bảo trì → tắt; đổi cổng → cổng cũ) */
function auPilotUndo(array $me, int $id, int $i): array {
    $s = db()->prepare('SELECT * FROM pt_ai_actions WHERE id = ?'); $s->execute([$id]); $row = $s->fetch();
    if (!$row || !in_array($row['agent'], ['autopilot', 'triage'], true)) fail('Không có việc này.', 404);
    $acts = json_decode((string)$row['actions'], true) ?: []; $res = json_decode((string)$row['results'], true) ?: [];
    $a = $acts[$i] ?? null; $r = $res[$i] ?? null;
    if (!$a || !$r || empty($r['ok']) || empty($r['undo'])) fail('Việc này không hoàn tác được.');
    if (!empty($r['undone'])) fail('Đã hoàn tác rồi.');
    $by = 'Hoàn tác Autopilot · ' . ($me['email'] ?? 'admin');
    if ($a['type'] === 'node_maintenance') { opsMaintenance((int)$a['node_id'], empty($a['on']), 'Hoàn tác', null, $by); $msg = 'Đã ' . (empty($a['on']) ? 'bật lại' : 'tắt') . " bảo trì {$a['node']}"; }
    elseif ($a['type'] === 'node_sni') { $old = (string)($r['from_sni'] ?? ''); if ($old === '') fail('Không rõ SNI cũ.'); auSniApply((int)$a['node_id'], $old, $by); $msg = "Đã trả {$a['node']} về SNI $old"; }
    elseif ($a['type'] === 'node_evade_port') { $old = (int)($r['from_port'] ?? 0); if ($old < 1) fail('Không rõ cổng cũ.'); auEvadeApply((int)$a['node_id'], $old, $by, true); $msg = "Đã trả {$a['node']} về cổng $old"; }
    else fail('Việc này không hoàn tác được.');
    $res[$i]['undone'] = ['by' => $me['email'] ?? 'admin', 'at' => gmdate('c')];
    db()->prepare('UPDATE pt_ai_actions SET results = ? WHERE id = ?')->execute([json_encode($res, JSON_UNESCAPED_UNICODE), $id]);
    adminLog('auto', "hoàn tác Autopilot #$id/$i: $msg");
    return ['ok' => true, 'msg' => $msg];
}

/* ======================= 5. levals-node 0.63: né chặn / AutoTune / AbuseGuard ======================= */
/** Đổi cổng node (cổng công khai = cổng lắng nghe) và đẩy cấu hình. Trả về cổng cũ */
/** Cổng dự phòng hợp lệ theo cấu hình node: danh sách tự nhập, cổng phổ biến, hoặc "auto" (thêm 20000–59999).
 *  Không tin số cổng node gửi lên ngoài danh sách này (node bị chiếm quyền không thể đẩy panel sang cổng 22, 25…) */
const AU_EVADE_COMMON = [443, 8443, 2053, 2083, 2087, 2096, 8880, 2052, 2082, 2086, 2095, 10443];
function auEvadePortOk(array $n, int $p): bool {
    if ($p < 1 || $p > 65535) return false;
    $spec = strtolower(trim((string)($n['evade_ports'] ?? '')));
    if ($spec === '') return in_array($p, AU_EVADE_COMMON, true);
    if ($spec === 'auto') return in_array($p, AU_EVADE_COMMON, true) || ($p >= 20000 && $p < 60000);
    foreach (preg_split('/[\s,]+/', $spec) as $x) {
        if (preg_match('/^(\d{1,5})-(\d{1,5})$/D', $x, $m) && $p >= min((int)$m[1], (int)$m[2]) && $p <= max((int)$m[1], (int)$m[2])) return true;
        if (ctype_digit($x) && (int)$x === $p) return true;
    }
    return false;
}
function auEvadeApply(int $nodeId, int $port, string $by, bool $undo = false): int {
    $n = auNodeRow($nodeId); if (!$n) fail('Không có node này.', 404);
    if ($port < 1 || $port > 65535) fail('Cổng không hợp lệ.');
    $old = (int)$n['server_port'];
    if ((string)$n['port'] !== (string)$n['server_port']) fail('Node dùng cổng công khai khác cổng lắng nghe (qua relay / NAT) — đổi tay.');
    $dup = db()->prepare('SELECT COUNT(*) FROM px_nodes WHERE host = ? AND id <> ? AND (server_port = ? OR port = ?)'); $dup->execute([$n['host'], $nodeId, $port, (string)$port]);
    if ((int)$dup->fetchColumn()) fail("Cổng $port đã có node khác dùng trên cùng máy.");
    db()->prepare('UPDATE px_nodes SET port = ?, server_port = ?, updated_at = ? WHERE id = ?')->execute([(string)$port, $port, lnow(), $nodeId]);
    $h = json_decode((string)setting('au_evade_hist', ''), true) ?: [];
    array_unshift($h, ['node_id' => $nodeId, 'node' => $n['name'], 'from' => $old, 'to' => $port, 'by' => $by, 'undo' => $undo, 'at' => gmdate('c', auNow())]);
    setSetting('au_evade_hist', json_encode(array_slice($h, 0, 50), JSON_UNESCAPED_UNICODE));
    if (function_exists('opsSync')) opsSync($nodeId, $by);
    opsEvent($nodeId, 'evade', 'warn', ($undo ? 'Trả về' : 'Né chặn: đổi sang') . " cổng $port (cổng cũ $old) · $by");
    adminLog('px_node', "node #$nodeId đổi cổng $old → $port ($by)");
    return $old;
}
/** Nhận trạng thái levals-node 0.63 (gọi trong pxStatus): AbuseGuard, AutoTune, AutoEvade */
function auNodeV063(array $n, array $metrics, array &$m): void {
    $prev = is_array($n['metrics'] ?? null) ? $n['metrics'] : [];
    $nid = (int)$n['id']; $name = (string)$n['name'];
    // AbuseGuard
    if (is_array($g = $metrics['abuse_guard'] ?? null)) {
        $act = [];
        foreach (array_slice((array)($g['active'] ?? []), 0, 200) as $x) if (is_array($x) && ($u = (int)($x['uid'] ?? 0)) > 0) $act[] = ['uid' => $u, 'kind' => in_array($x['kind'] ?? '', ['smtp', 'torrent', 'throttle'], true) ? $x['kind'] : 'throttle', 'until' => (int)($x['until'] ?? 0)];
        $m['abuse_guard'] = ['minutes' => (int)($g['minutes'] ?? 0), 'blocked' => (int)($g['blocked'] ?? 0), 'applied' => (int)($g['applied'] ?? 0), 'active' => $act];
        $seen = array_map(fn($x) => $x['uid'] . ':' . $x['kind'] . ':' . $x['until'], (array)($prev['abuse_guard']['active'] ?? []));
        foreach ($act as $x) if (!in_array($x['uid'] . ':' . $x['kind'] . ':' . $x['until'], $seen, true))
            opsEvent($nid, 'abuse', 'warn', "AbuseGuard tự giới hạn khách #{$x['uid']} (" . ['smtp' => 'chặn gửi thư SMTP', 'torrent' => 'chặn BitTorrent', 'throttle' => 'giới hạn kết nối mới'][$x['kind']] . ') đến ' . gmdate('H:i', $x['until']) . ' UTC');
    }
    // AutoTune
    if (is_array($t = $metrics['nettune'] ?? null)) {
        $ch = array_slice(array_values(array_filter((array)($t['changes'] ?? []), 'is_array')), 0, 20);
        $m['nettune'] = ['at' => (int)($t['at'] ?? 0), 'mbps' => (int)($t['mbps'] ?? 0), 'ram_mb' => (int)($t['ram_mb'] ?? 0), 'retrans_pct' => isset($t['retrans_pct']) ? (float)$t['retrans_pct'] : null,
            'conntrack_pct' => isset($t['conntrack_pct']) ? (int)$t['conntrack_pct'] : null, 'cc' => mb_substr((string)($t['cc'] ?? ''), 0, 16), 'root' => !empty($t['root']),
            'changes' => array_map(fn($c) => ['key' => mb_substr((string)($c['key'] ?? ''), 0, 60), 'from' => mb_substr((string)($c['from'] ?? ''), 0, 60), 'to' => mb_substr((string)($c['to'] ?? ''), 0, 60), 'why' => mb_substr((string)($c['why'] ?? ''), 0, 160)], $ch)];
        if ($m['nettune']['at'] && $m['nettune']['at'] !== (int)($prev['nettune']['at'] ?? 0) && $ch)
            opsEvent($nid, 'tune', 'info', 'AutoTune chỉnh ' . count($ch) . ' tham số mạng: ' . implode(', ', array_map(fn($c) => basename((string)$c['key']) . '=' . $c['to'], array_slice($ch, 0, 4))));
    }
    // AutoEvade
    if (is_array($e = $metrics['evade'] ?? null)) {
        $cands = array_values(array_filter(array_map('intval', (array)($e['candidates'] ?? [])), fn($p) => auEvadePortOk($n, $p)));   // 2.56.2: chỉ nhận cổng nằm trong danh sách dự phòng đã cấu hình
        $free = array_values(array_filter(array_map('intval', (array)($e['free'] ?? [])), fn($p) => auEvadePortOk($n, $p)));   // 2.56: node 0.64 luôn báo cổng trống
        $m['evade'] = ['blocked' => !empty($e['blocked']), 'since' => (int)($e['since'] ?? 0), 'port' => (int)($e['port'] ?? 0), 'reason' => mb_substr((string)($e['reason'] ?? ''), 0, 200), 'candidates' => array_slice($cands, 0, 3), 'free' => array_slice($free, 0, 3)];
        // 2.56: chế độ tự nhảy cổng — đổi sang cổng trống định kỳ dù chưa bị chặn
        if (!empty($n['auto_evade']) && ($n['evade_mode'] ?? '') === 'hop' && $free && !$m['evade']['blocked'] && empty($n['disabled'])
            && cache()->add("au_hop:$nid", 1, max(1, min(168, (int)($n['hop_hours'] ?? 24) ?: 24)) * 3600 - 120)) {
            if (cache()->get("au_hop_seen:$nid")) {   // lượt đầu sau khi bật chỉ đánh dấu, lượt sau mới nhảy
                try { $old = auEvadeApply($nid, $free[0], 'Tự nhảy cổng'); auTg("hop:$nid", "🔁 Tự nhảy cổng: node {$name} $old → {$free[0]}. Khách nhận link mới khi cập nhật đăng ký.", 3600); $m['evade']['switched_to'] = $free[0]; }
                catch (\Throwable $x) { opsEvent($nid, 'evade', 'error', 'Tự nhảy cổng không đổi được: ' . mb_substr($x->getMessage(), 0, 160)); }
            }
            cache()->put("au_hop_seen:$nid", 1, 30 * 86400);
        }
        if ($m['evade']['blocked'] && empty($prev['evade']['blocked'])) {
            auTg("evade_blk:$nid", "🚧 Node {$name}: cổng {$m['evade']['port']} nghi bị chặn — {$m['evade']['reason']}" . ($cands ? "\nCổng dự phòng còn trống: " . implode(', ', $cands) : ''), 6 * 3600);
        }
        if ($m['evade']['blocked'] && !empty($n['auto_evade']) && $cands && empty($n['disabled']) && cache()->add("au_evade_cool:$nid", 1, 6 * 3600)) {
            try {
                $old = auEvadeApply($nid, $cands[0], 'Tự né chặn');
                db()->prepare('INSERT INTO pt_ai_actions (account_id, agent, question, answer, actions, results, created_at) VALUES (?,?,?,?,?,?,?)')->execute([0, 'autopilot', 'Tự né chặn', "Node {$name}: {$m['evade']['reason']}",
                    json_encode([['type' => 'node_evade_port', 'node_id' => $nid, 'node' => $name, 'port' => $cands[0], 'reason' => $m['evade']['reason']]], JSON_UNESCAPED_UNICODE),
                    json_encode([['ok' => true, 'msg' => "Đổi cổng $old → {$cands[0]}", 'by' => 'autopilot', 'at' => gmdate('c', auNow()), 'undo' => true, 'from_port' => $old]], JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s', auNow())]);
                auTg("evade_done:$nid", "🔀 Tự né chặn: node {$name} đã đổi cổng $old → {$cands[0]}. Khách nhận link mới khi cập nhật đăng ký.", 6 * 3600);
                $m['evade']['switched_to'] = $cands[0];
            } catch (\Throwable $x) { opsEvent($nid, 'evade', 'error', 'Tự né chặn không đổi được cổng: ' . mb_substr($x->getMessage(), 0, 160)); }
        }
    }
    auNodeV064($n, $metrics, $m, $prev);
}
/** 2.56: levals-node 0.64 — SmartRoute, SmartQoS, SniCheck (tự đổi SNI REALITY) */
function auNodeV064(array $n, array $metrics, array &$m, array $prev): void {
    $nid = (int)$n['id']; $name = (string)$n['name'];
    if (is_array($s = $metrics['smart_route'] ?? null)) {
        $cats = [];
        foreach (array_slice((array)($s['cats'] ?? []), 0, 12, true) as $cat => $v) if (is_array($v) && preg_match('/^[a-z]{2,12}$/D', (string)$cat)) {
            $outs = [];
            foreach (array_slice((array)($v['outs'] ?? []), 0, 8, true) as $t => $o) if (is_array($o) && preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', (string)$t)) $outs[$t] = ['ms' => (int)($o['ms'] ?? 0), 'fail_pct' => (float)($o['fail_pct'] ?? 0), 'n' => (int)($o['n'] ?? 0)];
            $cats[$cat] = ['best' => is_string($v['best'] ?? null) ? mb_substr($v['best'], 0, 64) : null, 'outs' => $outs];
        }
        $m['smart_route'] = ['cats' => $cats];
    }
    if (is_array($q = $metrics['qos'] ?? null)) {
        $m['qos'] = ['base_ms' => isset($q['base_ms']) ? (int)$q['base_ms'] : null, 'now_ms' => isset($q['now_ms']) ? (int)$q['now_ms'] : null, 'congested' => !empty($q['congested']),
            'events' => (int)($q['events'] ?? 0), 'cut_mbps' => isset($q['cut_mbps']) ? (int)$q['cut_mbps'] : null, 'total_mbps' => isset($q['total_mbps']) ? (int)$q['total_mbps'] : null];
        if ($m['qos']['congested'] && empty($prev['qos']['congested']))
            opsEvent($nid, 'qos', 'warn', "SmartQoS: độ trễ đường ra tăng vọt ({$m['qos']['base_ms']} → {$m['qos']['now_ms']} ms) — hạ nhẹ khách tải nặng");
    }
    if (is_array($r = $metrics['reality_sni'] ?? null)) {
        $res = [];
        foreach (array_slice((array)($r['results'] ?? []), 0, 12) as $x) if (is_array($x) && preg_match('/^[a-z0-9.-]{3,253}$/D', (string)($x['host'] ?? '')))
            $res[] = ['host' => $x['host'], 'ok' => !empty($x['ok']), 'ms' => (int)($x['ms'] ?? 0), 'h2' => !empty($x['h2']), 'err' => mb_substr((string)($x['err'] ?? ''), 0, 160)];
        $m['reality_sni'] = ['at' => (int)($r['at'] ?? 0), 'results' => $res];
        $at = $m['reality_sni']['at'];
        if ($at && $at !== (int)($prev['reality_sni']['at'] ?? 0)) {
            $ps = is_array($n['protocol_settings'] ?? null) ? $n['protocol_settings'] : (json_decode((string)($n['protocol_settings'] ?? ''), true) ?: []);
            $cur = strtolower((string)($ps['reality_settings']['server_name'] ?? ''));
            $c = null; foreach ($res as $x) if ($x['host'] === $cur) $c = $x;
            $sent = auSniCandidates($n);   // 2.56.2: chỉ đổi sang SNI panel đã gửi node kiểm tra
            $good = array_values(array_filter($res, fn($x) => $x['ok'] && $x['host'] !== $cur && in_array($x['host'], $sent, true)));
            usort($good, fn($a, $b) => [$b['h2'], $a['ms']] <=> [$a['h2'], $b['ms']]);
            $best = $good[0] ?? null;
            $bad = $c && (!$c['ok'] || ($best && $c['ms'] > 3 * $best['ms'] && $c['ms'] > 400));
            $m['sni_bad'] = $bad ? (int)($prev['sni_bad'] ?? 0) + 1 : 0;
            if ($bad && $m['sni_bad'] === 1) opsEvent($nid, 'sni', 'warn', "SNI REALITY {$cur} " . ($c['ok'] ? "chậm ({$c['ms']} ms, tốt nhất {$best['host']} {$best['ms']} ms)" : "lỗi: {$c['err']}"));
            // 2 lần đo liên tiếp xấu + bật tự đổi → đổi sang SNI tốt nhất (6 giờ tối đa 1 lần)
            if ($bad && $best && $m['sni_bad'] >= 2 && !empty($n['sni_check']) && cache()->add("au_sni_cool:$nid", 1, 6 * 3600)) {
                try {
                    $old = auSniApply($nid, $best['host'], 'Tự đổi SNI');
                    db()->prepare('INSERT INTO pt_ai_actions (account_id, agent, question, answer, actions, results, created_at) VALUES (?,?,?,?,?,?,?)')->execute([0, 'autopilot', 'Tự đổi SNI REALITY', "Node {$name}: SNI {$old} " . ($c['ok'] ? "chậm {$c['ms']} ms" : 'lỗi'),
                        json_encode([['type' => 'node_sni', 'node_id' => $nid, 'node' => $name, 'sni' => $best['host'], 'reason' => $c['ok'] ? 'chậm' : 'lỗi']], JSON_UNESCAPED_UNICODE),
                        json_encode([['ok' => true, 'msg' => "Đổi SNI $old → {$best['host']} ({$best['ms']} ms)", 'by' => 'autopilot', 'at' => gmdate('c', auNow()), 'undo' => true, 'from_sni' => $old]], JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s', auNow())]);
                    auTg("sni:$nid", "🔁 Node {$name}: SNI REALITY $old " . ($c['ok'] ? "chậm ({$c['ms']} ms)" : 'không bắt tay được') . " → đã đổi sang {$best['host']} ({$best['ms']} ms). Khách nhận SNI mới khi cập nhật đăng ký.", 6 * 3600);
                    $m['sni_bad'] = 0;
                } catch (\Throwable $x) { opsEvent($nid, 'sni', 'error', 'Không đổi được SNI: ' . mb_substr($x->getMessage(), 0, 160)); }
            }
        } else $m['sni_bad'] = (int)($prev['sni_bad'] ?? 0);
    }
}
/** Cấu hình gửi node (pxNodeConfig) */
function auNodeConfig(array $node, array &$r): void {
    if (!empty($node['abuse_guard'])) { $r['abuse_guard'] = true; $r['abuse_minutes'] = max(5, min(1440, (int)($node['abuse_minutes'] ?? 30) ?: 30)); }
    $cl = array_values(array_filter(array_map('strval', (array)json_decode((string)($node['abuse_clear'] ?? ''), true)), fn($x) => preg_match('/^\d+:\d+$/D', $x)));
    if ($cl) $r['abuse_clear'] = $cl;
    if (!empty($node['auto_tune'])) $r['auto_tune'] = true;
    // 2.56: levals-node 0.64 — định tuyến tự học, chống nghẽn, kiểm tra SNI REALITY
    $so = trim((string)($node['smart_outs'] ?? '')) === '*' ? auAutoOuts($node, $r, true)   // '*' = tự động: direct + mọi outbound
        : array_values(array_filter(array_map('trim', explode(',', (string)($node['smart_outs'] ?? ''))), fn($x) => preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', $x)));
    if (count($so) >= 2) $r['smart_outs'] = $so;
    if (!empty($node['smart_qos'])) $r['smart_qos'] = true;
    if (!empty($node['sni_check']) && ($hs = auSniCandidates($node))) $r['sni_candidates'] = $hs;
    if (!empty($node['auto_evade'])) { $r['auto_evade'] = true; if (trim((string)($node['evade_ports'] ?? '')) !== '') $r['evade_ports'] = [(string)$node['evade_ports']]; }   // 'auto' = node tự chọn cổng trống (≥ 0.64)
}
/** 2.56: outbound tự động cho node (mở khoá dự phòng / định tuyến tự học): mọi outbound node dùng được, trừ chặn và mặc định;
 *  xếp outbound đi nhanh (theo số đo định tuyến tự học) lên trước. $withDirect: thêm "direct" ở đầu (cho định tuyến tự học) */
function auAutoOuts(array $node, array $r, bool $withDirect): array {
    $tags = [];
    foreach (array_merge((array)($r['native_outbounds'] ?? []), (array)($r['custom_outbounds'] ?? [])) as $o) {
        $t = (string)($o['tag'] ?? ''); $pr = strtolower((string)($o['protocol'] ?? $o['type'] ?? ''));
        if ($t === '' || in_array(strtolower($t), ['direct', 'block', 'dns-out', strtolower((string)($r['default_out'] ?? ''))], true) || in_array($pr, ['block', 'blackhole', 'dns'], true)) continue;
        if (!preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', $t) || in_array($t, $tags, true)) continue;
        $tags[] = $t;
    }
    $mm = json_decode((string)($node['metrics'] ?? ''), true) ?: [];
    $score = [];   // ms trung bình qua mọi loại dịch vụ, nhân phạt lỗi
    foreach ((array)($mm['smart_route']['cats'] ?? []) as $c) foreach ((array)($c['outs'] ?? []) as $t => $x) {
        $score[$t][] = (float)($x['ms'] ?? 0) * (1 + 6 * (float)($x['fail_pct'] ?? 0) / 100);
    }
    usort($tags, fn($a, $b) => (isset($score[$a]) ? array_sum($score[$a]) / count($score[$a]) : 1e6) <=> (isset($score[$b]) ? array_sum($score[$b]) / count($score[$b]) : 1e6));
    $tags = array_slice($tags, 0, $withDirect ? 7 : 6);
    return $withDirect ? array_merge(['direct'], $tags) : $tags;
}
/** SNI REALITY cần node kiểm tra: hiện tại, pool, rồi các SNI phổ biến (tối đa 12) */
function auSniCandidates(array $node): array {
    $ps = is_array($node['protocol_settings'] ?? null) ? $node['protocol_settings'] : (json_decode((string)($node['protocol_settings'] ?? ''), true) ?: []);
    $r = $ps['reality_settings'] ?? null; if (!is_array($r)) return [];
    $tls = ($node['type'] ?? '') === 'anytls' ? (int)($ps['tls_mode'] ?? 1) : (int)($ps['tls'] ?? 0); if ($tls !== 2) return [];
    $out = [];
    foreach (array_merge([(string)($r['server_name'] ?? '')], (array)($r['server_name_pool'] ?? []), AU_SNI_DEFAULTS) as $h) {
        $h = strtolower(trim((string)$h)); $h = explode(':', explode('/', preg_replace('#^https?://#i', '', $h), 2)[0], 2)[0];
        if ($h !== '' && preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/D', $h) && !in_array($h, $out, true)) $out[] = $h;
        if (count($out) >= 12) break;
    }
    return $out;
}
/** Đổi SNI REALITY của node (thêm vào pool nếu chưa có). Trả về SNI cũ */
function auSniApply(int $nodeId, string $sni, string $by): string {
    $n = auNodeRow($nodeId); if (!$n) fail('Không có node này.', 404);
    $ps = json_decode((string)$n['protocol_settings'], true) ?: [];
    if (!is_array($ps['reality_settings'] ?? null)) fail('Node không dùng REALITY.');
    $sni = strtolower(trim($sni)); if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?\.[a-z]{2,}$/D', $sni)) fail('SNI không hợp lệ.');
    $old = (string)($ps['reality_settings']['server_name'] ?? '');
    $ps['reality_settings']['server_name'] = $sni;
    $pool = array_values(array_unique(array_filter(array_map(fn($x) => strtolower(trim((string)$x)), (array)($ps['reality_settings']['server_name_pool'] ?? [])))));
    foreach ([$old, $sni] as $h) if ($h !== '' && !in_array($h, $pool, true)) $pool[] = $h;
    $ps['reality_settings']['server_name_pool'] = $pool;
    db()->prepare('UPDATE px_nodes SET protocol_settings = ?, updated_at = ? WHERE id = ?')->execute([json_encode($ps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), lnow(), $nodeId]);
    if (function_exists('opsSync')) opsSync($nodeId, $by);
    opsEvent($nodeId, 'sni', 'warn', "Đổi SNI REALITY $old → $sni · $by");
    adminLog('px_node', "node #$nodeId đổi SNI REALITY $old → $sni ($by)");
    return $old;
}

/** Gỡ giới hạn AbuseGuard cho khách trên node */
function auAbuseClear(int $nodeId, int $uid): array {
    $n = auNodeRow($nodeId); if (!$n) fail('Không có node này.', 404);
    $cl = array_values(array_filter((array)json_decode((string)($n['abuse_clear'] ?? ''), true), fn($x) => is_string($x) && preg_match('/^\d+:(\d+)$/D', $x, $mm) && (int)$mm[1] > auNow() - 86400));
    $cl[] = $uid . ':' . auNow(); $cl = array_slice($cl, -50);
    db()->prepare('UPDATE px_nodes SET abuse_clear = ?, updated_at = ? WHERE id = ?')->execute([json_encode($cl), lnow(), $nodeId]);
    if (function_exists('opsSync')) opsSync($nodeId, 'gỡ giới hạn AbuseGuard');
    adminLog('px_node', "gỡ giới hạn AbuseGuard khách #$uid trên node #$nodeId");
    return ['ok' => true];
}

/* ======================= Cài node 1 lệnh (link đăng ký dùng một lần) ======================= */
function auInstallUrl(): string {
    $u = trim((string)setting('node_install_url', ''));   // trống = bản phát hành chính thức
    return preg_match('#^https://\S+$#D', $u) ? $u : 'https://raw.githubusercontent.com/harryngne/levals-node-dist/main/install.sh';
}
/** Tạo link đăng ký: node mới chép cấu hình node mẫu; dùng một lần, hết hạn sau `hours` giờ */
function auEnrollNew(int $templateId, string $name, int $hours = 24, ?int $cloudId = null, string $by = 'admin'): array {
    if (!auNodeRow($templateId)) fail('Chọn node mẫu có sẵn (node mới sẽ chép giao thức, nhóm, cổng của node này).');
    if (auCfg()['enroll']['license'] === '') fail('Nhập mã giấy phép node (levals_key) trước — node mới cần mã này để chạy.');
    if (pxToken() === '') fail('Panel chưa có khoá giao tiếp node (Cài đặt proxy → Token).');
    $tok = bin2hex(random_bytes(24));
    db()->prepare('INSERT INTO px_enroll (token_hash, template_id, name, cloud_id, created_by, expires_at, created_at) VALUES (?,?,?,?,?,?,?)')
        ->execute([hash('sha256', $tok), $templateId, mb_substr($name !== '' ? $name : 'node', 0, 60), $cloudId, mb_substr($by, 0, 120), gmdate('Y-m-d H:i:s', auNow() + max(1, min(168, $hours)) * 3600), gmdate('Y-m-d H:i:s', auNow())]);
    $url = rtrim(pxPanelUrl(), '/') . '/api/v1/node/enroll/' . $tok;
    adminLog('px_node', "tạo link cài node 1 lệnh (mẫu #$templateId)");
    return ['url' => $url, 'cmd' => 'bash <(curl -fsSL ' . auInstallUrl() . ') --enroll ' . $url, 'expires_at' => gmdate('c', auNow() + max(1, min(168, $hours)) * 3600)];
}
function auEnrollList(): array {
    $rows = db()->query('SELECT e.*, n.name AS node_name FROM px_enroll e LEFT JOIN px_nodes n ON n.id = e.node_id ORDER BY e.id DESC LIMIT 30')->fetchAll();
    return array_map(fn($r) => ['id' => (int)$r['id'], 'name' => $r['name'], 'template_id' => (int)$r['template_id'], 'node_id' => $r['node_id'] ? (int)$r['node_id'] : null, 'node' => $r['node_name'],
        'ip' => $r['ip'], 'used_at' => iso($r['used_at']), 'expires_at' => iso($r['expires_at']), 'cloud_id' => $r['cloud_id'] ? (int)$r['cloud_id'] : null, 'created_at' => iso($r['created_at'])], $rows);
}
/** Điểm cuối công khai cho install.sh --enroll: tạo node, trả về dòng KEY=value */
function auEnrollUse(string $tok): never {
    $txt = fn(string $s, int $code = 200) => throw new \App\Core\ApiResponse(new \Illuminate\Http\Response($s, $code, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']));
    if (!preg_match('/^[a-f0-9]{48}$/D', $tok)) $txt("invalid link\n", 404);
    if (!\App\Http\Controllers\RestController::rateOk('enroll:' . clientIp(), 10)) $txt("too many attempts\n", 429);
    $pdo = db();
    $s = $pdo->prepare('SELECT * FROM px_enroll WHERE token_hash = ?'); $s->execute([hash('sha256', $tok)]); $e = $s->fetch();
    if (!$e) $txt("invalid link\n", 404);
    if (!empty($e['used_at'])) $txt("link already used\n", 410);
    if (strtotime($e['expires_at'] . ' UTC') < auNow()) $txt("link expired\n", 410);
    // dùng một lần: chiếm link trước (2 VPS cùng chạy → chỉ một thắng)
    $u = $pdo->prepare('UPDATE px_enroll SET used_at = ? WHERE id = ? AND used_at IS NULL'); $u->execute([gmdate('Y-m-d H:i:s', auNow()), $e['id']]);
    if (!$u->rowCount()) $txt("link already used\n", 410);
    $tpl = auNodeRow((int)$e['template_id']); if (!$tpl) $txt("template node removed\n", 410);
    $ip = clientIp(); if (!filter_var($ip, FILTER_VALIDATE_IP)) $txt("bad client ip\n", 400);
    $host = preg_replace('/[^A-Za-z0-9._-]/', '', mb_substr((string)(input()['hostname'] ?? ''), 0, 60));
    $row = $tpl; unset($row['id']);
    $row['name'] = mb_substr($e['name'] . ($host !== '' ? " · $host" : '') . ' #' . $e['id'], 0, 80);
    $row['host'] = $ip; $row['metrics'] = null; $row['disabled'] = 0; $row['maintenance'] = 0; $row['parent_id'] = null;
    foreach (['created_at', 'updated_at'] as $k) if (array_key_exists($k, $row)) $row[$k] = lnow();
    foreach (['last_check_at', 'last_push_at', 'maint_until', 'maint_reason', 'abuse_clear'] as $k) if (array_key_exists($k, $row)) $row[$k] = null;
    // 2.56.2: node mới có khoá riêng — link cài lỡ lộ cũng không lộ khoá chung của mọi node
    $nodeKey = bin2hex(random_bytes(16)); if (array_key_exists('node_token', $row) || insCol('px_nodes', 'node_token')) $row['node_token'] = $nodeKey; else $nodeKey = pxToken();
    $cols = array_keys($row);
    $pdo->prepare('INSERT INTO px_nodes (' . implode(',', array_map(fn($c) => preg_replace('/[^a-z0-9_]/', '', $c), $cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));
    $nid = (int)$pdo->lastInsertId();
    $pdo->prepare('UPDATE px_enroll SET node_id = ?, ip = ? WHERE id = ?')->execute([$nid, $ip, $e['id']]);
    if (!empty($e['cloud_id'])) $pdo->prepare('UPDATE px_cloud_servers SET node_id = ?, ip = ?, status = ? WHERE id = ?')->execute([$nid, $ip, 'running', $e['cloud_id']]);
    opsEvent($nid, 'enroll', 'info', "Node mới tự đăng ký từ $ip" . ($host !== '' ? " ($host)" : '') . " · chép cấu hình node #{$e['template_id']}");
    adminLog('px_node', "node #$nid tự đăng ký qua link cài 1 lệnh từ $ip");
    auTg("enroll:$nid", "🆕 Node mới đã tự cài và đăng ký: {$row['name']} ($ip)", 600);
    $type = (string)$tpl['type'];
    $lines = ['API_HOST=' . rtrim(pxPanelUrl(), '/'), 'API_KEY=' . $nodeKey, 'NODE_ID=' . $nid, 'NODE_TYPE=' . ($type === 'hysteria2' ? 'hysteria' : $type), 'LEVALS_KEY=' . auCfg()['enroll']['license'], 'SERVER_TYPE=levals'];
    $txt(implode("\n", $lines) . "\n");
}

/* ======================= 3. Tự thuê / trả VPS ======================= */
const AU_CLOUD = [
    'vultr' => ['Vultr', 'https://api.vultr.com/v2'],
    'digitalocean' => ['DigitalOcean', 'https://api.digitalocean.com/v2'],
    'hetzner' => ['Hetzner Cloud', 'https://api.hetzner.cloud/v1'],
];
function auCloudApi(string $method, string $path, ?array $body = null): array {
    $c = auCfg()['cloud']; $p = AU_CLOUD[$c['provider']] ?? null;
    if (!$p || $c['token'] === '') throw new RuntimeException('Chưa cấu hình nhà cung cấp VPS.');
    $r = ptHttp($p[1] . $path, $method, $body !== null ? json_encode($body, JSON_UNESCAPED_SLASHES) : null, ['Authorization: Bearer ' . $c['token'], 'Content-Type: application/json', 'Accept: application/json'], 25);
    if ($r[0] < 200 || $r[0] >= 300) {
        $j = $r[2]; $why = is_array($j) ? ($j['error']['message'] ?? $j['error'] ?? $j['message'] ?? '') : '';
        throw new RuntimeException($p[0] . ' báo lỗi (HTTP ' . $r[0] . ')' . (is_string($why) && $why !== '' ? ': ' . mb_substr($why, 0, 200) : ''));
    }
    return is_array($r[2]) ? $r[2] : [];
}
/** Kiểm tra API token + trả về danh sách vùng để chọn */
function auCloudTest(): array {
    $p = auCfg()['cloud']['provider'];
    $j = match ($p) { 'vultr' => auCloudApi('GET', '/regions?per_page=100'), 'digitalocean' => auCloudApi('GET', '/regions?per_page=100'), 'hetzner' => auCloudApi('GET', '/locations'), default => [] };
    $regions = match ($p) {
        'vultr' => array_map(fn($x) => [(string)$x['id'], ($x['city'] ?? $x['id']) . ', ' . ($x['country'] ?? '')], (array)($j['regions'] ?? [])),
        'digitalocean' => array_map(fn($x) => [(string)$x['slug'], (string)($x['name'] ?? $x['slug'])], array_filter((array)($j['regions'] ?? []), fn($x) => !empty($x['available']))),
        'hetzner' => array_map(fn($x) => [(string)$x['name'], ($x['city'] ?? $x['name']) . ', ' . ($x['country'] ?? '')], (array)($j['locations'] ?? [])),
        default => [],
    };
    return ['ok' => true, 'provider' => AU_CLOUD[$p][0], 'regions' => array_values($regions)];
}
/** Script chạy khi VPS khởi động lần đầu (cloud-init) */
function auCloudUserData(string $enrollUrl): string {
    return "#!/bin/bash\n# Levals AutoScale — tự cài levals-node và đăng ký vào panel\nset -e\nexport DEBIAN_FRONTEND=noninteractive\n(command -v curl >/dev/null) || (apt-get update -y && apt-get install -y curl) || (yum install -y curl)\n"
        . 'bash <(curl -fsSL ' . escapeshellarg(auInstallUrl()) . ') --enroll ' . escapeshellarg($enrollUrl) . "\n";
}
/** Thuê thêm 1 VPS: tạo link đăng ký → gọi API nhà cung cấp với user-data cài node */
function auCloudCreate(string $why, string $by): array {
    $c = auCfg()['cloud'];
    if ($c['token'] === '' || $c['region'] === '' || $c['plan'] === '') fail('Cấu hình nhà cung cấp VPS trước.');
    $live = (int)db()->query("SELECT COUNT(*) FROM px_cloud_servers WHERE status IN ('creating','running')")->fetchColumn();
    if ($live >= $c['max_servers']) fail("Đã đủ {$c['max_servers']} VPS tự thuê (giới hạn an toàn).");
    $pdo = db();
    $pdo->prepare('INSERT INTO px_cloud_servers (provider, status, reason, created_by, created_at) VALUES (?,?,?,?,?)')->execute([$c['provider'], 'creating', mb_substr($why, 0, 200), mb_substr($by, 0, 120), gmdate('Y-m-d H:i:s', auNow())]);
    $cid = (int)$pdo->lastInsertId();
    try {
        $en = auEnrollNew((int)$c['template_id'], $c['name'] . '-' . $cid, 6, $cid, $by);
        $name = $c['name'] . '-' . $cid; $ud = auCloudUserData($en['url']);
        [$sid, $ip] = match ($c['provider']) {
            'vultr' => (function () use ($c, $name, $ud) { $j = auCloudApi('POST', '/instances', ['region' => $c['region'], 'plan' => $c['plan'], 'os_id' => (int)($c['image'] ?: 2284), 'label' => $name, 'hostname' => $name, 'user_data' => base64_encode($ud), 'backups' => 'disabled']);
                return [(string)($j['instance']['id'] ?? ''), (string)($j['instance']['main_ip'] ?? '')]; })(),
            'digitalocean' => (function () use ($c, $name, $ud) { $j = auCloudApi('POST', '/droplets', ['name' => $name, 'region' => $c['region'], 'size' => $c['plan'], 'image' => $c['image'] ?: 'ubuntu-24-04-x64', 'user_data' => $ud, 'tags' => ['levals-auto']]);
                return [(string)($j['droplet']['id'] ?? ''), '']; })(),
            'hetzner' => (function () use ($c, $name, $ud) { $j = auCloudApi('POST', '/servers', ['name' => $name, 'server_type' => $c['plan'], 'location' => $c['region'], 'image' => $c['image'] ?: 'ubuntu-24.04', 'user_data' => $ud, 'labels' => ['levals' => 'auto']]);
                return [(string)($j['server']['id'] ?? ''), (string)($j['server']['public_net']['ipv4']['ip'] ?? '')]; })(),
        };
        if ($sid === '') throw new RuntimeException('Nhà cung cấp không trả về mã máy.');
        $pdo->prepare('UPDATE px_cloud_servers SET server_id = ?, ip = ? WHERE id = ?')->execute([mb_substr($sid, 0, 64), $ip ?: null, $cid]);
    } catch (\Throwable $e) {
        $pdo->prepare('UPDATE px_cloud_servers SET status = ?, reason = ? WHERE id = ?')->execute(['failed', mb_substr($why . ' · lỗi: ' . $e->getMessage(), 0, 250), $cid]);
        if ($e instanceof \App\Core\ApiResponse) throw $e;
        fail('Thuê VPS lỗi: ' . $e->getMessage());
    }
    adminLog('auto', "thuê VPS #$cid ({$c['provider']}): $why");
    auTg("cloud_up:$cid", "☁️ Đã thuê thêm VPS ({$c['provider']}, {$c['plan']} @ {$c['region']}) — $why. Node sẽ tự cài và đăng ký trong vài phút.", 600);
    return ['ok' => true, 'id' => $cid];
}
/** Trả (xoá) VPS tự thuê + tắt node của nó */
function auCloudDelete(int $id, string $why, string $by): array {
    $s = db()->prepare('SELECT * FROM px_cloud_servers WHERE id = ?'); $s->execute([$id]); $r = $s->fetch();
    if (!$r) fail('Không có VPS này.', 404);
    if ($r['status'] === 'deleted') fail('VPS này đã trả rồi.');
    if ($r['server_id']) {
        try { match ($r['provider']) { 'vultr' => auCloudApi('DELETE', '/instances/' . rawurlencode($r['server_id'])), 'digitalocean' => auCloudApi('DELETE', '/droplets/' . rawurlencode($r['server_id'])), 'hetzner' => auCloudApi('DELETE', '/servers/' . rawurlencode($r['server_id'])), default => null }; }
        catch (\Throwable $e) { if (!str_contains($e->getMessage(), 'HTTP 404')) fail('Trả VPS lỗi: ' . $e->getMessage()); }
    }
    if ($r['node_id']) { db()->prepare('UPDATE px_nodes SET disabled = 1, updated_at = ? WHERE id = ?')->execute([lnow(), $r['node_id']]); opsEvent((int)$r['node_id'], 'cloud', 'info', "Đã trả VPS và tắt node · $why"); }
    db()->prepare('UPDATE px_cloud_servers SET status = ?, deleted_at = ?, reason = ? WHERE id = ?')->execute(['deleted', gmdate('Y-m-d H:i:s', auNow()), mb_substr(($r['reason'] ? $r['reason'] . ' · ' : '') . 'trả: ' . $why, 0, 250), $id]);
    adminLog('auto', "trả VPS #$id: $why");
    auTg("cloud_down:$id", "☁️ Đã trả VPS #$id ({$r['provider']}) — $why", 600);
    return ['ok' => true];
}
/** Tải hiện tại của các node đang chạy: CPU trung bình 30 phút + node tự thuê đang rảnh */
function auCloudState(): array {
    $c = auCfg()['cloud'];
    $cpu = null;
    try { $s = db()->prepare('SELECT AVG(m.cpu) FROM px_node_metrics m JOIN px_nodes n ON n.id = m.node_id WHERE m.at >= ? AND n.disabled = 0 AND n.maintenance = 0 AND n.parent_id IS NULL'); $s->execute([gmdate('Y-m-d H:i', auNow() - 1800)]); $v = $s->fetchColumn(); $cpu = $v !== null && $v !== false ? round((float)$v, 1) : null; } catch (\Throwable $e) {}
    $srv = db()->query("SELECT * FROM px_cloud_servers WHERE status <> 'deleted' ORDER BY id DESC LIMIT 50")->fetchAll();
    return ['on' => $c['on'], 'cpu_avg_30m' => $cpu, 'up_pct' => $c['up_pct'], 'servers' => count(array_filter($srv, fn($x) => in_array($x['status'], ['creating', 'running'], true))), 'max_servers' => $c['max_servers']];
}
function auCloudList(): array {
    $rows = db()->query('SELECT c.*, n.name AS node_name, n.metrics AS node_metrics FROM px_cloud_servers c LEFT JOIN px_nodes n ON n.id = c.node_id ORDER BY c.id DESC LIMIT 50')->fetchAll();
    return array_map(function ($r) { $m = json_decode((string)$r['node_metrics'], true) ?: [];
        return ['id' => (int)$r['id'], 'provider' => $r['provider'], 'server_id' => $r['server_id'], 'ip' => $r['ip'], 'status' => $r['status'], 'node_id' => $r['node_id'] ? (int)$r['node_id'] : null, 'node' => $r['node_name'],
            'users' => (int)($m['users'] ?? $m['online'] ?? 0), 'reason' => $r['reason'], 'created_by' => $r['created_by'], 'created_at' => iso($r['created_at']), 'deleted_at' => iso($r['deleted_at'])]; }, $rows);
}
/** Mỗi 10 phút: quá tải → thuê thêm; VPS tự thuê rảnh lâu và hệ thống dư tải → trả; VPS tạo mà node không đăng ký sau 30 phút → trả */
function auCloudTick(): array {
    $c = auCfg()['cloud']; if (!$c['on'] || (int)gmdate('i', auNow()) % 10 !== 3) return [];
    $done = []; $st = auCloudState(); $pdo = db();
    // tạo hỏng: không đăng ký sau 30 phút
    $s = $pdo->prepare("SELECT id FROM px_cloud_servers WHERE status = 'creating' AND node_id IS NULL AND created_at < ?"); $s->execute([gmdate('Y-m-d H:i:s', auNow() - 1800)]);
    foreach ($s->fetchAll() as $r) { try { auCloudDelete((int)$r['id'], 'node không tự đăng ký sau 30 phút', 'AutoScale'); $done[] = 'cloud_stuck:' . $r['id']; } catch (\Throwable $e) { error_log('[vpn] cloud stuck ' . $e->getMessage()); } }
    if ($st['cpu_avg_30m'] !== null && $st['cpu_avg_30m'] >= $c['up_pct'] && $st['servers'] < $c['max_servers'] && cache()->add('au_cloud_up', 1, 3600)) {
        try { $r = auCloudCreate("CPU trung bình 30 phút {$st['cpu_avg_30m']}% ≥ {$c['up_pct']}%", 'AutoScale'); $done[] = 'cloud_up:' . $r['id']; } catch (\Throwable $e) { auTg('cloud_err', '☁️ Tự thuê VPS lỗi: ' . $e->getMessage(), 3600); }
    }
    if ($st['cpu_avg_30m'] !== null && $st['cpu_avg_30m'] < $c['up_pct'] / 2) {
        foreach (auCloudList() as $v) {
            if ($v['status'] !== 'running' || !$v['node_id'] || strtotime($v['created_at']) > auNow() - $c['idle_hours'] * 3600) continue;
            $q = $pdo->prepare('SELECT COALESCE(MAX(users), 0) FROM px_node_metrics WHERE node_id = ? AND at >= ?'); $q->execute([$v['node_id'], gmdate('Y-m-d H:i', auNow() - 3 * 3600)]);
            if ((int)$q->fetchColumn() > 0) continue;
            try { auCloudDelete($v['id'], "không có khách trong 3 giờ và tải chung thấp ({$st['cpu_avg_30m']}%)", 'AutoScale'); $done[] = 'cloud_down:' . $v['id']; } catch (\Throwable $e) { error_log('[vpn] cloud down ' . $e->getMessage()); }
            break;   // mỗi lượt trả tối đa 1 máy
        }
    }
    return $done;
}

/* ======================= 2. AI tự trả lời khách ======================= */
/** Sau khi AI soạn nháp: đánh giá độ chắc chắn → đủ thì gửi luôn */
function auTicketAutoSend(int $ticketId, string $draft): bool {
    $c = auCfg()['tickets']; if (!$c['autosend'] || trim($draft) === '') return false;
    $s = db()->prepare('SELECT * FROM pt_tickets WHERE id = ?'); $s->execute([$ticketId]); $t = $s->fetch(); if (!$t || $t['status'] === 'closed') return false;
    $m = db()->prepare('SELECT admin, body FROM pt_ticket_msgs WHERE ticket_id = ? ORDER BY id'); $m->execute([$ticketId]); $rows = $m->fetchAll();
    $cust = implode("\n", array_map(fn($r) => $r['body'], array_filter($rows, fn($r) => !$r['admin'])));
    if (preg_match(AU_SENSITIVE, $t['subject'] . "\n" . $cust)) return false;
    $auto = count(array_filter($rows, fn($r) => (string)$r['admin'] === 'AI'));
    if ($auto >= $c['max_per_ticket']) return false;
    $conv = implode("\n", array_map(fn($r) => ($r['admin'] ? 'NHÂN VIÊN' : 'KHÁCH') . ': ' . mb_substr($r['body'], 0, 1500), array_slice($rows, -8)));
    $sys = "Bạn kiểm duyệt bản nháp trả lời ticket hỗ trợ VPN trước khi tự gửi cho khách. Chấm độ chắc chắn 0-100 rằng bản nháp: trả lời đúng câu hỏi, chỉ dựa trên thông tin có thật, không hứa hẹn tiền bạc / chính sách, không cần nhân viên kiểm tra thêm.\n"
        . "Chỉ trả về JSON một dòng: {\"confidence\": số, \"needs_human\": true|false, \"why\": \"lý do ngắn\"}";
    try { $raw = ptAiChat($sys, [['role' => 'user', 'content' => "Chủ đề: {$t['subject']}\n\nHội thoại:\n$conv\n\nBẢN NHÁP:\n" . mb_substr($draft, 0, 4000)]], 200); }
    catch (\Throwable $e) { return false; }
    if (!preg_match('/\{.*\}/s', $raw, $mm) || !is_array($j = json_decode($mm[0], true))) return false;
    $conf = (int)($j['confidence'] ?? 0);
    if (!empty($j['needs_human']) || $conf < $c['min_conf']) return false;
    ptTicketAnswer($t, 'AI', $draft, false);
    db()->prepare('INSERT INTO pt_ai_actions (account_id, agent, question, answer, actions, created_at) VALUES (?,?,?,?,?,?)')
        ->execute([0, 'ticket', "Tự trả lời ticket #$ticketId (độ chắc chắn $conf%)", mb_substr($draft, 0, 4000), json_encode([['type' => 'ticket_reply', 'ticket_id' => $ticketId, 'confidence' => $conf, 'why' => mb_substr((string)($j['why'] ?? ''), 0, 200)]], JSON_UNESCAPED_UNICODE), gmdate('Y-m-d H:i:s', auNow())]);
    auTg("tk_auto:$ticketId:" . count($rows), "🤖 AI đã tự trả lời ticket #$ticketId ({$t['subject']}) — chắc chắn $conf%. Xem lại trong mục Ticket.", 60);
    return true;
}
/** Chat AI trên cổng khách */
function auChat(array $a, array $history, string $msg): array {
    $c = auCfg()['chat'];
    if (!$c['on'] || !function_exists('ptAiOn') || !ptAiOn()) fail('Trợ lý AI chưa bật — hãy mở ticket để nhân viên hỗ trợ.', 404);
    $msg = trim(mb_substr($msg, 0, 1000)); if ($msg === '') fail('Nhập câu hỏi.');
    if (!auRateHour('aichat:' . $a['id'], $c['per_hour'])) fail('Bạn đã hỏi nhiều trong 1 giờ — hãy mở ticket để nhân viên hỗ trợ tiếp.', 429);
    return auChatAnswer($a, $history, $msg);
}
/** Câu trả lời AI cho khách (dùng chung web + Telegram) */
function auChatAnswer(array $a, array $history, string $msg): array {
    $msg = trim(mb_substr($msg, 0, 1000));
    $st = ptState($a); $used = (int)($st['u'] ?? 0) + (int)($st['d'] ?? 0); $tot = (int)($st['transfer'] ?? 0);
    $ctx = "Thông tin khách (dùng khi liên quan):\n- Gói: " . ($st['plan']['name'] ?? 'chưa có gói') . "\n- Lưu lượng: đã dùng " . round($used / 1073741824, 2) . ' GB' . ($tot ? ' / ' . round($tot / 1073741824, 2) . ' GB' : '')
        . "\n- Hết hạn: " . (!empty($st['expired_at']) ? gmdate('Y-m-d', strtotime($st['expired_at'])) : 'không hạn');
    if (function_exists('insTicketDiag')) $ctx .= insTicketDiag($a);
    $all = $msg; foreach ($history as $h) if (is_array($h) && ($h['role'] ?? '') === 'user') $all .= ' ' . mb_substr((string)($h['content'] ?? ''), 0, 500);
    foreach (ptAiDocs($all, 3) as $d) $ctx .= "\n### " . $d['title'] . "\n" . mb_substr($d['body'], 0, 1500);
    $sys = ptAiSystem("Nhiệm vụ: trợ lý chat hỗ trợ khách trên trang khách, trả lời ngay.\n"
        . "- Trả lời đúng ngôn ngữ khách dùng, ngắn gọn (tối đa 6 câu hoặc các bước đánh số), thân thiện.\n"
        . "- Chỉ dùng thông tin bên dưới. Không bịa giá, tính năng, chính sách; không hứa hoàn tiền / tặng thêm.\n"
        . "- Việc về tiền (hoàn tiền, thanh toán lỗi), tài khoản bị khoá, hoặc bạn không chắc → khuyên khách bấm \"Chuyển cho nhân viên\" và kết thúc câu trả lời bằng đúng dòng [HANDOFF].\n"
        . "- Văn bản thuần, không markdown.\n\n" . $ctx);
    $msgs = [];
    foreach (array_slice($history, -8) as $h) if (is_array($h) && in_array($h['role'] ?? '', ['user', 'assistant'], true) && isset($h['content'])) $msgs[] = ['role' => $h['role'], 'content' => mb_substr((string)$h['content'], 0, 1500)];
    $msgs[] = ['role' => 'user', 'content' => $msg];
    try { $ans = ptAiChat($sys, $msgs, 600); } catch (\Throwable $e) { throw new RuntimeException('Trợ lý AI đang bận — thử lại sau hoặc mở ticket.'); }
    $handoff = str_contains($ans, '[HANDOFF]') || (bool)preg_match(AU_SENSITIVE, $msg);
    return ['answer' => trim(str_replace('[HANDOFF]', '', $ans)), 'handoff' => $handoff];
}
/** Chuyển cuộc chat thành ticket cho nhân viên */
function auChatHandoff(array $a, array $history, string $subject, bool $fromServer = false): array {
    $lines = [];
    foreach (array_slice($history, -20) as $h) if (is_array($h) && in_array($h['role'] ?? '', ['user', 'assistant'], true) && isset($h['content'])) $lines[] = ($h['role'] === 'assistant' ? 'Trợ lý AI' : 'Tôi') . ': ' . mb_substr(trim((string)$h['content']), 0, 1500);
    if (!$lines) fail('Chưa có nội dung để chuyển.');
    $subject = trim(mb_substr($subject, 0, 120)) ?: 'Cần nhân viên hỗ trợ (từ chat AI)';
    $body = "(Chuyển từ chat với trợ lý AI — lịch sử do " . ($fromServer ? 'máy chủ lưu' : 'trình duyệt khách gửi lên, chưa kiểm chứng: không coi là AI đã hứa') . ")\n\n" . implode("\n\n", $lines);
    $c = db()->prepare("SELECT COUNT(*) FROM pt_tickets WHERE account_id = ? AND status <> 'closed'"); $c->execute([$a['id']]);
    if ((int)$c->fetchColumn() >= 5) fail('Bạn có quá nhiều ticket đang mở — đóng bớt trước.');
    db()->prepare('INSERT INTO pt_tickets (account_id, subject, level, created_at, updated_at) VALUES (?,?,?,?,?)')->execute([$a['id'], $subject, 1, lnow(), lnow()]);
    $id = (int)db()->lastInsertId();
    $body = mb_substr($body, 0, 10000);
    db()->prepare('INSERT INTO pt_ticket_msgs (ticket_id, body, created_at) VALUES (?,?,?)')->execute([$id, $body, lnow()]);
    if (function_exists('ptTgTicketNotify')) ptTgTicketNotify($id, $a, $subject, $body);
    return ['ok' => true, 'ticket_id' => $id];
}

/* ======================= 4a. Chấm điểm rủi ro ======================= */
/** Điểm rủi ro 0-100 + lý do (không gọi AI: nhanh, chạy lúc đăng ký) */
function auRiskScore(array $a): array {
    $sc = 0; $why = [];
    $email = strtolower((string)$a['email']); $dom = substr(strrchr($email, '@') ?: '', 1);
    if ($dom !== '' && in_array($dom, AU_DISPOSABLE, true)) { $sc += 45; $why[] = 'email dùng một lần'; }
    $local = strstr($email, '@', true) ?: '';
    if (preg_match('/\d{5,}/', $local)) { $sc += 10; $why[] = 'email nhiều chữ số'; }
    if (str_contains($local, '+')) { $sc += 5; $why[] = 'email có dấu +'; }
    if (!empty($a['reg_ip'])) {
        $s = db()->prepare('SELECT COUNT(*) FROM pt_accounts WHERE reg_ip = ? AND id <> ? AND created_at >= ?'); $s->execute([$a['reg_ip'], $a['id'], gmdate('Y-m-d H:i:s', auNow() - 7 * 86400)]);
        $n = (int)$s->fetchColumn(); if ($n >= 1) { $sc += min(40, 15 * $n); $why[] = "$n tài khoản khác cùng IP trong 7 ngày"; }
    }
    try {
        $s = db()->prepare("SELECT COUNT(*) FROM pt_topups WHERE account_id = ? AND status = 'pending' AND created_at >= ?"); $s->execute([$a['id'], gmdate('Y-m-d H:i:s', auNow() - 3600)]);
        if (($n = (int)$s->fetchColumn()) >= 3) { $sc += 20; $why[] = "$n lệnh nạp chờ trong 1 giờ"; }
    } catch (\Throwable $e) {}
    if (!empty($a['tg_id']) || !empty($a['google_sub'])) { $sc -= 15; $why[] = 'đã liên kết Google / Telegram'; }
    return [max(0, min(100, $sc)), $why];
}
function auRiskUpdate(int $accId, string $when): ?int {
    $c = auCfg()['risk']; if (!$c['on'] || !insCol('pt_accounts', 'risk')) return null;
    $a = ptAcc($accId); if (!$a) return null;
    [$sc, $why] = auRiskScore($a);
    db()->prepare('UPDATE pt_accounts SET risk = ?, risk_why = ? WHERE id = ?')->execute([$sc, mb_substr(implode('; ', $why), 0, 250), $accId]);
    if ($sc >= $c['alert_at'] && (int)($a['risk'] ?? 0) < $c['alert_at']) auTg("risk:$accId", "⚠️ Khách rủi ro cao ($sc/100) lúc $when: {$a['email']}\n" . implode('; ', $why), 86400);
    return $sc;
}
/** Chặn dùng thử khi điểm rủi ro cao (gọi trong insTrialBlock) */
function auRiskTrialBlock(array $a): ?string {
    $c = auCfg()['risk']; if (!$c['on'] || !insCol('pt_accounts', 'risk')) return null;
    $sc = auRiskUpdate((int)$a['id'], 'nhận dùng thử') ?? 0;
    return $sc >= $c['block_trial_at'] ? 'Tài khoản cần xác minh thêm trước khi dùng thử — hãy liên kết Google / Telegram hoặc liên hệ hỗ trợ.' : null;
}
function auRiskList(): array {
    if (!insCol('pt_accounts', 'risk')) return [];
    $s = db()->query('SELECT id, email, risk, risk_why, reg_ip, status, created_at FROM pt_accounts WHERE risk >= 30 ORDER BY risk DESC, id DESC LIMIT 100');
    return array_map(fn($r) => ['id' => (int)$r['id'], 'email' => $r['email'], 'risk' => (int)$r['risk'], 'why' => $r['risk_why'], 'status' => $r['status'], 'created_at' => iso($r['created_at'])], $s->fetchAll());
}

/* ======================= 4b. Giữ chân khách ======================= */
/** Mỗi ngày 02:10 UTC: khách sắp hết hạn (không tự gia hạn) → mã giảm giá riêng; khách dùng ít hẳn đi → hỏi thăm */
function auRetainTick(): array {
    $c = auCfg()['retain']; if (!$c['on'] || gmdate('H:i', auNow()) !== '02:10') return [];
    $done = []; $pdo = db(); $now = auNow();
    $recent = fn(int $acc) => (bool)(function () use ($pdo, $acc, $now) { $s = $pdo->prepare('SELECT COUNT(*) FROM pt_retain_log WHERE account_id = ? AND sent_at >= ?'); $s->execute([$acc, gmdate('Y-m-d H:i:s', $now - 30 * 86400)]); return (int)$s->fetchColumn(); })();
    // sắp hết hạn
    $s = $pdo->prepare("SELECT a.*, u.expired_at AS px_exp FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE a.status = 'active' AND a.auto_renew = 0 AND u.expired_at > ? AND u.expired_at <= ? LIMIT 200");
    $s->execute([gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now + $c['days_before'] * 86400)]);
    foreach ($s->fetchAll() as $a) {
        if ($recent((int)$a['id'])) continue;
        $code = $c['coupon_pct'] > 0 ? auRetainCoupon((int)$a['id'], $c['coupon_pct'], $c['coupon_days']) : null;
        $days = max(1, (int)ceil((strtotime($a['px_exp'] . ' UTC') - $now) / 86400));
        [$title, $body] = auRetainText($a, 'expiring', ['days' => $days, 'code' => $code, 'pct' => $c['coupon_pct'], 'valid' => $c['coupon_days']]);
        ptNotify($a, 'promo', $title, $body, true, true);
        $pdo->prepare('INSERT INTO pt_retain_log (account_id, kind, coupon, sent_at) VALUES (?,?,?,?)')->execute([$a['id'], 'expiring', $code, gmdate('Y-m-d H:i:s', $now)]);
        $done[] = 'retain:' . $a['id'];
    }
    // dùng ít hẳn đi: 7 ngày gần nhất < (100 - drop_pct)% trung bình 7 ngày của 3 tuần trước
    $q = $pdo->prepare("SELECT a.*, SUM(CASE WHEN st.day >= ? THEN st.u + st.d ELSE 0 END) AS w1, SUM(CASE WHEN st.day < ? THEN st.u + st.d ELSE 0 END) / 3 AS wprev
        FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id JOIN px_stat st ON st.user_id = u.id
        WHERE a.status = 'active' AND u.expired_at > ? AND st.day >= ? GROUP BY a.id HAVING wprev > 1073741824 LIMIT 500");
    $d7 = gmdate('Y-m-d', $now - 7 * 86400);
    try { $q->execute([$d7, $d7, gmdate('Y-m-d H:i:s', $now + 7 * 86400), gmdate('Y-m-d', $now - 28 * 86400)]); $rows = $q->fetchAll(); } catch (\Throwable $e) { $rows = []; }
    foreach ($rows as $a) {
        if ((float)$a['w1'] >= (float)$a['wprev'] * (100 - $c['drop_pct']) / 100 || $recent((int)$a['id'])) continue;
        [$title, $body] = auRetainText($a, 'dropping', ['pct' => (int)round(100 - (float)$a['w1'] * 100 / max(1, (float)$a['wprev']))]);
        ptNotify($a, 'promo', $title, $body, true, true);
        $pdo->prepare('INSERT INTO pt_retain_log (account_id, kind, coupon, sent_at) VALUES (?,?,?,?)')->execute([$a['id'], 'dropping', null, gmdate('Y-m-d H:i:s', $now)]);
        $done[] = 'retain_drop:' . $a['id'];
    }
    if ($done) auTg('retain:' . gmdate('Ymd', $now), '💌 Giữ chân khách: đã gửi ' . count($done) . ' lời nhắn hôm nay.', 86400);
    return $done;
}
function auRetainCoupon(int $accId, int $pct, int $days): string {
    $code = 'BACK' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    db()->prepare('INSERT INTO pt_coupons (code, name, percent, amount, max_uses, per_user, starts_at, ends_at, uses, show_coupon, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$code, mb_substr("Giữ chân khách #$accId", 0, 80), $pct, 0, 1, 1, lnow(), gmdate('Y-m-d H:i:s', auNow() + $days * 86400), 0, 0, lnow(), lnow()]);
    return $code;
}
/** Lời nhắn giữ chân: AI viết (nếu bật) hoặc mẫu có sẵn */
function auRetainText(array $a, string $kind, array $v): array {
    $title = $kind === 'expiring' ? ($v['code'] ? "Gia hạn sớm — giảm {$v['pct']}% riêng cho bạn" : "Gói của bạn còn {$v['days']} ngày") : 'Mọi thứ vẫn ổn chứ?';
    $tpl = $kind === 'expiring'
        ? "Gói VPN của bạn sẽ hết hạn sau {$v['days']} ngày." . ($v['code'] ? " Dùng mã {$v['code']} để được giảm {$v['pct']}% khi gia hạn (hiệu lực {$v['valid']} ngày, chỉ dùng một lần)." : '') . "\nGia hạn ngay trong trang khách để không bị gián đoạn."
        : "Chúng tôi thấy bạn dùng VPN ít hơn hẳn tuần này (giảm khoảng {$v['pct']}%). Nếu kết nối chậm hoặc lỗi, hãy thử đổi máy chủ hoặc cập nhật lại link đăng ký — hoặc trả lời qua ticket, đội hỗ trợ sẽ giúp ngay.";
    if (!auCfg()['retain']['ai_text'] || !function_exists('ptAiOn') || !ptAiOn()) return [$title, $tpl];
    try {
        $ai = ptAiChat(ptAiSystem("Viết lại lời nhắn gửi khách hàng cho tự nhiên, ấm áp, ngắn (tối đa 4 câu), giữ NGUYÊN mọi con số, mã giảm giá và thời hạn. Không thêm ưu đãi khác. Văn bản thuần, không lời chào ký tên."), [['role' => 'user', 'content' => $tpl]], 300);
        $ai = trim($ai);
        $code = $v['code'] ?? null;
        if ($ai !== '' && (!$code || str_contains($ai, (string)$code))) return [$title, mb_substr($ai, 0, 1200)];
    } catch (\Throwable $e) {}
    return [$title, $tpl];
}
function auRetainReport(): array {
    $pdo = db(); $since = gmdate('Y-m-d H:i:s', auNow() - 30 * 86400);
    $s = $pdo->prepare('SELECT kind, COUNT(*) n FROM pt_retain_log WHERE sent_at >= ? GROUP BY kind'); $s->execute([$since]); $sent = array_column($s->fetchAll(), 'n', 'kind');
    $c = $pdo->prepare('SELECT COUNT(DISTINCT r.id) FROM pt_retain_log r JOIN pt_orders o ON o.account_id = r.account_id AND o.created_at >= r.sent_at AND o.created_at <= ' . (isMysql() ? 'DATE_ADD(r.sent_at, INTERVAL 14 DAY)' : "datetime(r.sent_at, '+14 days')") . ' WHERE r.sent_at >= ?');
    $c->execute([$since]); $conv = (int)$c->fetchColumn();
    $u = $pdo->prepare('SELECT COUNT(*) FROM pt_retain_log r JOIN pt_orders o ON o.coupon = r.coupon WHERE r.coupon IS NOT NULL AND r.sent_at >= ?'); $u->execute([$since]);
    return ['sent_expiring' => (int)($sent['expiring'] ?? 0), 'sent_dropping' => (int)($sent['dropping'] ?? 0), 'renewed_14d' => $conv, 'coupon_used' => (int)$u->fetchColumn()];
}

/* ======================= 2.56 · Link đăng ký cá nhân hoá ======================= */
/** Khoá dải mạng (gần đúng nhà mạng): /16 với IPv4, /32 với IPv6 */
function auNetKey(string $ip): string {
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) { $p = explode('.', $ip); return "v4:{$p[0]}.{$p[1]}"; }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) { $b = inet_pton($ip); return 'v6:' . bin2hex(substr($b, 0, 4)); }
    return '';
}
/** Mỗi 10 phút: ghi nhận khách (và dải mạng của khách) đang dùng ổn định node nào — trung bình trượt, lưu trong cache 14 ngày */
function auSubLearn(): array {
    if (!auCfg()['sub']['personal'] || (int)gmdate('i', auNow()) % 10 !== 5) return [];
    $since = gmdate('Y-m-d H:i:s', auNow() - 600);
    try { $s = db()->prepare('SELECT node_id, user_id, ips FROM px_alive WHERE at > ?'); $s->execute([$since]); $rows = $s->fetchAll(); } catch (\Throwable $e) { return []; }
    $pop = cache()->get('au_subpop'); $pop = is_array($pop) ? $pop : ['net' => [], 'user' => []];
    foreach (['net', 'user'] as $k) foreach ($pop[$k] as $key => $nodes) {   // giảm dần ~5% mỗi lượt → số đo cũ phai sau vài ngày
        foreach ($nodes as $nid => $w) { $w *= 0.95; if ($w < 0.05) unset($pop[$k][$key][$nid]); else $pop[$k][$key][$nid] = round($w, 3); }
        if (!$pop[$k][$key]) unset($pop[$k][$key]);
    }
    foreach ($rows as $r) {
        $nid = (int)$r['node_id']; $uid = (int)$r['user_id']; if ($nid <= 0 || $uid <= 0) continue;
        $pop['user'][$uid][$nid] = ($pop['user'][$uid][$nid] ?? 0) + 1;
        foreach (array_slice((array)json_decode((string)$r['ips'], true), 0, 4) as $ip) if (($k = auNetKey((string)$ip)) !== '') $pop['net'][$k][$nid] = ($pop['net'][$k][$nid] ?? 0) + 1;
    }
    foreach (['net' => 20000, 'user' => 50000] as $k => $cap) if (count($pop[$k]) > $cap) $pop[$k] = array_slice($pop[$k], -$cap, null, true);
    cache()->put('au_subpop', $pop, 14 * 86400);
    return ['sub_learn:' . count($rows)];
}
/** Điểm gắn bó 0..1 của khách với từng node: 60% node chính khách hay dùng + 40% node người cùng dải mạng hay dùng */
function auSubAffinity(?array $u, string $ip): array {
    if (!auCfg()['sub']['personal']) return [];
    $pop = cache()->get('au_subpop'); if (!is_array($pop)) return [];
    $share = function (?array $m): array { if (!$m) return []; $t = array_sum($m); return $t > 0 ? array_map(fn($w) => $w / $t, $m) : []; };
    $us = $share($u ? ($pop['user'][(int)$u['id']] ?? null) : null);
    $ns = $share(($k = auNetKey($ip)) !== '' ? ($pop['net'][$k] ?? null) : null);
    $out = [];
    foreach (array_unique(array_merge(array_keys($us), array_keys($ns))) as $nid) $out[(int)$nid] = 0.6 * ($us[$nid] ?? 0) + 0.4 * ($ns[$nid] ?? 0);
    return $out;
}
function auSubStats(): array {
    $pop = cache()->get('au_subpop');
    return ['nets' => is_array($pop) ? count($pop['net'] ?? []) : 0, 'users' => is_array($pop) ? count($pop['user'] ?? []) : 0];
}

/* ======================= 2.56 · AI trả lời khách trên Telegram ======================= */
/** Tin nhắn thường (không phải lệnh) của khách đã liên kết → AI trả lời như chat trên web. Trả true nếu đã xử lý */
function auTgAi(array $a, string $chat, string $text): bool {
    $c = auCfg()['chat']; if (!$c['tg'] || !function_exists('ptAiOn') || !ptAiOn() || $text === '' || str_starts_with($text, '/')) return false;
    $hk = 'au_tgh:' . $chat; $h = cache()->get($hk); $h = is_array($h) ? $h : [];
    try {
        if (!auRateHour('aichat:' . $a['id'], $c['per_hour'])) { ptTgSend($chat, 'Bạn đã hỏi nhiều trong 1 giờ — bấm nút bên dưới để chuyển cho nhân viên.'); $r = ['answer' => '', 'handoff' => true]; }
        else $r = auChatAnswer($a, $h, $text);
    } catch (\Throwable $e) { $r = ['answer' => 'Trợ lý AI đang bận — bấm nút bên dưới để chuyển cho nhân viên.', 'handoff' => true]; }
    $h[] = ['role' => 'user', 'content' => mb_substr($text, 0, 1000)];
    if ($r['answer'] !== '') $h[] = ['role' => 'assistant', 'content' => mb_substr($r['answer'], 0, 1500)];
    cache()->put($hk, array_slice($h, -12), 7200);
    $kb = [[['text' => '👤 Chuyển cho nhân viên', 'callback_data' => 'aih']]];
    if ($r['answer'] !== '') ptTgApi('sendMessage', ['chat_id' => $chat, 'text' => '🤖 ' . $r['answer'], 'disable_web_page_preview' => true] + ($r['handoff'] ? ['reply_markup' => ['inline_keyboard' => $kb]] : []));
    elseif ($r['handoff']) ptTgApi('sendMessage', ['chat_id' => $chat, 'text' => 'Chuyển cuộc trò chuyện cho nhân viên?', 'reply_markup' => ['inline_keyboard' => $kb]]);
    return true;
}
/** Nút "Chuyển cho nhân viên" trên Telegram */
function auTgCallback(array $cq): void {
    $chat = (string)($cq['message']['chat']['id'] ?? '');
    ptTgApi('answerCallbackQuery', ['callback_query_id' => (string)($cq['id'] ?? '')]);
    if ($chat === '' || ($cq['message']['chat']['type'] ?? '') !== 'private') return;
    $f = db()->prepare('SELECT * FROM pt_accounts WHERE tg_id = ?'); $f->execute([$chat]); $a = $f->fetch(); if (!$a) return;
    $h = cache()->get('au_tgh:' . $chat); $h = is_array($h) ? $h : [];
    try { $r = auChatHandoff($a, $h, 'Cần nhân viên hỗ trợ (từ Telegram AI)', true); cache()->forget('au_tgh:' . $chat); ptTgSend($chat, "✅ Đã chuyển cho nhân viên — ticket #{$r['ticket_id']}. Nhân viên sẽ trả lời tại đây và trong trang khách."); }
    catch (\App\Core\ApiResponse $e) { throw $e; }
    catch (\Throwable $e) { ptTgSend($chat, 'Chưa chuyển được — hãy mở ticket trong trang khách: ' . ptUrl('tickets')); }
}

/* ======================= 2.56 · Dự báo dung lượng ======================= */
/** Hồi quy tuyến tính đơn: trả [hệ số góc / ngày, giá trị cuối ước lượng] */
function auLinReg(array $ys): array {
    $n = count($ys); if ($n < 2) return [0.0, (float)($ys[0] ?? 0)];
    $mx = ($n - 1) / 2; $my = array_sum($ys) / $n; $num = 0; $den = 0;
    foreach (array_values($ys) as $i => $y) { $num += ($i - $mx) * ($y - $my); $den += ($i - $mx) ** 2; }
    $b = $den ? $num / $den : 0; return [$b, $my + $b * ($n - 1 - $mx)];
}
/** Mỗi node: lưu lượng 28 ngày, tăng trưởng / tuần, đỉnh băng thông 3 ngày so với băng thông đo được, hạn mức tháng */
function auForecast(): array {
    $pdo = db(); $now = auNow(); $days = 28;
    $from = gmdate('Y-m-d', $now - $days * 86400);
    $s = $pdo->prepare('SELECT node_id, day, SUM(u + d) b FROM px_stat WHERE day >= ? GROUP BY node_id, day'); $s->execute([$from]);
    $series = [];
    foreach ($s->fetchAll() as $r) $series[(int)$r['node_id']][$r['day']] = (int)$r['b'];
    $peak = [];
    try { $q = $pdo->prepare('SELECT node_id, MAX(up + down) p FROM px_node_metrics WHERE at >= ? GROUP BY node_id'); $q->execute([gmdate('Y-m-d H:i', $now - 3 * 86400)]); foreach ($q->fetchAll() as $r) $peak[(int)$r['node_id']] = (float)$r['p']; } catch (\Throwable $e) {}
    $mStart = gmdate('Y-m-01', $now); $dim = (int)gmdate('t', $now); $dom = (int)gmdate('j', $now);
    $nodes = []; $alertDays = auCfg()['forecast']['alert_days'];
    foreach ($pdo->query('SELECT id, name, metrics, transfer_enable FROM px_nodes WHERE parent_id IS NULL AND disabled = 0')->fetchAll() as $nr) {
        $id = (int)$nr['id']; $ys = [];
        for ($i = $days; $i >= 1; $i--) $ys[] = $series[$id][gmdate('Y-m-d', $now - $i * 86400)] ?? 0;
        $avg7 = array_sum(array_slice($ys, -7)) / 7; $prev7 = array_sum(array_slice($ys, -14, 7)) / 7;
        [$slope] = auLinReg($ys);
        $growth = $avg7 > 0 ? round($slope * 7 / max(1, $avg7) * 100, 1) : 0.0;   // %/tuần theo xu hướng 28 ngày
        $mm = json_decode((string)$nr['metrics'], true) ?: [];
        $bw = (int)($mm['bandwidth']['down_mbps'] ?? 0);
        $peakMbps = isset($peak[$id]) ? round($peak[$id] * 8 / 1e6, 1) : null;   // up+down là byte/giây
        $util = ($bw > 0 && $peakMbps !== null) ? round($peakMbps / $bw * 100, 1) : null;
        $full = null;   // số ngày tới khi đỉnh chạm 90% băng thông nếu tăng trưởng giữ nguyên
        if ($util !== null) { if ($util >= 90) $full = 0; elseif ($growth > 0.5) $full = (int)ceil(log(90 / max(1, $util)) / log(1 + $growth / 100) * 7); }
        $capB = (int)($nr['transfer_enable'] ?? 0); $usedM = 0; $proj = null; $capDay = null;
        if ($capB > 0) {
            foreach ($series[$id] ?? [] as $d => $b) if ($d >= $mStart) $usedM += $b;
            $proj = $usedM + $avg7 * ($dim - $dom + 1);
            if ($proj > $capB && $avg7 > 0) $capDay = gmdate('Y-m-d', $now + (int)max(0, ($capB - $usedM) / $avg7) * 86400);
        }
        $risk = ($full !== null && $full <= $alertDays) || $capDay !== null;
        $nodes[] = ['id' => $id, 'name' => $nr['name'], 'avg7_gb' => round($avg7 / 1073741824, 2), 'prev7_gb' => round($prev7 / 1073741824, 2), 'growth_week_pct' => $growth,
            'peak_mbps' => $peakMbps, 'bw_mbps' => $bw ?: null, 'util_pct' => $util, 'days_to_full' => $full, 'cap_gb' => $capB ? round($capB / 1073741824) : null,
            'month_proj_gb' => $proj !== null ? round($proj / 1073741824, 1) : null, 'cap_exceed_on' => $capDay, 'risk' => $risk,
            'series_gb' => array_map(fn($b) => round($b / 1073741824, 2), $ys)];
    }
    usort($nodes, fn($a, $b) => [$b['risk'], $a['days_to_full'] ?? 9999] <=> [$a['risk'], $b['days_to_full'] ?? 9999]);
    $tot = array_map(fn($i) => array_sum(array_map(fn($n) => $n['series_gb'][$i], $nodes)), range(0, $days - 1));
    [$ts] = auLinReg($tot); $t7 = array_sum(array_slice($tot, -7)) / 7;
    $risky = array_values(array_filter($nodes, fn($n) => $n['risk']));
    $need = 0; foreach ($risky as $n) if ($n['days_to_full'] !== null && $n['util_pct']) $need += max(0, $n['util_pct'] / 70 - 1);
    return ['nodes' => $nodes, 'total_series_gb' => $tot, 'total_growth_week_pct' => $t7 > 0 ? round($ts * 7 / $t7 * 100, 1) : 0, 'risky' => count($risky),
        'suggest_nodes' => (int)ceil($need), 'alert_days' => $alertDays, 'at' => gmdate('c', $now)];
}
/** Mỗi ngày 03:20 UTC: node sắp đầy / sắp vượt hạn mức tháng → báo Telegram (mỗi node 1 lần / ngày) */
function auForecastTick(): array {
    if (gmdate('H:i', auNow()) !== '03:20') return [];
    $f = auForecast(); $msg = [];
    foreach ($f['nodes'] as $n) if ($n['risk'] && cache()->add('au_fc:' . $n['id'] . ':' . gmdate('Ymd', auNow()), 1, 86400))
        $msg[] = "• {$n['name']}: " . implode('; ', array_filter([$n['days_to_full'] !== null ? ($n['days_to_full'] === 0 ? "đỉnh đã ≥ 90% băng thông ({$n['util_pct']}%)" : "đỉnh chạm 90% băng thông sau ~{$n['days_to_full']} ngày (đang {$n['util_pct']}%, tăng {$n['growth_week_pct']}%/tuần)") : null,
            $n['cap_exceed_on'] ? "vượt hạn mức tháng {$n['cap_gb']} GB khoảng {$n['cap_exceed_on']}" : null]));
    if ($msg) auTg('fc:' . gmdate('Ymd', auNow()), "📈 Dự báo dung lượng\n" . implode("\n", $msg) . ($f['suggest_nodes'] ? "\nGợi ý: thêm khoảng {$f['suggest_nodes']} node." : ''), 86400);
    return $msg ? ['forecast:' . count($msg)] : [];
}

/* ======================= 2.56 · Báo cáo tuần AI ======================= */
/** Nhận định AI cho báo cáo tuần (null nếu tắt / AI lỗi) */
function auWeeklyAi(array $w): ?string {
    if ((!auCfg()['weekly']['ai'] && empty($w['__force'])) || !function_exists('ptAiOn') || !ptAiOn()) return null;
    unset($w['__force']);
    $from = $w['from'] . ' 00:00:00'; $to = gmdate('Y-m-d H:i:s', strtotime($w['to'] . ' UTC') + 86400);
    $ev = db()->prepare("SELECT n.name, e.kind, e.level, e.message FROM px_node_events e LEFT JOIN px_nodes n ON n.id = e.node_id WHERE e.level <> 'info' AND e.created_at >= ? AND e.created_at < ? ORDER BY e.id DESC LIMIT 60");
    $ev->execute([$from, $to]);
    $ap = db()->prepare("SELECT question, results FROM pt_ai_actions WHERE agent IN ('autopilot','triage') AND created_at >= ? AND created_at < ?"); $ap->execute([$from, $to]);
    $auto = 0; foreach ($ap->fetchAll() as $r) foreach ((array)json_decode((string)$r['results'], true) as $x) if (!empty($x['ok']) && ($x['by'] ?? '') !== 'pending') $auto++;
    $fc = auForecast(); foreach ($fc['nodes'] as &$n) unset($n['series_gb']); unset($n);
    $data = ['so_lieu_tuan' => $w, 'su_co' => array_map(fn($r) => [$r['name'] ?? '?', $r['kind'], $r['level'], mb_substr((string)$r['message'], 0, 160)], $ev->fetchAll()),
        'viec_tu_dong_da_lam' => $auto, 'giu_chan_khach_30_ngay' => auRetainReport(), 'du_bao_dung_luong' => array_diff_key($fc, ['total_series_gb' => 1])];
    $sys = ptAiSystem("Nhiệm vụ: viết phần nhận định cho báo cáo tuần gửi chủ dịch vụ VPN qua Telegram.\n"
        . "Chỉ dựa trên DỮ LIỆU JSON (UTC; byte; tiền là đơn vị nhỏ nhất của tiền tệ panel). Không bịa số.\n"
        . "Viết tiếng Việt, văn bản thuần, tối đa 18 dòng, gồm đúng 4 mục có tiêu đề ngắn: 1) Điểm chính tuần này, 2) Sự cố & nguyên nhân gốc (gom sự cố cùng nguyên nhân), 3) Khách hàng & doanh thu, 4) Việc nên làm tuần tới (3-5 gạch đầu dòng cụ thể, ưu tiên theo tác động).");
    try { $t = trim(ptAiChat($sys, [['role' => 'user', 'content' => mb_substr(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 40000)]], 1200)); }
    catch (\Throwable $e) { error_log('[vpn] weekly ai ' . $e->getMessage()); return null; }
    if ($t === '') return null;
    $h = json_decode((string)setting('au_weekly_hist', ''), true) ?: [];
    array_unshift($h, ['from' => $w['from'], 'to' => $w['to'], 'text' => mb_substr($t, 0, 6000), 'stats' => insWeeklyText($w), 'at' => gmdate('c', auNow())]);
    setSetting('au_weekly_hist', json_encode(array_slice($h, 0, 12), JSON_UNESCAPED_UNICODE));
    return $t;
}

/* ======================= Tick + route ======================= */
function auTick(): array {
    $done = [];
    foreach (['auPilotTick', 'auCloudTick', 'auRetainTick', 'auSubLearn', 'auForecastTick'] as $f) { try { $done = array_merge($done, $f()); } catch (\Throwable $e) { if ($e instanceof \App\Core\ApiResponse) continue; error_log("[vpn] $f " . $e->getMessage()); } }
    return $done;
}
/** admin_ops_ai_pilot* / admin_ops_cloud* / admin_ops_enroll* / admin_ops_abuse_clear / admin_ops_evade (không khớp → trả về để route cũ xử lý) */
function auOpsRoute(string $action, array $me): void {
    switch ($action) {
    case 'admin_ops_ai_pilot':
        session_write_close_compat();
        out(['cfg' => auCfgOut(), 'log' => auPilotLog(), 'evade' => json_decode((string)setting('au_evade_hist', ''), true) ?: [], 'levels' => array_map(fn($ks) => array_map(fn($k) => [$k, OPS_AI_ACTIONS[$k][1] ?? $k], $ks), AU_LEVEL_ACTIONS), 'ai' => function_exists('ptAiOn') && ptAiOn()]);
    case 'admin_ops_ai_pilot_save':
        requirePost(); $in = input(); out(['cfg' => auCfgSave('autopilot', is_array($in['cfg'] ?? null) ? $in['cfg'] : [])]);
    case 'admin_ops_cloud_save':
        requirePost(); $in = input(); out(['cfg' => auCfgSave('cloud', is_array($in['cfg'] ?? null) ? $in['cfg'] : [])['cloud'], 'state' => auCloudState()]);
    case 'admin_ops_ai_pilot_run':
        requirePost(); if (!auCfg()['autopilot']['on']) fail('Bật Autopilot trước.'); if (!cache()->add('au_pilot_manual', 1, 60)) fail('Vừa chạy — đợi 1 phút.');
        $r = auPilotSweep(); if (!$r) fail('AI không phản hồi — kiểm tra cấu hình Trợ lý AI.', 424); out($r + ['log' => auPilotLog()]);
    case 'admin_ops_ai_pilot_undo':
        requirePost(); out(auPilotUndo($me, int_in('id'), (int)(input()['i'] ?? 0)) + ['log' => auPilotLog()]);
    case 'admin_ops_cloud':
        session_write_close_compat(); out(['cfg' => auCfgOut()['cloud'], 'state' => auCloudState(), 'servers' => auCloudList(), 'providers' => array_map(fn($p) => $p[0], AU_CLOUD)]);
    case 'admin_ops_cloud_test':
        requirePost(); try { out(auCloudTest()); } catch (\RuntimeException $e) { fail($e->getMessage(), 424); }
    case 'admin_ops_cloud_up':
        requirePost(); out(auCloudCreate('thuê tay bởi ' . ($me['email'] ?? 'admin'), (string)($me['email'] ?? 'admin')) + ['servers' => auCloudList()]);
    case 'admin_ops_cloud_del':
        requirePost(); out(auCloudDelete(int_in('id'), 'trả tay bởi ' . ($me['email'] ?? 'admin'), (string)($me['email'] ?? 'admin')) + ['servers' => auCloudList()]);
    case 'admin_ops_enroll':
        session_write_close_compat(); out(['list' => auEnrollList(), 'license_set' => auCfg()['enroll']['license'] !== '', 'install_url' => auInstallUrl()]);
    case 'admin_ops_enroll_new':
        requirePost(); $in = input();
        if (trim((string)($in['license'] ?? '')) !== '') auCfgSave('enroll', ['license' => (string)$in['license']]);
        out(auEnrollNew(int_in('template_id'), lstr('name', 60), max(1, min(168, (int)($in['hours'] ?? 24))), null, (string)($me['email'] ?? 'admin')) + ['list' => auEnrollList()]);
    case 'admin_ops_abuse_clear':
        requirePost(); out(auAbuseClear(int_in('node_id'), int_in('uid')));
    case 'admin_ops_evade':
        requirePost(); $old = auEvadeApply(int_in('node_id'), int_in('port'), 'đổi tay bởi ' . ($me['email'] ?? 'admin')); out(['ok' => true, 'from' => $old]);
    // 2.56
    case 'admin_ops_sni':
        requirePost(); $sni = strtolower(lstr('sni', 253));
        if (!preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/D', $sni)) fail('Tên miền SNI không hợp lệ.');
        $old = auSniApply(int_in('node_id'), $sni, 'đổi tay bởi ' . ($me['email'] ?? 'admin')); out(['ok' => true, 'from' => $old]);
    case 'admin_ops_forecast':
        session_write_close_compat(); out(auForecast() + ['cfg' => auCfg()['forecast']]);
    case 'admin_ops_ai_weekly':
        session_write_close_compat(); $c = auCfg();
        out(['hist' => json_decode((string)setting('au_weekly_hist', ''), true) ?: [], 'cfg' => ['weekly' => $c['weekly'], 'sub' => $c['sub'], 'forecast' => $c['forecast']], 'sub_stats' => auSubStats(), 'ai' => function_exists('ptAiOn') && ptAiOn()]);
    case 'admin_ops_ai_weekly_run':
        requirePost(); if (!cache()->add('au_weekly_manual', 1, 60)) fail('Vừa chạy — đợi 1 phút.');
        if (!function_exists('ptAiOn') || !ptAiOn()) fail('Cấu hình Trợ lý AI trước.');
        $w = insWeekly(); $t = auWeeklyAi($w + ['__force' => 1]); if ($t === null) fail('AI không phản hồi — kiểm tra cấu hình Trợ lý AI.', 424);
        if (!empty(input()['send'])) ptAdminTg(insWeeklyText($w) . "\n\n🤖 Nhận định của AI\n" . $t);
        out(['text' => $t, 'hist' => json_decode((string)setting('au_weekly_hist', ''), true) ?: []]);
    case 'admin_ops_ai_auto_save':
        requirePost(); $in = input(); $sec = (string)($in['section'] ?? '');
        if (!in_array($sec, ['sub', 'weekly', 'forecast'], true)) fail('Mục cấu hình không hợp lệ.');
        auCfgSave($sec, is_array($in['cfg'] ?? null) ? $in['cfg'] : []); $c = auCfg();
        out(['cfg' => ['weekly' => $c['weekly'], 'sub' => $c['sub'], 'forecast' => $c['forecast']]]);
    }
}
/** admin_pt_autocx* (tự trả lời ticket, chat AI, giữ chân, rủi ro) */
function auPtAdminRoute(string $action): void {
    switch ($action) {
    case 'admin_pt_autocx':
        session_write_close_compat();
        $c = auCfgOut();
        out(['cfg' => ['tickets' => $c['tickets'], 'chat' => $c['chat'], 'retain' => $c['retain'], 'risk' => $c['risk']], 'retain' => auRetainReport(), 'risky' => auRiskList(), 'ai' => function_exists('ptAiOn') && ptAiOn(),
            'auto_replies' => array_map(fn($r) => ['id' => (int)$r['id'], 'at' => iso($r['created_at']), 'question' => $r['question']], db()->query("SELECT id, question, created_at FROM pt_ai_actions WHERE agent = 'ticket' ORDER BY id DESC LIMIT 20")->fetchAll())]);
    case 'admin_pt_autocx_save':
        requirePost(); $in = input(); $sec = (string)($in['section'] ?? '');
        if (!in_array($sec, ['tickets', 'chat', 'retain', 'risk'], true)) fail('Mục cấu hình không hợp lệ.');
        auCfgSave($sec, is_array($in['cfg'] ?? null) ? $in['cfg'] : []);
        $c = auCfgOut(); out(['cfg' => ['tickets' => $c['tickets'], 'chat' => $c['chat'], 'retain' => $c['retain'], 'risk' => $c['risk']]]);
    case 'admin_pt_autocx_rescore':
        requirePost(); if (!auCfg()['risk']['on']) fail('Bật chấm điểm rủi ro trước.');
        $ids = db()->query('SELECT id FROM pt_accounts WHERE created_at >= \'' . gmdate('Y-m-d H:i:s', auNow() - 30 * 86400) . '\' ORDER BY id DESC LIMIT 2000')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) auRiskUpdate((int)$id, 'chấm lại');
        out(['ok' => true, 'count' => count($ids), 'risky' => auRiskList()]);
    }
}
