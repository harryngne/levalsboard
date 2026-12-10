<?php
/*
 * Levals VPN · MỘT tiến trình cho Supervisor: chạy Octane (FrankenPHP) + vòng việc định kỳ vpn:tick
 * + Horizon (hàng đợi Redis, như Xboard) khi .env có QUEUE_CONNECTION=redis — không cần thêm chương trình Supervisor nào.
 *
 *   Supervisor → Add daemon:  /www/wwwroot/levals-vpn/bin/frankenphp php-cli /www/wwwroot/levals-vpn/server/vpn.php
 *   Run dir: /www/wwwroot/levals-vpn/server · Run user: www · bật "stopasgroup" + "killasgroup" nếu có
 *
 * Cổng nội bộ: VPN_PORT trong .env (mặc định 8110) — nginx proxy_pass http://127.0.0.1:8110
 * Dùng lệnh octane:frankenphp (không phải octane:start) với đường dẫn tuyệt đối, để script của Sweetgram
 * (pkill -f 'artisan octane:start') không bao giờ giết nhầm Octane của VPN và ngược lại.
 */
declare(strict_types=1);

$SERVER = __DIR__;
$DIR = dirname($SERVER);
chdir($SERVER);
putenv('HOME=' . $SERVER . '/storage');
$F = is_executable("$DIR/bin/frankenphp") ? "$DIR/bin/frankenphp" : (PHP_BINARY ?: 'php');
$php = str_contains(basename($F), 'frankenphp') ? [$F, 'php-cli'] : [$F];
$logs = "$SERVER/storage/logs"; @mkdir($logs, 0775, true);

// đọc .env (chỉ những dòng KEY=value đơn giản)
$ENV = [];
foreach (@file("$SERVER/.env", FILE_IGNORE_NEW_LINES) ?: [] as $l) if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*)$/', $l, $m)) $ENV[$m[1]] = trim($m[2], " \t\"'");
$say = function (string $msg) { fwrite(STDOUT, '[' . date('H:i:s') . "] $msg\n"); };

$port = (int)($ENV['VPN_PORT'] ?? 8110) ?: 8110;
$art = "$SERVER/artisan";
// dọn tiến trình sót của CHÍNH bản cài này (theo đường dẫn tuyệt đối + kiểm tra cwd cho WorkerMan để không ảnh hưởng site khác cùng máy)
foreach (["$art octane:frankenphp", "$art vpn:tick", "$art horizon", "$art queue:work", "$art vpn:ws", "$art ws-server"] as $p) {
    @exec('pkill -f ' . escapeshellarg($p) . ' 2>/dev/null');
}
foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $cf) {
    $pid = (int)basename(dirname($cf));
    if ($pid <= 1 || $pid === getmypid()) continue;
    $cmd = (string)@file_get_contents($cf);
    if ($cmd !== '' && (str_contains($cmd, 'WorkerMan') || str_contains($cmd, 'levals-vpn-ws'))) {
        $cwd = (string)@readlink("/proc/$pid/cwd");
        if ($cwd === $SERVER || str_contains($cmd, $SERVER)) {
            if (function_exists('posix_kill')) @posix_kill($pid, 15);
            else @exec("kill -TERM $pid 2>/dev/null");
        }
    }
}
@exec("command -v fuser >/dev/null && fuser -k $port/tcp 2>/dev/null");
usleep(800000);
@unlink("$SERVER/storage/logs/octane-server-state.json");

$workers = (int)($ENV['VPN_WORKERS'] ?? 4) ?: 4;
// VPN_HTTP: octane (FrankenPHP, mặc định) | fpm (nginx + php-fpm quản lý tầng HTTP bên ngoài — Octane là tuỳ chọn như Xboard).
// Ở chế độ fpm, vpn.php chỉ giám sát các tiến trình nền (WebSocket, lịch biểu, hàng đợi); web do nginx+php-fpm phục vụ public/.
$httpMode = strtolower($ENV['VPN_HTTP'] ?? 'octane');
$tickUrl = $httpMode === 'fpm' ? ($ENV['VPN_TICK_URL'] ?? "http://127.0.0.1:$port") : "http://127.0.0.1:$port";
$jobs = [];
if ($httpMode !== 'fpm') {
    $jobs['octane'] = ['cmd' => [...$php, $art, 'octane:frankenphp', "--caddyfile=$SERVER/Caddyfile", '--host=127.0.0.1', "--port=$port", "--workers=$workers", '--max-requests=1000', '--admin-port=' . ((int)($ENV['VPN_ADMIN_PORT'] ?? 2029) ?: 2029)], 'main' => true];
}
// vpn:tick tự chạy vpnTick() trực tiếp trong CLI nếu không gọi được HTTP server → chạy được cả khi không có Octane
$jobs['tick'] = ['cmd' => [...$php, $art, 'vpn:tick', "--url=$tickUrl", '--parent=' . getmypid()], 'delay' => 3];
// 2.0: hàng đợi Redis → chạy Horizon; hàng đợi CSDL (SQLite/MySQL) → chạy queue:work để Laravel Job xử lý nền tự động
// 2.0.6: WebSocket cho Xboard-Node (đồng bộ tức thì) — tắt hẳn bằng VPN_WS=off; bật/tắt cho node trong Cài đặt Proxy
if (strtolower($ENV['VPN_WS'] ?? '') !== 'off') $jobs['ws'] = ['cmd' => [...$php, $art, 'ws-server', 'start', '--port=' . (int)($ENV['VPN_WS_PORT'] ?? 8112)], 'delay' => 3];
$qConn = strtolower($ENV['QUEUE_CONNECTION'] ?? 'database');
if ($qConn === 'redis') $jobs['horizon'] = ['cmd' => [...$php, $art, 'horizon'], 'delay' => 4, 'wait' => 10];
elseif ($qConn === 'database' && strtolower($ENV['VPN_QUEUE_WORKER'] ?? '') !== 'off') $jobs['queue'] = ['cmd' => [...$php, $art, 'queue:work', 'database', '--queue=traffic_fetch,stat,user_alive_sync,order_handle,send_email,send_telegram,send_email_mass,node_sync,default', '--sleep=3', '--tries=3', '--max-time=3600'], 'delay' => 4, 'wait' => 8];

$procs = []; $next = [];
$start = function (string $name) use (&$procs, $jobs, $logs, $SERVER, $say) {
    $log = fopen("$logs/$name.log", 'a');
    $p = proc_open($jobs[$name]['cmd'], [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes, $SERVER);
    if (!is_resource($p)) { $say("không khởi động được $name"); return; }
    $procs[$name] = $p;
    $say("▶ $name (pid " . proc_get_status($p)['pid'] . ')');
};
$stopAll = function (int $sig = 15) use (&$procs, $say, $php, $jobs) {
    foreach ($procs as $n => $p) { $st = proc_get_status($p); if ($st['running']) { if (!(function_exists('posix_kill') && @posix_kill($st['pid'], $sig))) proc_terminate($p, $sig); } }
    $t = microtime(true);
    while (microtime(true) - $t < 8) { $alive = false; foreach ($procs as $p) if (proc_get_status($p)['running']) $alive = true; if (!$alive) break; usleep(200000); }
    foreach ($procs as $p) if (proc_get_status($p)['running']) proc_terminate($p, 9);
    $say('■ đã dừng tất cả');
};
$quit = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    foreach ([SIGTERM, SIGINT, SIGHUP] as $s) pcntl_signal($s, function () use (&$quit) { $quit = true; });
}

$say('Levals VPN (' . $httpMode . '): ' . implode(', ', array_keys($jobs)));
foreach ($jobs as $n => $j) {
    if (!empty($j['main'])) $start($n);           // octane: chạy ngay, là tiến trình trụ
    else $next[$n] = time() + ($j['delay'] ?? 2); // còn lại: chạy sau delay (ở chế độ fpm thì mọi job đều vào đây)
}
$lastTrim = 0;
while (!$quit) {
    if (time() - $lastTrim >= 60) {
        $lastTrim = time();
        clearstatcache();
        foreach (glob("$logs/*.log") ?: [] as $lf) {
            if (@filesize($lf) > 20 * 1048576 && ($fh = @fopen($lf, 'c+'))) { @ftruncate($fh, 0); @fclose($fh); }
        }
    }
    foreach ($jobs as $n => $j) {
        if (isset($procs[$n])) {
            $st = proc_get_status($procs[$n]);
            if ($st['running']) continue;
            proc_close($procs[$n]); unset($procs[$n]);
            if (!empty($j['main'])) { $say("✖ $n đã dừng (mã {$st['exitcode']}) — dừng cả nhóm để Supervisor khởi động lại"); $quit = true; break; }
            $say("↻ $n dừng (mã {$st['exitcode']}), chạy lại sau " . ($j['wait'] ?? 5) . 's');
            $next[$n] = time() + ($j['wait'] ?? 5);
        } elseif (isset($next[$n]) && time() >= $next[$n]) {
            unset($next[$n]);
            $start($n);
        }
    }
    usleep(500000);
}
$stopAll();
exit($quit ? 0 : 1);
