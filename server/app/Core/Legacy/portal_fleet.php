<?php
/* 2.59 · Tự động cho node: cập nhật cuốn chiếu, đo băng thông VPS định kỳ, tự sửa node offline qua SSH.
 *        AI: viết luật bằng lời, chẩn đoán node theo yêu cầu, gợi ý giá & khuyến mãi, nhận diện kiểu chặn. */

function flNow(): int { return function_exists('auNow') ? auNow() : time(); }
function flCfg(): array {
    $d = ['roll_canary_min' => 30, 'roll_batch' => 2, 'roll_batch_min' => 10, 'bw_on' => true, 'bw_hour' => 20, 'bw_drop' => 50,
        'heal_on' => false, 'heal_reinstall' => false, 'heal_after_min' => 6];
    $j = json_decode((string)setting('fl_cfg', ''), true); $c = is_array($j) ? array_merge($d, array_intersect_key($j, $d)) : $d;
    foreach (['roll_canary_min' => [5, 240], 'roll_batch' => [1, 20], 'roll_batch_min' => [3, 120], 'bw_hour' => [0, 23], 'bw_drop' => [20, 90], 'heal_after_min' => [3, 60]] as $k => [$lo, $hi]) $c[$k] = max($lo, min($hi, (int)$c[$k]));
    foreach (['bw_on', 'heal_on', 'heal_reinstall'] as $k) $c[$k] = (bool)$c[$k];
    return $c;
}
function flCfgSave(array $in): array {
    $c = array_merge(flCfg(), array_intersect_key($in, flCfg()));
    setSetting('fl_cfg', json_encode($c)); return flCfg();
}
function flOnlineWin(): int { return max(300, 3 * (int)pxIntervals()['pull_interval'] + 60); }
function flOnline(array $n): bool { return !empty($n['last_check_at']) && flNow() - strtotime($n['last_check_at'] . ' UTC') <= flOnlineWin(); }
function flRoots(): array { return array_values(array_filter(pxNodes(), fn($n) => empty($n['parent_id']))); }
function flUsers(int $nid): int { $s = db()->prepare('SELECT COUNT(DISTINCT user_id) FROM px_alive WHERE node_id = ? AND at > ?'); $s->execute([$nid, gmdate('Y-m-d H:i:s', flNow() - 600)]); return (int)$s->fetchColumn(); }

/* ======================= 1. Cập nhật cuốn chiếu ======================= */
/** Trạng thái: running / paused / done / failed / stopped. Đơn vị cập nhật = một VPS (các instance cùng IP cập nhật chung) */
function flRoll(): ?array { $r = json_decode((string)setting('fl_roll', ''), true); return is_array($r) ? $r : null; }
function flRollSave(array $r): void { $r['log'] = array_slice($r['log'] ?? [], -60); setSetting('fl_roll', json_encode($r, JSON_UNESCAPED_UNICODE)); }
function flRollLog(array &$r, string $msg, bool $tg = false): void {
    $r['log'][] = ['at' => gmdate('c', flNow()), 'msg' => $msg];
    if ($tg && function_exists('ptAdminTg')) ptAdminTg("🔄 Cập nhật cuốn chiếu: $msg");
}
/** Bắt đầu: chọn node thử trước (canary) — mặc định node online có ít khách nhất */
function flRollStart(int $canaryId, string $by): array {
    if (($cur = flRoll()) && in_array($cur['status'], ['running', 'paused'], true)) fail('Đang có một đợt cập nhật cuốn chiếu — dừng nó trước.');
    $latest = pxNodeLatestVersion(true); if (!preg_match('/^\d+\.\d+\.\d+$/D', $latest)) fail('Không xác định được phiên bản levals-node mới nhất.');
    $g = pxGroupNodesByVps(pxNodes(), true); $units = [];
    foreach ($g['clusters'] as $k => $cl) {
        $nodes = array_values(array_filter($cl['nodes'], fn($n) => empty($n['disabled']) && ($n['kernel'] ?? 'native') !== 'xray'));
        $old = array_values(array_filter($nodes, fn($n) => ($v = trim((string)($n['node_ver'] ?? ''))) !== '' && version_compare($v, $latest, '<')));
        if (!$old) continue;
        $units[] = ['key' => $k, 'ids' => array_map(fn($n) => (int)$n['id'], $old), 'names' => array_map(fn($n) => $n['name'], $old),
            'prev' => trim((string)$old[0]['node_ver']), 'online' => count(array_filter($old, 'flOnline')), 'users' => array_sum(array_map(fn($n) => flUsers((int)$n['id']), $old))];
    }
    if (!$units) fail("Mọi node đã ở bản mới nhất v$latest.");
    $online = array_values(array_filter($units, fn($u) => $u['online'] > 0)); if (!$online) fail('Không có VPS nào đang online để cập nhật.');
    $ci = null;
    if ($canaryId > 0) foreach ($units as $i => $u) if (in_array($canaryId, $u['ids'], true)) $ci = $i;
    if ($ci === null) { usort($units, fn($a, $b) => [$b['online'] > 0 ? 1 : 0, $a['users']] <=> [$a['online'] > 0 ? 1 : 0, $b['users']]); $ci = 0; }   // online trước, ít khách trước
    if ($units[$ci]['online'] === 0) fail('Node thử trước đang offline — chọn node khác.');
    $canary = $units[$ci]; array_splice($units, $ci, 1);
    usort($units, fn($a, $b) => $a['users'] <=> $b['users']);   // ít khách trước
    $c = flCfg();
    $r = ['status' => 'running', 'target' => $latest, 'by' => $by, 'started_at' => gmdate('c', flNow()), 'phase' => 'send', 'step' => 0,
        'queue' => array_merge([$canary], $units), 'cur' => [], 'done' => [], 'failed' => [], 'cfg' => ['canary_min' => $c['roll_canary_min'], 'batch' => $c['roll_batch'], 'batch_min' => $c['roll_batch_min']], 'log' => []];
    flRollLog($r, "bắt đầu cập nhật lên v$latest — thử trước trên " . implode(', ', $canary['names']) . ', còn ' . count($units) . ' VPS', true);
    flRollSave($r); adminLog('px_node', "bắt đầu cập nhật cuốn chiếu lên v$latest");
    return $r;
}
/** Gửi lệnh cập nhật (hoặc quay về) tới một node qua WebSocket + REST — cùng kênh với FleetOTA */
function flSendOta(int $nid, string $ver): void {
    try { \Illuminate\Support\Facades\Cache::put("ws:update:$nid", $ver, 180); \Illuminate\Support\Facades\Cache::put("ota:rest:$nid", $ver, 1800); } catch (\Throwable $e) {}
    if (function_exists('pxNodeSetOtaMetric')) pxNodeSetOtaMetric($nid, ['state' => 'queued', 'target' => preg_replace('/@.*$/', '', $ver), 'progress' => 4, 'downloaded_bytes' => 0, 'total_bytes' => 0,
        'message' => str_ends_with($ver, '@rollback') ? 'Cập nhật cuốn chiếu: đang quay về bản cũ…' : 'Cập nhật cuốn chiếu: đã gửi lệnh…', 'at' => time()]);
}
/** Kiểm tra sức khoẻ sau cập nhật: mọi instance online, đúng bản, không lỗi mới, khách quay lại ≥ 50% */
function flRollHealth(array $u, string $target, string $since): ?string {
    $byId = array_column(pxNodes(), null, 'id');
    foreach ($u['ids'] as $id) {
        $n = $byId[$id] ?? null; if (!$n) continue;
        if (!flOnline($n)) return "{$n['name']} offline sau khi cập nhật";
        if (version_compare(trim((string)($n['node_ver'] ?? '')), $target, '<')) return "{$n['name']} vẫn chạy v" . ($n['node_ver'] ?: '?');
        $err = array_filter(opsEventsList(['node_id' => $id, 'level' => 'error', 'limit' => 20]), fn($e) => strtotime($e['at'] . (str_contains($e['at'], 'T') ? '' : ' UTC')) >= strtotime($since) && !in_array($e['kind'] ?? '', ['diag', 'ota'], true));
        if ($err) return "{$n['name']} báo lỗi: " . mb_substr((string)reset($err)['message'], 0, 120);
    }
    $now = array_sum(array_map('flUsers', $u['ids']));
    if ($u['users'] >= 4 && $now < $u['users'] * 0.5) return "khách trên " . implode(', ', $u['names']) . " giảm từ {$u['users']} còn $now";
    return null;
}
/** Mỗi phút: tiến trình cập nhật cuốn chiếu */
function flRollTick(): array {
    $r = flRoll(); if (!$r || $r['status'] !== 'running') return [];
    $now = flNow(); $c = $r['cfg']; $byId = array_column(pxNodes(), null, 'id');
    if ($r['phase'] === 'send') {
        if (!$r['queue']) { $r['status'] = 'done'; flRollLog($r, "xong — " . count($r['done']) . " VPS đã lên v{$r['target']}", true); flRollSave($r); return ['roll:done']; }
        $n = $r['step'] === 0 ? 1 : $c['batch'];
        $r['cur'] = array_splice($r['queue'], 0, $n);
        foreach ($r['cur'] as &$u) {
            $leader = null; foreach ($u['ids'] as $id) if (isset($byId[$id]) && flOnline($byId[$id])) { $leader = $id; break; }
            $u['leader'] = $leader; if ($leader) flSendOta($leader, $r['target']);
        }
        unset($u);
        $r['phase'] = 'apply'; $r['phase_at'] = gmdate('c', $now);
        flRollLog($r, ($r['step'] === 0 ? 'thử trước: ' : 'đợt ' . $r['step'] . ': ') . implode(', ', array_merge(...array_map(fn($u) => $u['names'], $r['cur']))));
        flRollSave($r); return ['roll:send'];
    }
    $since = $r['phase_at']; $el = $now - strtotime($since);
    if ($r['phase'] === 'apply') {   // chờ node tải bản mới và khởi động lại (tối đa 20 phút)
        $ok = true; foreach ($r['cur'] as $u) foreach ($u['ids'] as $id) if (version_compare(trim((string)($byId[$id]['node_ver'] ?? '')), $r['target'], '<')) $ok = false;
        if ($ok) { $r['phase'] = 'watch'; $r['phase_at'] = gmdate('c', $now); flRollLog($r, 'đã lên bản mới, theo dõi ' . ($r['step'] === 0 ? $c['canary_min'] : $c['batch_min']) . ' phút'); flRollSave($r); return ['roll:applied']; }
        if ($el > 1200) return flRollFail($r, 'quá 20 phút mà node chưa lên v' . $r['target'] . ' (kiểm tra kênh kết nối / dung lượng đĩa)');
        return [];
    }
    if ($r['phase'] === 'watch') {
        foreach ($r['cur'] as $u) if (($why = flRollHealth($u, $r['target'], $since)) !== null && !str_contains($why, 'giảm từ')) return flRollFail($r, $why);   // offline / lỗi → dừng ngay
        if ($el < 60 * ($r['step'] === 0 ? $c['canary_min'] : $c['batch_min'])) return [];
        foreach ($r['cur'] as $u) if (($why = flRollHealth($u, $r['target'], $since)) !== null) return flRollFail($r, $why);
        foreach ($r['cur'] as $u) $r['done'][] = $u;
        flRollLog($r, ($r['step'] === 0 ? 'node thử trước ổn định' : 'đợt ' . $r['step'] . ' ổn định') . ' — tiếp tục', $r['step'] === 0);
        $r['cur'] = []; $r['step']++; $r['phase'] = 'send'; flRollSave($r);
        return ['roll:ok'];
    }
    return [];
}
/** Lỗi: dừng đợt cập nhật, quay về bản cũ trên các node vừa cập nhật (levals-node ≥ 0.65), báo Telegram */
function flRollFail(array $r, string $why): array {
    $r['status'] = 'failed'; $back = [];
    foreach ($r['cur'] as $u) {
        $r['failed'][] = $u;
        $byId = array_column(pxNodes(), null, 'id');
        foreach ($u['ids'] as $id) {
            $v = trim((string)($byId[$id]['node_ver'] ?? ''));
            if ($v !== '' && version_compare($v, '0.65.0', '>=') && version_compare($u['prev'], '0.60.0', '>=') && $v !== $u['prev']) { flSendOta($id, $u['prev'] . '@rollback'); $back[] = $byId[$id]['name']; }
        }
    }
    flRollLog($r, "DỪNG: $why" . ($back ? ' — đang quay về v' . $r['cur'][0]['prev'] . ' trên ' . implode(', ', $back) : ' — node chưa hỗ trợ tự quay về (cần levals-node ≥ 0.65 ở bản đang chạy), hãy kiểm tra tay') . '. Các VPS còn lại chưa bị đụng tới.', true);
    flRollSave($r);
    return ['roll:failed'];
}

/* ======================= 2. Đo băng thông VPS định kỳ ======================= */
/** Lịch sử: setting fl_bw = {node_id: [[unix, mbps], …]} (30 lần gần nhất) */
function flBwHist(): array { $h = json_decode((string)setting('fl_bw', ''), true); return is_array($h) ? $h : []; }
function flBwTick(): array {
    $c = flCfg(); if (!$c['bw_on']) return [];
    $now = flNow(); $done = []; $hist = flBwHist(); $changed = false;
    foreach (flRoots() as $n) {
        $nid = (int)$n['id']; if (!empty($n['disabled']) || ($n['kernel'] ?? 'native') === 'xray') continue;
        // ghi nhận kết quả mới (node báo bandwidth trong trạng thái sau khi đo)
        $m = is_array($n['metrics'] ?? null) ? $n['metrics'] : (json_decode((string)($n['metrics'] ?? ''), true) ?: []);
        $bw = $m['bandwidth'] ?? null; $at = (int)($bw['at'] ?? 0); $mbps = (float)($bw['down_mbps'] ?? 0);
        $list = $hist[$nid] ?? [];
        if ($at > 0 && $mbps > 0 && (!$list || end($list)[0] < $at)) {
            $list[] = [$at, round($mbps, 1)]; $hist[$nid] = array_slice($list, -30); $changed = true;
            if ($why = flBwDrop($hist[$nid], $c['bw_drop'])) {
                if (cache()->add("fl_bw_alert:$nid", 1, 86400)) {
                    if (function_exists('ptAdminTg')) ptAdminTg("🐢 VPS node {$n['name']} có thể đang bị bóp băng thông: $why");
                    if (function_exists('opsEvent')) opsEvent($nid, 'bandwidth', 'warn', "Băng thông tụt: $why");
                    $done[] = "bw_drop:$nid";
                }
            }
        }
        // mỗi ngày đo 1 lần vào giờ đã đặt (rải phút theo node), chỉ khi node online
        if ((int)gmdate('G', $now) === $c['bw_hour'] && (int)gmdate('i', $now) === $nid % 55 && flOnline($n) && cache()->add("fl_bw_run:$nid:" . gmdate('Ymd', $now), 1, 86400)) {
            try { insDiagStart($nid, 'speed', '', 'Đo băng thông định kỳ'); $done[] = "bw_run:$nid"; } catch (\Throwable $e) {}
        }
    }
    if ($changed) setSetting('fl_bw', json_encode($hist));
    return $done;
}
/** Tụt mạnh so với mức thường (trung vị các lần trước): lần này và lần trước đều dưới ngưỡng */
function flBwDrop(array $list, int $dropPct): ?string {
    if (count($list) < 4) return null;
    $prev = array_map(fn($x) => $x[1], array_slice($list, 0, -2)); sort($prev); $base = $prev[intdiv(count($prev), 2)];
    [, $a] = $list[count($list) - 2]; [, $b] = end($list);
    $lim = $base * (100 - $dropPct) / 100;
    return ($a < $lim && $b < $lim) ? sprintf('2 lần đo gần nhất %s và %s Mbps, thường %s Mbps (giảm %d%%)', $a, $b, $base, round(100 - $b / max(0.1, $base) * 100)) : null;
}

/* ======================= 3. Tự sửa node offline qua SSH ======================= */
const FL_HEAL_PROBE = 'echo "##SVC"; u=$(systemctl list-units --type=service --all --no-legend "levals-node*" 2>/dev/null | awk \'{print $1}\' | head -n 8); for x in $u; do echo "$x $(systemctl is-active "$x" 2>/dev/null)"; done; '
    . 'echo "##DISK"; df -P / 2>/dev/null | tail -n 1 | awk \'{print $5}\'; echo "##MEM"; free -m 2>/dev/null | awk \'NR==2{print $2" "$7}\'; '
    . 'echo "##LOG"; journalctl -u "levals-node*" -n 15 --no-pager -o cat 2>/dev/null | tail -n 15';
/** Đọc kết quả lệnh khảo sát */
function flHealParse(string $out): array {
    $sec = []; $cur = null;
    foreach (preg_split('/\r?\n/', $out) as $l) { if (preg_match('/^##(SVC|DISK|MEM|LOG)$/D', trim($l), $m)) { $cur = $m[1]; $sec[$cur] = []; continue; } if ($cur !== null && trim($l) !== '') $sec[$cur][] = rtrim($l); }
    $svc = []; foreach ($sec['SVC'] ?? [] as $l) if (preg_match('/^(\S+\.service)\s+(\S+)/', $l, $m)) $svc[$m[1]] = $m[2];
    $disk = (int)rtrim((string)($sec['DISK'][0] ?? '0'), '%');
    [$memTotal, $memFree] = array_map('intval', array_pad(explode(' ', (string)($sec['MEM'][0] ?? '')), 2, 0));
    return ['svc' => $svc, 'disk' => $disk, 'mem_total' => $memTotal, 'mem_avail' => $memFree, 'log' => array_slice($sec['LOG'] ?? [], -15)];
}
/** Quyết định việc cần làm (không phá dữ liệu): dọn nhật ký khi đầy đĩa, khởi động lại dịch vụ chết, cài lại khi mất dịch vụ (nếu cho phép) */
function flHealPlan(array $p, bool $reinstall): array {
    $cmds = []; $why = [];
    if ($p['disk'] >= 95) { $cmds[] = 'journalctl --vacuum-size=200M >/dev/null 2>&1; (apt-get clean || yum clean all || true) >/dev/null 2>&1; rm -rf /tmp/levals-ota-* 2>/dev/null; df -P / | tail -n 1 | awk \'{print $5}\''; $why[] = "đĩa đầy {$p['disk']}% → dọn nhật ký / gói tạm"; }
    $dead = array_keys(array_filter($p['svc'], fn($s) => $s !== 'active'));
    if (!$p['svc']) { if ($reinstall) { $cmds[] = '__reinstall__'; $why[] = 'không thấy dịch vụ levals-node → cài lại'; } else $why[] = 'không thấy dịch vụ levals-node (bật "cho phép cài lại" để panel tự cài)'; }
    elseif ($dead) { foreach ($dead as $u) $cmds[] = 'systemctl restart ' . escapeshellarg($u) . ' 2>&1; sleep 3; systemctl is-active ' . escapeshellarg($u); $why[] = 'dịch vụ ' . implode(', ', $dead) . ' không chạy → khởi động lại'; }
    elseif ($p['mem_total'] > 0 && $p['mem_avail'] < 40) $why[] = "RAM gần hết ({$p['mem_avail']} MB trống) — cân nhắc nâng VPS";
    else { $cmds[] = 'for x in $(systemctl list-units --type=service --no-legend "levals-node*" | awk \'{print $1}\'); do systemctl restart "$x"; done; sleep 3; systemctl is-active "levals-node*" 2>/dev/null | head -n 3'; $why[] = 'dịch vụ đang chạy nhưng không gọi được panel → khởi động lại'; }
    return ['cmds' => $cmds, 'why' => $why];
}
function flHealTick(): array {
    $c = flCfg(); if (!$c['heal_on']) return [];
    $now = flNow(); $done = [];
    foreach (flRoots() as $n) {
        $nid = (int)$n['id']; if (!empty($n['disabled']) || empty($n['machine_id']) || empty($n['last_check_at'])) continue;
        if (!empty($n['maint_until']) && strtotime($n['maint_until'] . ' UTC') > $now) continue;
        if ($now - strtotime($n['last_check_at'] . ' UTC') < 60 * $c['heal_after_min']) continue;
        $tries = (int)cache()->get("fl_heal_n:$nid");
        if ($tries >= 3 || !cache()->add("fl_heal:$nid", 1, 1800)) continue;   // tối đa 3 lần / 24 giờ, cách nhau 30 phút
        cache()->put("fl_heal_n:$nid", $tries + 1, 86400);
        $done[] = "heal:$nid"; flHealNode($n, $c['heal_reinstall'], $tries + 1);
        break;   // mỗi phút xử lý 1 node
    }
    return $done;
}
function flHealNode(array $n, bool $reinstall, int $try): array {
    $nid = (int)$n['id']; $creds = function_exists('pxMachineSshCreds') ? pxMachineSshCreds((int)$n['machine_id']) : null;
    $report = function (string $level, string $msg, array $extra = []) use ($n, $nid, $try): array {
        opsEvent($nid, 'heal', $level, $msg);
        if (function_exists('ptAdminTg')) ptAdminTg("🛠 Tự sửa node {$n['name']} (lần $try/3): $msg");
        $log = json_decode((string)setting('fl_heal_log', ''), true) ?: []; array_unshift($log, ['at' => gmdate('c', flNow()), 'node' => $n['name'], 'node_id' => $nid, 'level' => $level, 'msg' => $msg] + $extra);
        setSetting('fl_heal_log', json_encode(array_slice($log, 0, 40), JSON_UNESCAPED_UNICODE));
        return ['level' => $level, 'msg' => $msg] + $extra;
    };
    if (!$creds) return $report('warn', 'node offline nhưng máy chủ chưa lưu SSH — không tự sửa được');
    try { $ssh = \App\WebSocket\SshBridge::connectAndLogin($creds, 10); $ssh->setTimeout(40); }
    catch (\Throwable $e) { return $report('error', 'không SSH vào được VPS (' . mb_substr($e->getMessage(), 0, 100) . ') — VPS có thể đã tắt, hết hạn hoặc mất mạng'); }
    try {
        $p = flHealParse((string)$ssh->exec(FL_HEAL_PROBE)); $plan = flHealPlan($p, $reinstall); $outs = [];
        foreach ($plan['cmds'] as $cmd) {
            if ($cmd === '__reinstall__') {
                $tok = (string)($n['node_token'] ?? '') ?: pxToken();
                $cmd = 'bash <(curl -fsSL ' . escapeshellarg(auInstallUrl()) . ') --api-host ' . escapeshellarg(rtrim(pxPanelUrl(), '/')) . ' --api-key ' . escapeshellarg($tok) . ' --node-id ' . $nid . ' 2>&1 | tail -n 5';
                $ssh->setTimeout(240);
            }
            $outs[] = mb_substr(trim((string)$ssh->exec($cmd)), 0, 300);
        }
        $ssh->disconnect();
        $msg = $plan['why'] ? implode('; ', $plan['why']) : 'không thấy nguyên nhân rõ';
        return $report($plan['cmds'] ? 'info' : 'warn', $msg . ($outs ? ' · kết quả: ' . mb_substr(implode(' | ', $outs), 0, 300) : ''), ['disk' => $p['disk'], 'svc' => $p['svc'], 'log' => $p['log']]);
    } catch (\Throwable $e) { return $report('error', 'SSH lỗi giữa chừng: ' . mb_substr($e->getMessage(), 0, 150)); }
}

/* ======================= 4. Tự né khi nhà mạng chặn ======================= */
/** Node đang bị nhà mạng chặn: {carrier: {node_id: hết hạn}} — đặt bởi nxCarrierAlerts, hết hạn sau 3 giờ nếu không còn dấu hiệu */
function flCarrierBlocked(?string $car): array {
    if (!$car || setting('nx_evade', '1') !== '1') return [];
    $b = cache()->get('nx_blk'); $now = flNow(); $o = [];
    foreach ((array)(($b[$car] ?? [])) as $nid => $until) if ($until > $now) $o[(int)$nid] = true;
    return $o;
}
/** Node khách cùng nhà mạng đang vào được (giờ hiện tại) — để đẩy lên đầu khi node quen bị chặn */
function flCarrierGood(?string $car): array {
    if (!$car) return [];
    $h = cache()->get('nx_cs:' . gmdate('YmdH', flNow())) ?: cache()->get('nx_cs:' . gmdate('YmdH', flNow() - 3600)) ?: [];
    return array_filter(array_diff_key((array)($h[$car] ?? []), ['_' => 1]), fn($v) => $v >= 3);
}

/* ======================= 5. AI ======================= */
function flAiOn(): bool { return function_exists('ptAiOn') && ptAiOn(); }
function flJsonBlock(string $t): ?array { if (preg_match('/```json\s*(\{.*?\}|\[.*?\])\s*```/s', $t, $m) || preg_match('/(\{.*\})/s', $t, $m)) { $j = json_decode($m[1], true); return is_array($j) ? $j : null; } return null; }

/** 5a. Viết luật bằng lời → bản nháp luật kiểm duyệt + định tuyến (chưa áp) */
function flAiRules(string $text): array {
    if (!flAiOn()) fail('Cấu hình Trợ lý AI trước.');
    $text = trim(mb_substr($text, 0, 1500)); if (mb_strlen($text) < 4) fail('Mô tả luật bạn muốn.');
    $outs = []; foreach (db()->query('SELECT tag FROM px_outbounds')->fetchAll(PDO::FETCH_COLUMN) as $t) $outs[] = (string)$t;
    $sys = "Bạn chuyển yêu cầu tiếng Việt của chủ dịch vụ VPN thành luật cho panel Levals. Chỉ trả về MỘT khối ```json```, không giải thích ngoài khối.\n"
        . "Định dạng: {\"audit\":[{\"name\":\"…\",\"kind\":\"domain|keyword|regex|ip|protocol\",\"pattern\":\"…\",\"action\":\"block|log\"}],\n"
        . " \"routes\":[{\"remarks\":\"…\",\"match\":[\"…\"],\"action\":\"block|direct|proxy\",\"action_value\":\"<tag outbound khi action=proxy>\"}],\n"
        . " \"notes\":\"1-3 câu: luật nào làm gì, cần bật nhận diện lưu lượng (sniffing) hay không, rủi ro chặn nhầm\"}\n"
        . "Luật kiểm duyệt (audit) = chặn / ghi nhật ký truy cập của khách. kind domain: tên miền gốc (khớp cả tên miền con), keyword: chuỗi con trong tên miền, regex: biểu thức kiểu Rust (KHÔNG dùng (?= (?! (?<= \\\\1),\n"
        . " ip: IP hoặc CIDR, protocol: bittorrent|tls|http|quic.\n"
        . "Luật định tuyến (routes) = đưa lưu lượng qua đường ra khác. match mỗi phần tử một mục: tên miền (vd youtube.com), geosite:netflix, geosite:category-ads-all, regexp:…, keyword:…, IP/CIDR, geoip:cn.\n"
        . "Outbound có sẵn: " . ($outs ? implode(', ', $outs) : '(chưa có — đừng tạo luật proxy)') . ". Chỉ dùng đúng các tag này cho action=proxy.\n"
        . "Ưu tiên ít luật, dùng geosite khi có danh mục phù hợp. Không bịa tag outbound.";
    try { $ans = ptAiChat($sys, [['role' => 'user', 'content' => $text]], 1400); } catch (\Throwable $e) { fail('AI không phản hồi — kiểm tra cấu hình Trợ lý AI.', 424); }
    $j = flJsonBlock($ans) ?? fail('AI trả lời không đúng định dạng — thử diễn đạt lại.', 424);
    $audit = []; foreach (array_slice((array)($j['audit'] ?? []), 0, 20) as $a) if (is_array($a) && in_array($a['kind'] ?? '', ['domain', 'keyword', 'regex', 'ip', 'protocol'], true) && trim((string)($a['pattern'] ?? '')) !== '')
        $audit[] = ['name' => mb_substr((string)($a['name'] ?? $a['pattern']), 0, 80), 'kind' => $a['kind'], 'pattern' => mb_substr(trim((string)$a['pattern']), 0, 500), 'action' => ($a['action'] ?? '') === 'log' ? 'log' : 'block'];
    $routes = []; foreach (array_slice((array)($j['routes'] ?? []), 0, 20) as $r) if (is_array($r) && in_array($r['action'] ?? '', ['block', 'direct', 'proxy'], true) && ($m = array_values(array_filter(array_map(fn($x) => trim((string)$x), (array)($r['match'] ?? [])))))) {
        $av = (string)($r['action_value'] ?? ''); if ($r['action'] === 'proxy' && !in_array($av, $outs, true)) continue;
        $routes[] = ['remarks' => mb_substr((string)($r['remarks'] ?? 'Luật AI'), 0, 80), 'match' => array_slice($m, 0, 100), 'action' => $r['action'], 'action_value' => $r['action'] === 'proxy' ? $av : ''];
    }
    return ['audit' => $audit, 'routes' => $routes, 'notes' => mb_substr((string)($j['notes'] ?? ''), 0, 600)];
}
/** Gọi một route quản trị có sẵn với dữ liệu cho trước (dùng lại toàn bộ kiểm tra hợp lệ) — trả lỗi hoặc null */
function flInvoke(callable $route, string $action, array $input): ?string {
    $rq = &rq(); $old = $rq['input'] ?? null; $rq['input'] = $input;
    try { $route($action); return 'route không trả kết quả'; }
    catch (\App\Core\ApiResponse $e) { $code = $e->response->getStatusCode(); $j = json_decode((string)$e->response->getContent(), true); return $code < 400 ? null : (string)($j['error'] ?? "HTTP $code"); }
    finally { if ($old === null) unset($rq['input']); else $rq['input'] = $old; }
}
function flAiRulesApply(array $in): array {
    $res = [];
    foreach (array_slice((array)($in['audit'] ?? []), 0, 20) as $a) $res[] = ['type' => 'audit', 'name' => (string)($a['name'] ?? ''), 'error' => flInvoke('secAdminRoute', 'admin_sec_audit_rule_save', (array)$a + ['enabled' => 1])];
    foreach (array_slice((array)($in['routes'] ?? []), 0, 20) as $r) $res[] = ['type' => 'route', 'name' => (string)($r['remarks'] ?? ''), 'error' => flInvoke('proxyRoute', 'admin_px_route_save', (array)$r)];
    if (array_filter($res, fn($x) => $x['error'] === null)) { adminLog('px_audit', 'áp luật do AI soạn: ' . count(array_filter($res, fn($x) => $x['error'] === null)) . ' luật'); }
    return ['results' => $res];
}

/** 5b. Chẩn đoán node theo yêu cầu (dùng NodeMind + AI): nguyên nhân, bằng chứng, hành động */
function flAiDiag(int $nid, string $symptom): array {
    if (!flAiOn()) fail('Cấu hình Trợ lý AI trước.');
    if (!cache()->add("fl_diag:$nid", 1, 60)) fail('Vừa chẩn đoán node này — đợi 1 phút.');
    $bw = flBwHist()[$nid] ?? []; $heal = array_values(array_filter(json_decode((string)setting('fl_heal_log', ''), true) ?: [], fn($x) => (int)$x['node_id'] === $nid));
    $why = 'Quản trị viên yêu cầu chẩn đoán' . ($symptom !== '' ? ' — triệu chứng: ' . mb_substr($symptom, 0, 300) : '') . ($bw ? '. Băng thông các lần đo (Mbps): ' . implode(', ', array_map(fn($x) => $x[1], array_slice($bw, -6))) : '') . ($heal ? '. Lần tự sửa gần nhất: ' . $heal[0]['msg'] : '');
    $r = opsAiTriage($nid, $why); if (!$r) fail('AI không phân tích được node này (node không tồn tại, AI tắt hoặc không có hành động nào được phép).', 424);
    return $r;
}

/** 5c. Giá & khuyến mãi: số liệu bán hàng 90 ngày → AI gợi ý + mã giảm giá đề xuất */
function flPriceData(): array {
    $pdo = db(); $from = gmdate('Y-m-d H:i:s', flNow() - 90 * 86400);
    $plans = []; foreach (ptPlans() as $p) $plans[(int)$p['id']] = ['ten' => $p['name'], 'hien' => (bool)$p['show'], 'gia' => array_filter((array)$p['prices'], fn($v) => $v !== null), 'gb' => $p['transfer_gb'] ?? null, 'thiet_bi' => $p['device_limit'] ?? null];
    $o = $pdo->prepare("SELECT plan_id, kind, COUNT(*) n, SUM(paid) s FROM pt_orders WHERE created_at >= ? GROUP BY plan_id, kind"); $o->execute([$from]);
    foreach ($o->fetchAll() as $r) if (isset($plans[(int)$r['plan_id']])) $plans[(int)$r['plan_id']]['don_90n'][$r['kind']] = ['so_don' => (int)$r['n'], 'doanh_thu' => (int)$r['s']];
    $act = $pdo->query("SELECT a.plan_id, COUNT(*) n FROM pt_accounts a JOIN px_users u ON u.id = a.px_user_id WHERE u.expired_at > '" . gmdate('Y-m-d H:i:s', flNow()) . "' GROUP BY a.plan_id")->fetchAll();
    foreach ($act as $r) if (isset($plans[(int)$r['plan_id']])) $plans[(int)$r['plan_id']]['dang_dung'] = (int)$r['n'];
    $exp = $pdo->prepare("SELECT COUNT(*) FROM px_users WHERE expired_at BETWEEN ? AND ?"); $exp->execute([$from, gmdate('Y-m-d H:i:s', flNow() - 7 * 86400)]); $expired = (int)$exp->fetchColumn();
    $ren = $pdo->prepare("SELECT COUNT(*) FROM pt_orders WHERE kind = 'renew' AND created_at >= ?"); $ren->execute([$from]); $renew = (int)$ren->fetchColumn();
    $mon = $pdo->prepare("SELECT substr(created_at, 1, 7) m, SUM(paid) s, COUNT(*) n FROM pt_orders WHERE created_at >= ? GROUP BY substr(created_at, 1, 7) ORDER BY m"); $mon->execute([gmdate('Y-m-d H:i:s', flNow() - 180 * 86400)]);
    $cp = $pdo->prepare('SELECT code, percent, amount, uses FROM pt_coupons WHERE created_at >= ? ORDER BY uses DESC LIMIT 10'); $cp->execute([$from]);
    $acc = (int)$pdo->query('SELECT COUNT(*) FROM pt_accounts')->fetchColumn(); $paying = (int)$pdo->query("SELECT COUNT(DISTINCT account_id) FROM pt_orders WHERE paid > 0")->fetchColumn();
    return ['tien_te' => function_exists('ptCur') ? ptCur() : '', 'goi' => array_values($plans), 'doanh_thu_theo_thang' => $mon->fetchAll(), 'het_han_90n' => $expired, 'gia_han_90n' => $renew,
        'ti_le_gia_han_uoc_tinh' => $expired ? round($renew / max(1, $expired + $renew) * 100) . '%' : null, 'tai_khoan' => $acc, 'da_tung_tra_tien' => $paying, 'ma_giam_gia_90n' => $cp->fetchAll()];
}
function flAiPricing(): array {
    if (!flAiOn()) fail('Cấu hình Trợ lý AI trước.');
    if (!cache()->add('fl_price', 1, 120)) fail('Vừa phân tích — đợi 2 phút.');
    $data = flPriceData();
    $sys = "Bạn là chuyên gia định giá cho dịch vụ VPN nhỏ tại Việt Nam. Chỉ dựa trên DỮ LIỆU JSON (tiền là đơn vị nhỏ nhất của tiền tệ panel; 'kind' new=mua mới, renew=gia hạn, change=đổi gói). Không bịa số.\n"
        . "Viết tiếng Việt, văn bản thuần, tối đa 14 dòng: 1) Nhận xét nhanh (gói nào bán chạy, tỉ lệ gia hạn, khách chưa từng trả tiền), 2) Gợi ý giá (giữ / tăng / giảm từng gói, chu kỳ dài giảm bao nhiêu %), 3) Khuyến mãi nên chạy và thời điểm.\n"
        . "Cuối cùng thêm MỘT khối ```json {\"coupons\":[{\"code\":\"CHUHOA8KYTU\",\"percent\":10,\"days\":7,\"max_uses\":100,\"muc_tieu\":\"khach_moi|gia_han|quay_lai\",\"ly_do\":\"…\"}]}``` (tối đa 3 mã, percent 5-50).";
    try { $ans = ptAiChat($sys, [['role' => 'user', 'content' => mb_substr(json_encode($data, JSON_UNESCAPED_UNICODE), 0, 30000)]], 1300); } catch (\Throwable $e) { fail('AI không phản hồi — kiểm tra cấu hình Trợ lý AI.', 424); }
    $coupons = [];
    if (preg_match('/```json\s*(\{.*?\})\s*```/s', $ans, $m)) {
        $ans = trim(str_replace($m[0], '', $ans));
        foreach (array_slice((array)(json_decode($m[1], true)['coupons'] ?? []), 0, 3) as $c) {
            $code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)($c['code'] ?? ''))); if (strlen($code) < 4) continue;
            $coupons[] = ['code' => substr($code, 0, 20), 'percent' => max(5, min(50, (int)($c['percent'] ?? 10))), 'days' => max(1, min(60, (int)($c['days'] ?? 7))), 'max_uses' => max(1, min(10000, (int)($c['max_uses'] ?? 100))),
                'target' => in_array($c['muc_tieu'] ?? '', ['khach_moi', 'gia_han', 'quay_lai'], true) ? $c['muc_tieu'] : 'khach_moi', 'why' => mb_substr((string)($c['ly_do'] ?? ''), 0, 200)];
        }
    }
    $r = ['text' => $ans, 'coupons' => $coupons, 'at' => gmdate('c', flNow())];
    setSetting('fl_price_last', json_encode($r, JSON_UNESCAPED_UNICODE));
    return $r + ['data' => $data];
}
function flCouponCreate(array $c, string $by): array {
    $code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string)($c['code'] ?? ''))); if (strlen($code) < 4 || strlen($code) > 20) fail('Mã giảm giá 4-20 ký tự chữ / số.');
    $x = db()->prepare('SELECT COUNT(*) FROM pt_coupons WHERE code = ?'); $x->execute([$code]); if ($x->fetchColumn()) fail("Mã $code đã có.");
    $pct = max(1, min(90, (int)($c['percent'] ?? 10))); $days = max(1, min(365, (int)($c['days'] ?? 7))); $max = max(1, min(100000, (int)($c['max_uses'] ?? 100)));
    db()->prepare('INSERT INTO pt_coupons (code, name, percent, amount, max_uses, per_user, starts_at, ends_at, uses, show_coupon, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$code, mb_substr('AI gợi ý: ' . ($c['why'] ?? ''), 0, 80), $pct, 0, $max, 1, lnow(), gmdate('Y-m-d H:i:s', flNow() + $days * 86400), 0, 0, lnow(), lnow()]);
    adminLog('pt_coupon', "tạo mã $code (-$pct%, $days ngày) theo gợi ý AI · $by");
    return ['ok' => true, 'code' => $code];
}

/** 5d. Nhận diện kiểu chặn theo nhà mạng: suy luận từ node mất / còn khách (luật cố định) + AI giải thích & đề xuất */
function flBlockFindings(): array {
    $now = flNow(); $cur = cache()->get('nx_cs:' . gmdate('YmdH', $now)) ?: cache()->get('nx_cs:' . gmdate('YmdH', $now - 3600)) ?: [];
    $base = []; $days = 0;
    for ($d = 1; $d <= 7; $d++) { $h = cache()->get('nx_cs:' . gmdate('YmdH', $now - $d * 86400)); if (!is_array($h)) continue; $days++; foreach ($h as $c => $m) foreach ($m as $n => $v) $base[$c][$n] = ($base[$c][$n] ?? 0) + $v; }
    if (!$days) return ['days' => 0, 'carriers' => []];
    $info = [];
    foreach (flRoots() as $n) {
        $ps = is_array($n['protocol_settings'] ?? null) ? $n['protocol_settings'] : (json_decode((string)($n['protocol_settings'] ?? ''), true) ?: []);
        $tls = (int)($ps['tls'] ?? ($n['type'] === 'trojan' ? 1 : 0));
        $info[(int)$n['id']] = ['name' => $n['name'], 'ip' => (string)($n['node_ip4'] ?? '') ?: (string)$n['host'], 'port' => (int)($n['server_port'] ?? $n['port'] ?? 0), 'type' => (string)$n['type'],
            'net' => (string)($ps['network'] ?? 'tcp'), 'sec' => $tls === 2 ? 'reality' : ($tls ? 'tls' : 'none'), 'sni' => strtolower((string)($ps['reality_settings']['server_name'] ?? $ps['tls_settings']['server_name'] ?? ''))];
    }
    $out = [];
    foreach ($base as $car => $m) {
        if ($car === 'other') continue;
        $lost = []; $kept = [];
        foreach ($m as $nid => $v) { if ($nid === '_' || !isset($info[(int)$nid])) continue; $b = $v / $days; if ($b < 3) continue; $c = (int)($cur[$car][$nid] ?? 0); if ($c <= $b * 0.2) $lost[] = (int)$nid; else $kept[] = (int)$nid; }
        if (!$lost) continue;
        $f = []; $L = fn($k) => array_count_values(array_map(fn($i) => $info[$i][$k], $lost)); $K = fn($k) => array_count_values(array_map(fn($i) => $info[$i][$k], $kept));
        foreach ($L('ip') as $ip => $c) if (!isset($K('ip')[$ip])) $f[] = ['kind' => 'ip', 'detail' => "mọi node trên IP $ip đều mất khách", 'nodes' => array_values(array_filter($lost, fn($i) => $info[$i]['ip'] === $ip))];
        foreach ($lost as $i) foreach ($kept as $k) if ($info[$i]['ip'] === $info[$k]['ip'] && $info[$i]['port'] !== $info[$k]['port']) { $f[] = ['kind' => 'port', 'detail' => "cùng IP {$info[$i]['ip']}: cổng {$info[$i]['port']} mất khách, cổng {$info[$k]['port']} vẫn vào được", 'nodes' => [$i]]; break; }
        foreach ($L('sni') as $sni => $c) if ($sni !== '' && $c >= 1 && !isset($K('sni')[$sni]) && count(array_unique(array_map(fn($i) => $info[$i]['ip'], array_filter($lost, fn($i) => $info[$i]['sni'] === $sni))) ) >= 2) $f[] = ['kind' => 'sni', 'detail' => "SNI $sni mất khách trên nhiều IP khác nhau, SNI khác vẫn chạy", 'nodes' => array_values(array_filter($lost, fn($i) => $info[$i]['sni'] === $sni))];
        $sig = fn($i) => $info[$i]['type'] . '+' . $info[$i]['net'] . '+' . $info[$i]['sec'];
        $ls = array_count_values(array_map($sig, $lost)); $ks = array_count_values(array_map($sig, $kept));
        foreach ($ls as $s => $c) if (!isset($ks[$s]) && count(array_unique(array_map(fn($i) => $info[$i]['ip'], array_filter($lost, fn($i) => $sig($i) === $s)))) >= 2) $f[] = ['kind' => 'protocol', 'detail' => "giao thức $s mất khách trên nhiều IP, giao thức khác vẫn vào được — dấu hiệu chặn theo giao thức (DPI)", 'nodes' => array_values(array_filter($lost, fn($i) => $sig($i) === $s))];
        if (!$f) $f[] = ['kind' => 'unknown', 'detail' => 'mất khách trên ' . count($lost) . ' node nhưng chưa thấy mẫu rõ (IP / cổng / SNI / giao thức)', 'nodes' => $lost];
        $out[] = ['carrier' => $car, 'name' => function_exists('nxCarrierName') ? nxCarrierName($car) : $car, 'lost' => array_map(fn($i) => $info[$i] + ['id' => $i], $lost), 'kept' => count($kept), 'findings' => $f];
    }
    return ['days' => $days, 'carriers' => $out];
}
function flAiBlock(bool $auto = false): array {
    $f = flBlockFindings();
    $r = ['findings' => $f, 'ai' => null, 'at' => gmdate('c', flNow())];
    if ($f['carriers'] && flAiOn() && ($auto ? cache()->add('fl_block_ai', 1, 6 * 3600) : cache()->add('fl_block_ai_manual', 1, 60))) {
        $sys = "Bạn là chuyên gia chống kiểm duyệt mạng tại Việt Nam. Dựa trên DỮ LIỆU JSON (nhà mạng mất khách trên node nào, kèm IP / cổng / giao thức / SNI, và suy luận sẵn theo luật), viết tiếng Việt văn bản thuần tối đa 10 dòng:\n"
            . "nhà mạng nào đang chặn, kiểu chặn khả dĩ nhất (IP, cổng, SNI, giao thức/DPI) và mức chắc chắn, rồi 2-4 việc cụ thể nên làm trên panel Levals (đổi cổng bằng Tự né chặn, đổi SNI REALITY, thêm node giao thức khác như Hysteria2 / VLESS WS qua CDN, đổi IP VPS). Không bịa số.";
        try { $r['ai'] = trim(ptAiChat($sys, [['role' => 'user', 'content' => mb_substr(json_encode($f, JSON_UNESCAPED_UNICODE), 0, 20000)]], 800)); } catch (\Throwable $e) { $r['ai'] = null; }
        if ($auto && $r['ai'] && function_exists('ptAdminTg')) ptAdminTg("🧱 Nhận diện kiểu chặn\n" . mb_substr($r['ai'], 0, 1500));
    }
    setSetting('fl_block_last', json_encode($r, JSON_UNESCAPED_UNICODE));
    return $r;
}

/* ======================= Tick + route ======================= */
function flTick(): array {
    $done = [];
    foreach (['flRollTick', 'flBwTick', 'flHealTick'] as $f) { try { $done = array_merge($done, $f()); } catch (\Throwable $e) { if ($e instanceof \App\Core\ApiResponse) continue; error_log("[vpn] $f " . $e->getMessage()); } }
    return $done;
}
function flOut(): array {
    $c = flCfg(); $bw = flBwHist(); $names = []; foreach (flRoots() as $n) $names[(int)$n['id']] = $n['name'];
    $bwOut = []; foreach ($bw as $nid => $l) if (isset($names[(int)$nid])) { $v = array_map(fn($x) => $x[1], $l); $s = $v; sort($s); $bwOut[] = ['id' => (int)$nid, 'name' => $names[(int)$nid], 'last' => end($v), 'median' => $s[intdiv(count($s), 2)], 'series' => array_slice($v, -14), 'at' => gmdate('c', (int)end($l)[0])]; }
    $ssh = 0; foreach (flRoots() as $n) if (!empty($n['machine_id'])) $ssh++;
    return ['cfg' => $c, 'roll' => flRoll(), 'latest' => function_exists('pxNodeLatestVersion') ? pxNodeLatestVersion(false) : null, 'bw' => $bwOut,
        'heal_log' => json_decode((string)setting('fl_heal_log', ''), true) ?: [], 'ssh_nodes' => $ssh, 'nodes' => array_map(fn($k, $v) => ['id' => $k, 'name' => $v], array_keys($names), $names),
        'ai' => flAiOn(), 'price_last' => json_decode((string)setting('fl_price_last', ''), true) ?: null, 'block_last' => json_decode((string)setting('fl_block_last', ''), true) ?: null, 'nx_evade' => setting('nx_evade', '1') === '1'];
}
function flOpsRoute(string $action, array $me): void {
    $owner = !function_exists('vpnOwner') || vpnOwner(); $by = (string)($me['email'] ?? 'admin');
    switch ($action) {
    case 'admin_ops_fleet':
        session_write_close_compat(); out(flOut());
    case 'admin_ops_fleet_save':
        requirePost(); $in = input();
        $cur = flCfg(); if (!$owner && ((!empty($in['heal_on']) && !$cur['heal_on']) || (!empty($in['heal_reinstall']) && !$cur['heal_reinstall']))) fail('Chỉ chủ trang bật được tự sửa qua SSH.', 403);
        flCfgSave($in); if (array_key_exists('nx_evade', $in)) setSetting('nx_evade', empty($in['nx_evade']) ? '0' : '1');
        adminLog('ops', 'đổi cấu hình tự động cho node'); out(flOut());
    case 'admin_ops_roll':
        requirePost(); if (!$owner) fail('Chỉ chủ trang chạy được cập nhật cuốn chiếu.', 403); $in = input(); $op = (string)($in['op'] ?? '');
        if ($op === 'start') flRollStart((int)($in['canary'] ?? 0), $by);
        elseif (in_array($op, ['pause', 'resume', 'stop'], true)) {
            $r = flRoll() ?? fail('Chưa có đợt cập nhật nào.', 404);
            $r['status'] = ['pause' => 'paused', 'resume' => 'running', 'stop' => 'stopped'][$op]; if ($op === 'resume' && $r['phase'] === 'watch') $r['phase_at'] = gmdate('c', flNow());
            flRollLog($r, ['pause' => 'tạm dừng', 'resume' => 'chạy tiếp', 'stop' => 'dừng hẳn'][$op] . " · $by"); flRollSave($r);
        } else fail('Thao tác không hợp lệ.');
        out(flOut());
    case 'admin_ops_heal_run':
        requirePost(); if (!$owner) fail('Chỉ chủ trang chạy được tự sửa qua SSH.', 403); @set_time_limit(300);
        $n = null; foreach (flRoots() as $x) if ((int)$x['id'] === int_in('id')) $n = $x; if (!$n) fail('Không có node này.', 404);
        out(flHealNode($n, flCfg()['heal_reinstall'], 0));
    case 'admin_ops_node_diag':
        requirePost(); @set_time_limit(120); out(flAiDiag(int_in('id'), (string)(input()['symptom'] ?? '')));
    case 'admin_ops_ai_rules':
        requirePost(); @set_time_limit(120); out(flAiRules((string)(input()['text'] ?? '')));
    case 'admin_ops_ai_rules_apply':
        requirePost(); if (!$owner) fail('Chỉ chủ trang áp được luật.', 403); out(flAiRulesApply(input()));
    case 'admin_ops_ai_pricing':
        requirePost(); @set_time_limit(120); out(flAiPricing());
    case 'admin_ops_ai_coupon':
        requirePost(); if (!$owner) fail('Chỉ chủ trang tạo được mã giảm giá.', 403); out(flCouponCreate(input(), $by));
    case 'admin_ops_ai_block':
        requirePost(); @set_time_limit(120); out(flAiBlock(false));
    }
}
