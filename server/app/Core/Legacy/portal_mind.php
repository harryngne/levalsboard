<?php
/**
 * 2.46 · Levals NodeMind™ (levals-node ≥ 0.53): node tự chẩn đoán + tự sửa việc an toàn, phát hiện khách lạm dụng;
 * panel nhận kết quả, ghi sự cố, nhờ AI Agent phân tích. Chính sách hành động:
 *   - Việc an toàn (xoá cache DNS, đo lại outbound, đồng bộ cấu hình, báo Telegram) → tự chạy, báo sau.
 *   - Việc ảnh hưởng tới khách (tạm ngưng khách, khởi động lại / bảo trì / tắt node) → tạo yêu cầu chờ chủ trang duyệt
 *     (Bảo mật quản trị → Duyệt thao tác), duyệt xong mới chạy.
 */

const MIND_KINDS = [
    'flood' => ['Flood kết nối', 1, 'hour'],
    'scan' => ['Quét cổng / quét IP', 6, 'hour'],
    'smtp' => ['Gửi thư rác (SMTP cổng 25)', 24, 'hour'],
    'torrent' => ['BitTorrent', 1, 'hour'],
    'sharing' => ['Chia sẻ tài khoản (nhiều IP)', 1, 'hour'],
    'share_net' => ['Chia sẻ tài khoản (nhiều mạng cùng lúc)', 1, 'hour'],   // 2.50: ShareGuard (levals-node ≥ 0.60)
];
/** Hành động AI an toàn: tự chạy khi AI tự phân tích (không cần duyệt) */
const MIND_SAFE_ACTIONS = ['node_flush_dns', 'node_reprobe', 'node_sync', 'notify_admin'];
const MIND_TRIAGE_COOLDOWN = 1800;

function mindCfg(): array {
    $j = json_decode((string)setting('mind_cfg', ''), true) ?: [];
    $kinds = [];
    foreach (MIND_KINDS as $k => [$label, $amount, $unit]) {
        $c = is_array($j['kinds'][$k] ?? null) ? $j['kinds'][$k] : [];
        $kinds[$k] = ['label' => $label, 'suggest' => array_key_exists('suggest', $c) ? (bool)$c['suggest'] : true,
            'amount' => max(1, min(720, (int)($c['amount'] ?? $amount))), 'unit' => in_array($c['unit'] ?? '', ['minute', 'hour', 'day'], true) ? $c['unit'] : $unit];
    }
    $on = fn($k) => !array_key_exists($k, $j) || !empty($j[$k]);
    return ['abuse_on' => $on('abuse_on'), 'triage_on' => $on('triage_on'), 'kinds' => $kinds,
        'tg_on' => $on('tg_on'),   // 2.47: báo Telegram mỗi lần node tự xử lý / có lỗi
        'anom_on' => $on('anom_on'), 'anom_x' => max(2, min(20, (int)($j['anom_x'] ?? 3))), 'anom_min_gb' => max(1, min(1000, (int)($j['anom_min_gb'] ?? 5)))];   // 2.47: khách dùng bất thường
}

/* ---------- 1. Trạng thái chẩn đoán node gửi lên (nằm trong metrics) ---------- */
function mindClean($m): ?array {
    if (!is_array($m)) return null;
    $lv = fn($v) => in_array($v, ['ok', 'warn', 'error'], true) ? $v : 'ok';
    $checks = [];
    foreach (array_slice((array)($m['checks'] ?? []), 0, 12) as $c) {
        if (!is_array($c) || !preg_match('/^[a-z_]{1,16}$/D', (string)($c['key'] ?? ''))) continue;
        $checks[] = ['key' => (string)$c['key'], 'level' => $lv($c['level'] ?? ''), 'msg' => mb_substr((string)($c['msg'] ?? ''), 0, 160), 'value' => round((float)($c['value'] ?? 0), 1)];
    }
    $acts = [];
    foreach (array_slice((array)($m['actions'] ?? []), 0, 10) as $a) {
        if (!is_array($a) || !preg_match('/^[a-z_]{1,24}$/D', (string)($a['act'] ?? ''))) continue;
        $acts[] = ['at' => max(0, (int)($a['at'] ?? 0)), 'act' => (string)$a['act'], 'reason' => mb_substr((string)($a['reason'] ?? ''), 0, 200), 'by' => mb_substr((string)($a['by'] ?? ''), 0, 40)];
    }
    return ['at' => max(0, (int)($m['at'] ?? 0)), 'checks' => $checks, 'actions' => $acts];
}
/** Sự cố khi một mục chẩn đoán chuyển sang lỗi / hồi phục, và khi node tự xử lý (hành động mới) */
function mindTransitions(array $n, ?array $new, $prev): void {
    if (!$new || !function_exists('opsEvent')) return;
    $prev = is_array($prev) ? $prev : [];
    $pl = []; foreach ((array)($prev['checks'] ?? []) as $c) $pl[$c['key'] ?? ''] = $c['level'] ?? 'ok';
    foreach ($new['checks'] as $c) {
        $was = $pl[$c['key']] ?? 'ok';
        if ($c['level'] === 'error' && $was !== 'error') {
            opsEvent((int)$n['id'], 'mind', 'error', 'NodeMind: ' . $c['msg']); mindTg($n, '🔴 Lỗi: ' . $c['msg']);
            if ($c['key'] === 'inbound' && function_exists('insBlockSuggest')) insBlockSuggest($n, $c['msg']);   // 2.48: BlockWatch
        }
        elseif ($c['level'] === 'ok' && $was === 'error') { opsEvent((int)$n['id'], 'mind', 'info', 'NodeMind: hết lỗi — ' . $c['msg']); mindTg($n, '🟢 Hết lỗi: ' . $c['msg']); }
    }
    $lastAt = 0; foreach ((array)($prev['actions'] ?? []) as $a) $lastAt = max($lastAt, (int)($a['at'] ?? 0));
    foreach (array_reverse($new['actions']) as $a) {
        if ($a['at'] > $lastAt && $a['by'] === 'nodemind') { opsEvent((int)$n['id'], 'mind', 'info', "NodeMind tự xử lý: {$a['act']} — {$a['reason']}"); mindTg($n, '🛠 Tự xử lý: ' . (MIND_ACT_LABEL[$a['act']] ?? $a['act']) . " — {$a['reason']}"); }
    }
}

/* ---------- 1b. 2.47: báo Telegram tóm tắt (gom theo node, tối đa 1 tin / node / 5 phút; phần dồn gửi ở phút sau) ---------- */
const MIND_ACT_LABEL = ['flush_dns' => 'xoá bộ nhớ đệm DNS', 'reprobe' => 'đo lại outbound'];
function mindTg(array $n, string $line): void {
    if (!function_exists('ptAdminTg') || !mindCfg()['tg_on']) return;
    $k = 'mind_tgq:' . (int)$n['id'];
    $q = cache()->get($k);
    $lines = is_array($q) && is_array($q['lines'] ?? null) ? $q['lines'] : [];
    $lines[] = gmdate('H:i') . ' UTC · ' . mb_substr($line, 0, 300);
    cache()->put($k, ['name' => (string)($n['name'] ?? ('#' . $n['id'])), 'lines' => array_slice($lines, -20)], 3600);
    mindTgFlushOne((int)$n['id']);
}
function mindTgFlushOne(int $id): bool {
    $k = 'mind_tgq:' . $id; $q = cache()->get($k);
    if (!is_array($q) || empty($q['lines'])) return false;
    if (!cache()->add('mind_tgl:' . $id, 1, 300)) return false;
    cache()->forget($k);
    ptAdminTg("🧠 NodeMind · node {$q['name']}\n" . implode("\n", $q['lines']));
    return true;
}
/** Mỗi phút (opsTick): gửi phần tin đã dồn của các node */
function mindTgFlush(): array {
    $done = [];
    try { foreach (db()->query('SELECT id FROM px_nodes WHERE parent_id IS NULL')->fetchAll(PDO::FETCH_COLUMN) as $id) if (mindTgFlushOne((int)$id)) $done[] = 'mind_tg:' . $id; } catch (\Throwable $e) {}
    return $done;
}

/* ---------- 2. Yêu cầu chờ chủ trang duyệt (dùng chung hộp Duyệt thao tác) ---------- */
function mindApproval(string $action, string $akey, string $summary, array $input, string $requester): ?int {
    $pj = json_encode(['input' => $input, 'get' => []], JSON_UNESCAPED_UNICODE);
    try {
        $s = db()->prepare("SELECT id FROM pt_approvals WHERE akey = ? AND status = 'pending' AND payload = ?"); $s->execute([$akey, $pj]);
        if ($id = (int)$s->fetchColumn()) return null;   // đã có yêu cầu giống hệt đang chờ
        db()->prepare('INSERT INTO pt_approvals (action, akey, summary, payload, requester_id, requester, ip, created_at) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([$action, $akey, mb_substr($summary, 0, 300), $pj, 0, mb_substr($requester, 0, 190), null, lnow()]);
        return (int)db()->lastInsertId();
    } catch (\Throwable $e) { error_log('[vpn] mind approval ' . $e->getMessage()); return null; }
}

/* ---------- 3. Phát hiện lạm dụng node gửi lên ---------- */
function opsMindIn(array $node, $abuse): int {
    if (!is_array($abuse) || !$abuse) return 0;
    $cfg = mindCfg(); $n = 0;
    $allow = function_exists('pxAllowedNodeUidMap') ? pxAllowedNodeUidMap($node) : null;
    foreach (array_slice($abuse, 0, 50) as $f) {
        if (!is_array($f)) continue;
        $kind = (string)($f['kind'] ?? ''); $uid = (int)($f['uid'] ?? 0);
        if (!isset(MIND_KINDS[$kind]) || $uid <= 0 || ($allow !== null && !isset($allow[$uid]))) continue;
        $detail = mb_substr((string)($f['detail'] ?? ''), 0, 200);
        $s = db()->prepare('SELECT a.id, a.email, a.status, a.susp_since, x.name FROM px_users x LEFT JOIN pt_accounts a ON a.px_user_id = x.id WHERE x.id = ? LIMIT 1'); $s->execute([$uid]); $u = $s->fetch() ?: [];
        $who = $u['email'] ?? ($u['name'] ?? "#$uid");
        $ips = array_values(array_filter(array_map('strval', array_slice((array)($f['ips'] ?? []), 0, 8)), fn($ip) => filter_var($ip, FILTER_VALIDATE_IP)));
        if ($ips) $detail .= ' · IP: ' . implode(', ', array_slice($ips, 0, 4));
        if (function_exists('opsEvent')) opsEvent((int)$node['id'], 'abuse', 'warn', "Lạm dụng · {$who}: " . MIND_KINDS[$kind][0] . " — $detail");
        if ($ips && in_array($kind, ['sharing', 'share_net'], true) && function_exists('insShareGeo')) insShareGeo($node, $uid, (string)$who, $ips);   // 2.50: tra quốc gia, báo khi nhiều nước
        $n++;
        $kc = $cfg['kinds'][$kind];
        if (!$cfg['abuse_on'] || !$kc['suggest'] || empty($u['id']) || !empty($u['susp_since']) || ($u['status'] ?? '') !== 'active') continue;
        if (!cache()->add('mind_sugg:' . $u['id'], 1, 3600)) continue;   // mỗi khách tối đa 1 đề xuất / giờ (nhiều node cùng báo)
        $units = ['minute' => 'phút', 'hour' => 'giờ', 'day' => 'ngày'];
        $sum = "Tạm ngưng {$who} {$kc['amount']} {$units[$kc['unit']]} — " . MIND_KINDS[$kind][0] . " trên node {$node['name']}: $detail";
        $id = mindApproval('admin_pt_account', 'admin_pt_account:suspend', $sum,
            ['id' => (int)$u['id'], 'op' => 'suspend', 'mode' => 'service', 'amount' => $kc['amount'], 'unit' => $kc['unit'], 'reason' => 'Phát hiện ' . mb_strtolower(MIND_KINDS[$kind][0]), 'note' => "NodeMind · node {$node['name']} · $detail", 'notify' => 1],
            "NodeMind · node {$node['name']}");
        if ($id && function_exists('ptAdminTg')) ptAdminTg("🛡 NodeMind phát hiện " . MIND_KINDS[$kind][0] . " — {$who} trên node {$node['name']}\n$detail\n\nĐề xuất: tạm ngưng {$kc['amount']} {$units[$kc['unit']]}. Duyệt tại Bảo mật quản trị → Duyệt thao tác (yêu cầu #$id).");
    }
    return $n;
}

/* ---------- 4. AI tự phân tích sự cố node (gọi mỗi phút trong opsTick) ---------- */
function mindAiContextFor(int $nodeId): array {
    $c = [];
    foreach (opsNodes() as $x) if ($x['id'] === $nodeId) $c['node'] = array_intersect_key($x, array_flip(['id', 'name', 'type', 'country', 'state', 'cpu', 'mem', 'disk', 'conns', 'users', 'version', 'uptime']));
    $s = db()->prepare('SELECT metrics FROM px_nodes WHERE id = ?'); $s->execute([$nodeId]); $m = json_decode((string)$s->fetchColumn(), true) ?: [];
    $c['nodemind'] = $m['mind'] ?? null;
    $c['outbounds'] = array_map(fn($o) => array_intersect_key((array)$o, array_flip(['healthy', 'rtt_ms', 'seamless', 'exit', 'down_since'])), (array)($m['outbounds'] ?? []));
    $c['events_6h'] = array_map(fn($e) => [$e['at'], $e['level'], $e['message']], array_filter(opsEventsList(['node_id' => $nodeId, 'limit' => 40]), fn($e) => strtotime($e['at']) >= time() - 21600));
    return $c;
}
function opsAiTriage(int $nodeId, string $why): ?array {
    if (!function_exists('ptAiOn') || !ptAiOn()) return null;
    $ctx = mindAiContextFor($nodeId); if (empty($ctx['node'])) return null;
    $allowed = array_values(array_filter(json_decode((string)setting('ops_ai_actions', ''), true) ?: array_keys(OPS_AI_ACTIONS), fn($k) => isset(OPS_AI_ACTIONS[$k]) && (str_starts_with($k, 'node_') || $k === 'notify_admin')));
    if (!$allowed) return null;
    $acts = implode("\n", array_map(fn($k) => "- $k: " . OPS_AI_ACTIONS[$k][1] . (in_array($k, MIND_SAFE_ACTIONS, true) ? ' (tự chạy ngay)' : ' (chờ chủ trang duyệt)'), $allowed));
    $sys = "Bạn là AI vận hành node VPN Levals (NodeMind). Node đang có sự cố: $why.\n"
        . "Chỉ dựa trên DỮ LIỆU JSON bên dưới (thời gian UTC; nodemind.checks là chẩn đoán node tự đo; nodemind.actions là việc node đã tự làm). Không bịa số liệu.\n"
        . "Trả lời tiếng Việt, tối đa 6 gạch đầu dòng: nguyên nhân khả dĩ nhất, bằng chứng, việc nên làm.\n"
        . "Nếu nên hành động, thêm ở CUỐI một khối:\n```actions\n[{\"type\":\"node_flush_dns\",\"node_id\":$nodeId,\"reason\":\"...\"}]\n```\n"
        . "Hành động được phép:\n$acts\nƯu tiên việc an toàn; chỉ đề xuất khởi động lại / bảo trì / tắt node khi có căn cứ rõ. Không đề xuất gì nếu node tự xử lý đã đủ.\n\nDỮ LIỆU:\n" . json_encode($ctx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    try { $ans = ptAiChat(mb_substr($sys, 0, 40000), [['role' => 'user', 'content' => 'Phân tích sự cố và đề xuất xử lý.']], 900); } catch (\Throwable $e) { error_log('[vpn] ai triage ' . $e->getMessage()); return null; }
    $actions = [];
    if (preg_match('/```actions\s*(\[.*?\])\s*```/s', $ans, $m)) {
        $ans = trim(str_replace($m[0], '', $ans));
        foreach (array_slice(json_decode($m[1], true) ?: [], 0, 4) as $a) if (is_array($a) && in_array($a['type'] ?? '', $allowed, true) && ($x = opsAiNormAction($a))) $actions[] = $x;
    }
    db()->prepare('INSERT INTO pt_ai_actions (account_id, agent, question, answer, actions, created_at) VALUES (?,?,?,?,?,?)')->execute([0, 'triage', mb_substr("Tự phân tích: $why", 0, 500), $ans, $actions ? json_encode($actions, JSON_UNESCAPED_UNICODE) : null, lnow()]);
    $aiId = (int)db()->lastInsertId(); $res = []; $nodeName = $ctx['node']['name'];
    foreach ($actions as $i => $a) {
        if (in_array($a['type'], MIND_SAFE_ACTIONS, true)) {
            try { $msg = opsAiRun($a, 'AI NodeMind (tự động)'); $res[$i] = ['ok' => true, 'msg' => $msg, 'by' => 'auto', 'at' => gmdate('c')]; }
            catch (\Throwable $e) { $res[$i] = ['ok' => false, 'msg' => mb_substr($e->getMessage(), 0, 200), 'by' => 'auto', 'at' => gmdate('c')]; }
        } elseif (function_exists('auPilotGuard') && auCfg()['autopilot']['on'] && auPilotGuard($a) === null) {   // 2.54: Autopilot toàn quyền → tự chạy
            $res[$i] = auPilotRun($a);
        } else {
            $id = mindApproval('admin_ops_ai_run', 'admin_ops_ai_run', 'AI đề xuất: ' . OPS_AI_ACTIONS[$a['type']][1] . ' · ' . ($a['node'] ?? $a['user'] ?? '') . ' — ' . $a['reason'], ['ai_id' => $aiId, 'i' => $i], "AI NodeMind · node $nodeName");
            $res[$i] = ['ok' => true, 'msg' => $id ? "chờ duyệt (yêu cầu #$id)" : 'đã có yêu cầu giống đang chờ', 'by' => 'pending', 'at' => gmdate('c')];
        }
    }
    if ($res) db()->prepare('UPDATE pt_ai_actions SET results = ? WHERE id = ?')->execute([json_encode($res, JSON_UNESCAPED_UNICODE), $aiId]);
    if (function_exists('opsEvent')) opsEvent($nodeId, 'ai', 'info', 'AI đã phân tích: ' . mb_substr(preg_replace('/\s+/', ' ', $ans), 0, 220));
    if (function_exists('ptAdminTg')) ptAdminTg("🤖 AI NodeMind · node $nodeName\nSự cố: $why\n\n" . mb_substr($ans, 0, 1500) . ($res ? "\n\nHành động: " . implode('; ', array_map(fn($a, $r) => OPS_AI_ACTIONS[$a['type']][1] . ' → ' . $r['msg'], $actions, $res)) : ''));
    return ['id' => $aiId, 'answer' => $ans, 'actions' => $actions, 'results' => $res];
}
/** Mỗi phút: node nào có mục chẩn đoán đang lỗi mà chưa được AI xem trong 30 phút → AI tự phân tích (tối đa 2 node / phút) */
function mindTick(): array {
    $cfg = mindCfg(); if (!$cfg['triage_on'] || !function_exists('ptAiOn') || !ptAiOn()) return [];
    $seen = json_decode((string)setting('mind_triaged', ''), true) ?: []; $done = []; $now = time();
    foreach ($seen as $k => $t) if ($now - (int)$t > 86400) unset($seen[$k]);
    try { $rows = db()->query('SELECT id, name, metrics, disabled, maintenance FROM px_nodes WHERE parent_id IS NULL')->fetchAll(); } catch (\Throwable $e) { return []; }
    foreach ($rows as $r) {
        if (count($done) >= 2) break;
        if (!empty($r['disabled']) || !empty($r['maintenance'])) continue;
        $m = json_decode((string)$r['metrics'], true) ?: [];
        $errs = array_values(array_filter((array)($m['mind']['checks'] ?? []), fn($c) => ($c['level'] ?? '') === 'error'));
        if (!$errs) continue;
        $key = $r['id'] . '|' . implode(',', array_map(fn($c) => $c['key'], $errs));
        if (isset($seen[$key]) && $now - (int)$seen[$key] < MIND_TRIAGE_COOLDOWN) continue;
        $seen[$key] = $now; setSetting('mind_triaged', json_encode($seen));   // ghi trước khi gọi AI: lỗi AI cũng không gọi lại liên tục
        if (opsAiTriage((int)$r['id'], implode('; ', array_map(fn($c) => $c['msg'], $errs)))) $done[] = 'triage:' . $r['id'];
    }
    return $done;
}

/* ---------- 5. Dữ liệu trang NodeMind ---------- */
function mindOverview(): array {
    $nodes = [];
    try { $rows = db()->query('SELECT id, name, metrics, node_ver, disabled FROM px_nodes WHERE parent_id IS NULL ORDER BY sort, id')->fetchAll(); } catch (\Throwable $e) { $rows = []; }
    foreach ($rows as $r) {
        $m = json_decode((string)$r['metrics'], true) ?: [];
        $nodes[] = ['id' => (int)$r['id'], 'name' => $r['name'], 'version' => $r['node_ver'], 'disabled' => !empty($r['disabled']), 'mind' => is_array($m['mind'] ?? null) ? $m['mind'] : null];
    }
    $ev = array_values(array_filter(opsEventsList(['limit' => 200]), fn($e) => in_array($e['kind'], ['abuse', 'mind', 'ai'], true) && strtotime($e['at']) >= time() - 86400));
    $s = db()->query("SELECT * FROM pt_ai_actions WHERE agent = 'triage' ORDER BY id DESC LIMIT 10");
    $tri = array_map(fn($r) => ['id' => (int)$r['id'], 'question' => $r['question'], 'answer' => $r['answer'], 'actions' => json_decode((string)$r['actions'], true) ?: [], 'results' => json_decode((string)$r['results'], true) ?: (object)[], 'at' => iso($r['created_at'])], $s->fetchAll());
    $p = (int)db()->query("SELECT COUNT(*) FROM pt_approvals WHERE status = 'pending' AND requester_id = 0")->fetchColumn();
    return ['cfg' => mindCfg(), 'nodes' => $nodes, 'events' => array_slice($ev, 0, 80), 'triage' => $tri, 'pending' => $p, 'ai_on' => function_exists('ptAiOn') && ptAiOn(),
        'safe' => MIND_SAFE_ACTIONS, 'kinds' => array_map(fn($v) => $v[0], MIND_KINDS), 'anom' => function_exists('insAnomList') ? insAnomList() : []];
}
