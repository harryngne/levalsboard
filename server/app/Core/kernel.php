<?php
/*
 * Levals VPN — lõi API (tách từ Levals 11.53, 2026-11-14).
 * Chỉ gồm: cổng khách hàng (pt_*), quản trị (admin_pt_*, admin_px_*), node Xboard-Node (px_*).
 * Không còn tài khoản Levals: quản trị viên = khách cổng có vai trò "admin"; chủ trang = admin có email trong
 * cài đặt vpn_owners (hoặc admin có id nhỏ nhất khi chưa đặt).
 * Các hàm chung (setting, out, fail, input, clientIp…) nằm trong core.php (trích từ Levals).
 */
declare(strict_types=1);

const SCHEMA_VERSION = 29;   // tăng mỗi khi thêm file trong database/migrations
require_once __DIR__ . '/core.php';

function sessReset(array $data): void { \App\Core\SessionBag::reset($data); }
function sessDestroy(): void { \App\Core\SessionBag::destroy(); }
function &rq(): array { return $GLOBALS['__rq']; }
function insertIgnore(): string { return isMysql() ? 'INSERT IGNORE' : 'INSERT OR IGNORE'; }

/* ---------------- Danh tính ---------------- */
/** Không còn người dùng Levals */
function me(): ?string { return null; }
function isAdmin(?string $u): bool { return false; }
function adminList(): array { return []; }
function nameOf(string $u): string { return $u; }
function requireUser(): string { fail('Bạn cần đăng nhập.', 401); }
/** Quản trị viên = khách cổng vai trò admin (ptAdminActor đặt ADMIN_ACTOR = "khách:email") */
function requireAdmin(): string {
    $a = function_exists('ptAdminActor') ? ptAdminActor() : null;
    if (!$a) {
        $me = function_exists('ptMe') ? ptMe() : null;
        fail($me ? 'Chỉ quản trị viên mới dùng được chức năng này.' : 'Bạn cần đăng nhập quản trị.', $me ? 403 : 401);
    }
    return $a;
}
/** Chủ trang: admin có email trong vpn_owners (JSON / phẩy), chưa đặt thì admin có id nhỏ nhất */
function vpnOwner(?array $a = null): bool {
    try { $a ??= ptMe(); } catch (\Throwable $e) { return false; }
    if (!$a || ($a['role'] ?? 'user') !== 'admin') return false;
    $list = array_filter(array_map(fn($x) => strtolower(trim((string)$x)), preg_split('/[\s,;]+/', (string)setting('vpn_owners', '')) ?: []));
    if ($list) return in_array(strtolower((string)$a['email']), $list, true);
    $first = db()->query("SELECT MIN(id) FROM pt_accounts WHERE role = 'admin' AND status = 'active'")->fetchColumn();
    return (int)$first === (int)$a['id'];
}

/* ---------------- Cài đặt ---------------- */
function setSetting(string $k, string $v): void {
    $plain = str_starts_with($v, 'enc:v1:') ? vpnOpenSecret($v) : $v;
    $dbVal = ($plain !== '' && vpnIsSecretSetting($k)) ? vpnSealSecret($plain) : $plain;
    $pdo = db();
    $u = $pdo->prepare('UPDATE settings SET v = ? WHERE k = ?');
    $u->execute([$dbVal, $k]);
    if ($u->rowCount() === 0 && setting($k) === null) {
        try { $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?)')->execute([$k, $dbVal]); }
        catch (PDOException $e) { $pdo->prepare('UPDATE settings SET v = ? WHERE k = ?')->execute([$dbVal, $k]); }
    }
    cacheSet('set:' . $k, $plain, CACHE_SETTING_TTL);
}
function settingsMany(array $keys): array { $o = []; foreach ($keys as $k) $o[$k] = setting($k); return $o; }

/* ---------------- CSDL ---------------- */
function db(): PDO {
    static $pdo = null, $checkedRq = null;
    global $CFG;
    if ($pdo) {
        if (isMysql() && $checkedRq !== ($GLOBALS['__rqid'] ?? 0)) {
            $checkedRq = $GLOBALS['__rqid'] ?? 0;
            try { $pdo->query('SELECT 1'); } catch (Throwable $e) { $pdo = null; }
        }
        if ($pdo) return $pdo;
    }
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 10];
    if (isMysql()) {
        $m = $CFG['mysql'];
        $dsn = !empty($m['socket']) ? "mysql:unix_socket={$m['socket']};dbname={$m['database']};charset=utf8mb4" : "mysql:host={$m['host']};port={$m['port']};dbname={$m['database']};charset=utf8mb4";
        $pdo = new VpnPDO($dsn, $m['user'], $m['password'], $opts);
        $pdo->exec("SET time_zone = '+00:00'");
    } else {
        $dir = dirname($CFG['sqlite_path']);
        if (!is_dir($dir)) mkdir($dir, 0775, true);
        // SQLite + Octane: đóng con trỏ sau khi lấy 1 dòng, tránh "database is locked" ở lần ghi sau
        $opts[PDO::ATTR_STATEMENT_CLASS] = [VpnStmt::class];
        $pdo = new VpnPDO('sqlite:' . $CFG['sqlite_path'], null, null, $opts);
        $pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL; PRAGMA busy_timeout = 8000;');
    }
    migrate($pdo);
    return $pdo;
}
/** 2.0.1 · PDO của app: nhận biết câu lệnh ghi bảng px_users (thêm / sửa / xoá người dùng proxy) → báo node đồng bộ danh sách
 *  (như UserObserver → NodeUserSyncJob của Xboard). Câu cộng lưu lượng (SET u = u + …) không tính — đã có TrafficFetchJob. */
class VpnPDO extends PDO {
    private static function watch(string $sql): void {
        if (stripos($sql, 'px_users') === false) return;
        if (!preg_match('/^\s*(UPDATE|INSERT\s+(OR\s+\w+\s+)?INTO|DELETE\s+FROM|REPLACE\s+INTO)\s+px_users\b/i', $sql)) return;
        if (preg_match('/^\s*UPDATE\s+px_users\s+SET\s+u\s*=\s*u\s*\+/i', $sql)) return;
        if (function_exists('pxUsersTouched')) pxUsersTouched();
    }
    public function prepare(string $query, array $options = []): PDOStatement|false { self::watch($query); return parent::prepare($query, $options); }
    public function exec(string $statement): int|false { self::watch($statement); return parent::exec($statement); }
}
class VpnStmt extends PDOStatement {
    protected function __construct() {}
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed { $r = parent::fetch($mode, $cursorOrientation, $cursorOffset); $this->closeCursor(); return $r; }
    public function fetchColumn(int $column = 0): mixed { $r = parent::fetchColumn($column); $this->closeCursor(); return $r; }
}
/**
 * Cấu trúc CSDL nằm ở database/migrations (mỗi bảng một file, kiểu Xboard) — chạy bằng `php artisan migrate --force`
 * (autodeploy, install.sh làm sẵn). Ở đây chỉ là lưới an toàn: CSDL mới tinh hoặc vpn_schema cũ hơn SCHEMA_VERSION
 * → tự chạy migrate (khoá file để nhiều worker Octane không chạy cùng lúc). Thêm migration mới thì tăng SCHEMA_VERSION.
 */
function migrate(PDO $pdo): void {
    // 2.2.0: artisan đang khởi động (AppServiceProvider::register gọi setting() → db()) — gọi Artisan lúc này làm mất hết lệnh
    // (kể cả "artisan migrate" của autodeploy). Bỏ qua; lệnh migrate tự chạy migration, yêu cầu web kế tiếp sẽ ghi vpn_schema.
    if (in_array(PHP_SAPI, ['cli', 'phpdbg'], true) && function_exists('app') && !app()->isBooted()) return;
    try {
        $v = $pdo->query("SELECT v FROM settings WHERE k = 'vpn_schema'")->fetchColumn();
        if ((int)$v >= SCHEMA_VERSION) return;
    } catch (PDOException $e) {}
    $lock = @fopen(storage_path('framework/vpn-migrate.lock'), 'c');
    if ($lock) @flock($lock, LOCK_EX);
    try {
        try { $v = $pdo->query("SELECT v FROM settings WHERE k = 'vpn_schema'")->fetchColumn(); if ((int)$v >= SCHEMA_VERSION) return; } catch (PDOException $e) {}
        $code = \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
        if ($code !== 0) {
            error_log('[vpn] migrate warning: ' . \Illuminate\Support\Facades\Artisan::output());
            return;
        }
        $u = $pdo->prepare("UPDATE settings SET v = ? WHERE k = 'vpn_schema'"); $u->execute([(string)SCHEMA_VERSION]);
        if ($u->rowCount() === 0) $pdo->prepare("INSERT INTO settings (k, v) VALUES ('vpn_schema', ?)")->execute([(string)SCHEMA_VERSION]);
    } catch (Throwable $e) {
        error_log('[vpn] migrate error: ' . $e->getMessage());
    } finally { if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); } }
}

/* ---------------- Việc định kỳ (vpn:tick mỗi 5 giây) ---------------- */
function vpnTickToken(): string { return hash_hmac('sha256', 'vpn-tick', (string)config('app.key')); }
function vpnTick(): array {
    $done = [];
    setSetting('tick_at', lnow());
    try {
        $ck = class_exists(\App\Utils\CacheKey::class) ? \App\Utils\CacheKey::get('SCHEDULE_LAST_CHECK_AT') : 'SCHEDULE_LAST_CHECK_AT';
        \Illuminate\Support\Facades\Cache::put($ck, time(), 300);
    } catch (Throwable $e) {}
    if (function_exists('secSuspendSweep') && ($n = secSuspendSweep())) $done[] = 'resume:' . $n;
    if (function_exists('opsTick')) $done = array_merge($done, opsTick());
    if (function_exists('guardBkTick')) $done = array_merge($done, guardBkTick());   // 2.39: sao lưu tự động   // 2.38: số liệu node theo phút, sự cố, tự động hoá   // 2.37: hết thời gian tạm ngưng → tự mở
    $done = array_merge($done, pxOfflineCheck(), pxPulseAlerts(), pxFraudAutoCheck(), pxRealityRotate(), ptOrderExpire());
    try { pxUptimeRecord(); } catch (Throwable $e) { error_log('[vpn] uptime ' . $e->getMessage()); }   // 2.3.0: trang trạng thái
    try { $done = array_merge($done, ptMailQueueTick()); } catch (Throwable $e) { error_log('[vpn] mailq ' . $e->getMessage()); }   // 2.6.0
    try { $done = array_merge($done, pxDdnsTick()); } catch (Throwable $e) { error_log('[vpn] ddns ' . $e->getMessage()); }   // 2.4.0
    $hr = gmdate('YmdH');
    if (setting('tick_hour', '') !== $hr) { setSetting('tick_hour', $hr); $done = array_merge($done, pxTick(), ptTick()); try { $done = array_merge($done, ptCheckinRemind()); } catch (Throwable $e) {} }
    return $done;
}

/* ---------------- Định tuyến thao tác ---------------- */
function vpn_dispatch(string $action): never {
    try {
        if (function_exists('guardTokenAuth')) guardTokenAuth($action);   // 2.39: API token quản trị
        if (str_starts_with($action, 'admin_') && function_exists('guardIpGate')) guardIpGate($action);   // 2.39: IP whitelist
        secPermGate($action);   // 2.37: phân quyền chi tiết cho quản trị viên phụ
        if (str_starts_with($action, 'admin_') && function_exists('guardApprovalGate')) guardApprovalGate($action);   // 2.39: duyệt thao tác nguy hiểm
        if (str_starts_with($action, 'admin_guard_')) guardAdminRoute($action);
        if (str_starts_with($action, 'admin_sec_')) secAdminRoute($action);
        if (str_starts_with($action, 'admin_ops_')) opsAdminRoute($action);   // 2.38: Levals OpsCenter™
        switch ($action) {
        case 'vpn_tick':
            if (!isLoopback((string)($_SERVER['REMOTE_ADDR'] ?? '')) || !empty($_SERVER['HTTP_X_REAL_IP']) || !hash_equals(vpnTickToken(), (string)($_GET['t'] ?? ''))) fail('Không có quyền.', 403);
            session_write_close_compat();
            @set_time_limit(600);
            out(['ok' => true, 'done' => vpnTick()]);
        case 'admin_log':
            requireAdmin(); session_write_close_compat();
            $rows = db()->query('SELECT * FROM admin_log ORDER BY id DESC LIMIT 300')->fetchAll();
            out(['items' => array_map(fn($r) => ['id' => (int)$r['id'], 'user' => (string)($r['actor'] ?: $r['user']), 'action' => $r['action'], 'detail' => $r['detail'], 'ip' => $r['ip'], 'at' => iso($r['at'])], $rows)]);
        case 'admin_info':
            requireAdmin(); session_write_close_compat();
            out(['path' => adminPath(), 'defaultPath' => adminPathDefault(), 'owner' => vpnOwner()]);
        case 'admin_path':
            requirePost(); requireAdmin();
            if (!vpnOwner()) fail('Chỉ chủ trang mới đổi được đường dẫn quản trị.', 403);
            $p = strtolower(trim(lstr('path', 40), '/ '));
            if (!preg_match('/^[a-z0-9][a-z0-9-]{2,39}$/D', $p)) fail('Đường dẫn chỉ gồm chữ thường, số, gạch ngang (3–40 ký tự).');
            if ($p === ptPath() || in_array($p, ['api', 'assets', 's', 'up', 'theme', 'icons', 'fonts', 'clients', 'index.html', 'admin.html', 'portal.html'], true)) fail('Đường dẫn này đã được dùng.');
            setSetting('admin_path', $p); adminLog('admin_path', $p);
            out(['ok' => true, 'path' => $p]);
        default:
            $GLOBALS['PT_ADMIN_SCOPE'] = true;
            // Định tuyến các phân hệ V2 Quản trị (Laravel Jobs / Queue / Horizon, Plugin Core, Giao diện Landing & Cổng khách)
            if (str_starts_with($action, 'admin_sys_')) {
                requireAdmin();
                if (in_array($action, ['admin_sys_job_act', 'admin_sys_ota_start', 'admin_sys_ota_rollback', 'admin_sys_ota_config'], true)) requirePost(); else session_write_close_compat();
                $ctl = app(\App\Http\Controllers\V2\Admin\SystemController::class);
                $req = request();
                $res = match ($action) {
                    'admin_sys_status' => $ctl->status($req),
                    'admin_sys_queue_stats' => $ctl->queueStats($req),
                    'admin_sys_workload' => $ctl->workload($req),
                    'admin_sys_supervisors' => $ctl->supervisors($req),
                    'admin_sys_jobs' => $ctl->jobs($req),
                    'admin_sys_job_act' => $ctl->action($req),
                    'admin_sys_ota_info' => $ctl->otaInfo($req),
                    'admin_sys_ota_status' => $ctl->otaStatus($req),
                    'admin_sys_ota_start' => $ctl->otaStart($req),
                    'admin_sys_ota_rollback' => $ctl->otaRollback($req),
                    'admin_sys_ota_config' => $ctl->otaConfig($req),
                    default => null,
                };
                if ($res) throw new \App\Core\ApiResponse($res);
            }
            if ($action === 'admin_plugins' || str_starts_with($action, 'admin_plugin_')) {
                requireAdmin();
                if (!in_array($action, ['admin_plugins', 'admin_plugin_config_get'], true)) requirePost(); else session_write_close_compat();
                $ctl = app(\App\Http\Controllers\V2\Admin\PluginController::class);
                $req = request();
                $res = match ($action) {
                    'admin_plugins' => $ctl->index($req),
                    'admin_plugin_install' => $ctl->install($req),
                    'admin_plugin_uninstall' => $ctl->uninstall($req),
                    'admin_plugin_enable' => $ctl->enable($req),
                    'admin_plugin_disable' => $ctl->disable($req),
                    'admin_plugin_upgrade' => $ctl->upgrade($req),
                    'admin_plugin_config_get' => $ctl->getConfig($req),
                    'admin_plugin_config' => $ctl->updateConfig($req),
                    'admin_plugin_upload' => $ctl->upload($req),
                    'admin_plugin_delete' => $ctl->delete($req),
                    default => null,
                };
                if ($res) throw new \App\Core\ApiResponse($res);
            }
            if (str_starts_with($action, 'admin_theme')) {
                requireAdmin();
                if (!in_array($action, ['admin_theme_get', 'admin_themes_list'], true)) requirePost(); else session_write_close_compat();
                $ctl = app(\App\Http\Controllers\V2\Admin\ThemeController::class);
                $req = request();
                $res = match ($action) {
                    'admin_theme_get' => $ctl->show($req),
                    'admin_theme_save' => $ctl->save($req),
                    'admin_theme_reset' => $ctl->reset($req),
                    'admin_themes_list' => $ctl->listPackages($req),
                    'admin_theme_activate' => $ctl->activatePackage($req),
                    'admin_theme_pkg_config' => $ctl->savePackageConfig($req),
                    'admin_theme_upload' => $ctl->uploadPackage($req),
                    'admin_theme_install_url' => $ctl->installFromUrl($req),
                    'admin_theme_export' => $ctl->exportPackage($req),
                    'admin_theme_delete' => $ctl->deletePackage($req),
                    default => null,
                };
                if ($res) throw new \App\Core\ApiResponse($res);
            }
            if (str_starts_with($action, 'admin_pt')) portalAdminRoute($action);
            if (str_starts_with($action, 'pt_')) portalRoute($action);
            if (str_starts_with($action, 'admin_px_machine')) pxMachineRoute($action);
            if (str_starts_with($action, 'admin_px_ssh')) pxSshRoute($action);
            if (str_starts_with($action, 'admin_px_outbound')) proxyOutRoute($action);
            if (str_starts_with($action, 'admin_px') || str_starts_with($action, 'px_')) proxyRoute($action);
            fail('Không có chức năng này.', 404);
        }
    } catch (PDOException $e) {
        error_log('[vpn] ' . $e->getMessage()); try { \Illuminate\Support\Facades\Log::error('[vpn] DB ' . $action . ': ' . $e->getMessage()); } catch (Throwable $x) {}
        fail('Lỗi cơ sở dữ liệu.', 500);
    }
}

/* ---------------- REST /api/v1 ---------------- */
function restRoutes(): array { static $r = null; return $r ??= require __DIR__ . '/rest_routes.php'; }
function restMatch(string $method, string $path): ?array {
    static $compiled = null;
    if ($compiled === null) {
        $compiled = [];
        foreach (restRoutes() as $op => [$m, $p]) {
            $names = []; $re = preg_replace_callback('/\\\\\{([a-z]+)\\\\\}/', function ($x) use (&$names) { $names[] = $x[1]; return '([^/]+)'; }, preg_quote($p, '#'));
            $compiled[] = [$m, '#^' . $re . '$#', $names, $op, substr_count($p, '{')];
        }
        usort($compiled, fn($a, $b) => $a[4] <=> $b[4]);
    }
    $path = '/' . trim($path, '/');
    $allowed = [];
    foreach ($compiled as [$m, $re, $names, $op]) {
        if (!preg_match($re, $path, $mm)) continue;
        if ($m === $method || ($m === 'GET' && $method === 'HEAD')) { array_shift($mm); return [$op, $names ? array_combine($names, array_map('rawurldecode', $mm)) : []]; }
        $allowed[] = $m;
    }
    return $allowed ? ['__405', array_values(array_unique($allowed))] : null;
}
function restUrl(string $op, array $params = [], bool $abs = false): string {
    $r = restRoutes()[$op] ?? null; if (!$r) return '/api/v1/_unknown/' . rawurlencode($op);
    $p = preg_replace_callback('/\{([a-z]+)\}/', function ($x) use (&$params) { $v = (string)($params[$x[1]] ?? ''); unset($params[$x[1]]); return rawurlencode($v); }, $r[1]);
    $q = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    $u = '/api/v1' . $p . ($q !== '' ? '?' . $q : '');
    return $abs ? vpnSafeOrigin() . $u : $u;
}
function restFromLegacy(string $s): string { return $s; }

/* ---------------- i18n phía máy chủ (vi / en / zh) ---------------- */
function srvLang(): string { return (string)($GLOBALS['__lang'] ?? 'vi'); }
function srvT(string $msg): string {
    $lang = srvLang();
    if ($lang === 'vi' || $msg === '') return $msg;
    if ($lang !== 'en' && $lang !== 'zh') $lang = 'en';
    static $dicts = [], $pats = [];
    if (!isset($dicts[$lang])) {
        $f = __DIR__ . '/lang/' . $lang . '.php';
        $dicts[$lang] = is_file($f) ? (require $f) : [];
        $pats[$lang] = [];
        foreach ($dicts[$lang] as $k => $v) {
            if (str_contains($k, '{')) {
                $pats[$lang][] = ['#^' . preg_replace('/\\\{[a-z0-9_]+\\\}/i', '(.+?)', preg_quote($k, '#')) . '$#u', $k, $v];
            }
        }
    }
    $dict = $dicts[$lang];
    $pat = $pats[$lang];
    if (isset($dict[$msg])) return $dict[$msg];
    foreach ($pat as [$re, $k, $v]) if (preg_match($re, $msg, $m)) {
        $i = 0;
        return preg_replace_callback('/\{[a-z0-9_]+\}/i', function () use (&$i, $m) { return $m[++$i] ?? ''; }, $v);
    }
    $parts = preg_split('/(?<=[.!?])\s+/u', $msg);
    if (count($parts) > 1) {
        $t = array_map(fn($p) => $dict[$p] ?? null, $parts);
        if (!in_array(null, $t, true)) return implode($lang === 'zh' ? '' : ' ', $t);
    }
    return $msg;
}

require_once __DIR__ . '/Legacy/portal_secops.php';
require_once __DIR__ . '/Legacy/portal_ops.php';
require_once __DIR__ . '/Legacy/portal_guard.php';
require_once __DIR__ . '/Legacy/portal_mind.php';
require_once __DIR__ . '/Legacy/portal_insight.php';
require_once __DIR__ . '/Legacy/portal_net.php';
require_once __DIR__ . '/Legacy/portal_fleet.php';   // 2.59: cập nhật cuốn chiếu, đo băng thông, tự sửa qua SSH, AI luật / chẩn đoán / giá / kiểu chặn   // 2.58: nhà mạng (ASN), bug host theo nhà mạng, khách tự đo node
require_once __DIR__ . '/Legacy/portal_geo.php';   // 2.60: chặn kết nối theo quốc gia (levals-node ≥ 0.66)
require_once __DIR__ . '/Legacy/portal_agent.php';   // 2.60: đại lý
require_once __DIR__ . '/Legacy/portal_growth.php';   // 2.61: flash sale, Telegram Mini App, giữ chân & LTV
require_once __DIR__ . '/Legacy/portal_auto.php';   // 2.54: AI Autopilot, tự trả lời khách, tự thuê VPS, giữ khách & chống gian lận, node 0.63   // 2.47: so sánh node / khách dùng bất thường / báo cáo tháng   // 2.39: IP whitelist / API token / duyệt / sao lưu / khởi động lại node / scheduler   // 2.38: dashboard / node health / logs / AI Agent / tự động hoá   // 2.37: AuditGuard / lịch sử đăng nhập / báo cáo / phân quyền
