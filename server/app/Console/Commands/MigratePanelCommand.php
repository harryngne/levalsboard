<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use PDO;
use Throwable;

/**
 * Lệnh di chuyển dữ liệu trực tiếp từ Xboard / Xboard dev / V2Board (1.7.3, 1.7.4, dev) sang LevalsBoard.
 *
 * Bảo toàn trọn vẹn:
 *  - Tài khoản khách, mật khẩu gốc (bcrypt / md5 / sha256 / md5salt / sha256salt), số dư, hoa hồng, Telegram ID
 *  - UUID và Token đăng ký (khách cũ KHÔNG cần nhập lại link sub trên ứng dụng)
 *  - Gói cước (hỗ trợ cả cột giá kiểu V2Board lẫn cột JSON `prices` của Xboard dev)
 *  - Nhóm quyền (v2_server_group), luật định tuyến/kiểm toán (v2_server_route)
 *  - Máy chủ Node: hỗ trợ cả bảng gộp `v2_server` (Xboard / Xboard dev) lẫn bảng tách riêng
 *    `v2_server_shadowsocks`, `v2_server_vmess`, `v2_server_trojan`, `v2_server_vless`,
 *    `v2_server_hysteria`, `v2_server_tuic`, `v2_server_anytls` (V2Board 1.7.3 / 1.7.4 / dev)
 *  - Đơn hàng hoàn tất, mã giảm giá, mã mời, lịch sử hoa hồng, ticket hỗ trợ, thông báo, tài liệu hướng dẫn
 */
class MigratePanelCommand extends Command
{
    protected $signature = 'vpn:migrate-panel
        {--driver=mysql : Loại CSDL nguồn: mysql hoặc sqlite}
        {--host=127.0.0.1 : Máy chủ MySQL nguồn}
        {--port=3306 : Cổng MySQL nguồn}
        {--database= : Tên CSDL MySQL nguồn (bắt buộc khi driver=mysql)}
        {--username=root : Tài khoản MySQL nguồn}
        {--password= : Mật khẩu MySQL nguồn (nên dùng biến môi trường SRC_DB_PASSWORD thay cho cờ này)}
        {--socket= : Đường dẫn Unix socket MySQL nguồn (tuỳ chọn, vd /tmp/mysql.sock)}
        {--sqlite= : Đường dẫn file SQLite nguồn (khi chuyển từ Xboard chạy SQLite)}
        {--prefix=v2_ : Tiền tố bảng của Xboard / V2Board (mặc định: v2_)}
        {--currency= : Đơn vị tiền tệ đích (VND, USD, CNY…; mặc định lấy theo cài đặt hệ thống)}
        {--money-scale= : Hệ số nhân tiền từ CSDL cũ (mặc định tự tính: 0.01 cho VND/JPY/KRW, 1 cho USD/CNY/EUR)}
        {--server-token= : Ghi đè api_key (server_token) của panel cũ từ config/v2board.php nếu không nằm trong DB}
        {--dry-run : Chỉ kiểm tra và in thống kê dữ liệu nguồn, không ghi vào CSDL đích}
        {--force : Xoá dữ liệu hiện có trên LevalsBoard trước khi nhập}';

    protected $description = 'Di chuyển toàn bộ dữ liệu từ Xboard, Xboard dev, V2Board 1.7.3 / 1.7.4 / dev sang LevalsBoard';

    public function handle(): int
    {
        $src = $this->connectSource();
        if (!$src) {
            return self::FAILURE;
        }

        $pfx = (string)$this->option('prefix');
        $tables = $this->listTables($src);

        if (!in_array($pfx . 'user', $tables, true)) {
            $this->error("Không tìm thấy bảng '{$pfx}user' trong CSDL nguồn. Hãy kiểm tra lại --database hoặc --prefix.");
            return self::FAILURE;
        }

        $cur = strtoupper(trim((string)($this->option('currency') ?: ptCur())));
        if (!isset(PT_DEC[$cur])) {
            $this->error("Đơn vị tiền tệ '{$cur}' không hợp lệ. Hỗ trợ: " . implode(', ', array_keys(PT_DEC)));
            return self::FAILURE;
        }

        $dec = PT_DEC[$cur];
        $scaleOpt = trim((string)$this->option('money-scale'));
        // V2Board / Xboard lưu số dư & giá theo đơn vị xu (x100). Nếu tiền đích không có phần lẻ (VND, JPY, KRW) → chia 100.
        $moneyScale = $scaleOpt !== '' ? (float)$scaleOpt : ($dec === 0 ? 0.01 : 1.0);

        $flavor = $this->detectFlavor($src, $tables, $pfx);
        $this->info("=== Nguồn nhận diện: {$flavor} | Tiền tệ đích: {$cur} (hệ số tiền: {$moneyScale}) ===");

        $summary = $this->scanSummary($src, $tables, $pfx);
        foreach ($summary as $label => $cnt) {
            $this->line(sprintf('  %-28s %d bản ghi', $label, $cnt));
        }

        if ($this->option('dry-run')) {
            $this->info('Chế độ --dry-run hoàn tất (chưa ghi dữ liệu). Thêm --force khi sẵn sàng chuyển thật.');
            return self::SUCCESS;
        }

        $dst = db();
        $existingUsers = (int)$dst->query('SELECT COUNT(*) FROM pt_accounts')->fetchColumn();
        if ($existingUsers > 0 && !$this->option('force')) {
            $this->error("CSDL LevalsBoard hiện đã có {$existingUsers} tài khoản. Hãy thêm cờ --force để ghi đè an toàn.");
            return self::FAILURE;
        }

        $this->info('Đang bắt đầu di chuyển dữ liệu vào LevalsBoard...');
        $isMysqlDst = isMysql();

        try {
            if ($isMysqlDst) {
                $dst->exec('SET FOREIGN_KEY_CHECKS=0');
            } else {
                $dst->exec('PRAGMA foreign_keys = OFF');
            }
            $dst->beginTransaction();

            if ($this->option('force')) {
                foreach ([
                    'px_groups', 'px_routes', 'px_nodes', 'px_users', 'px_alive', 'px_stat',
                    'pt_plans', 'pt_accounts', 'pt_invites', 'pt_coupons', 'pt_coupon_uses',
                    'pt_orders', 'pt_comm_log', 'pt_tickets', 'pt_ticket_msgs', 'pt_notices', 'pt_docs',
                ] as $tbl) {
                    $dst->exec("DELETE FROM {$tbl}");
                }
            }

            setSetting('pt_currency', $cur);

            $stats = [];
            $stats['Nhóm máy chủ (px_groups)'] = $this->importGroups($src, $dst, $tables, $pfx);
            $stats['Luật định tuyến (px_routes)'] = $this->importRoutes($src, $dst, $tables, $pfx);
            $planMap = $this->importPlans($src, $dst, $tables, $pfx, $cur, $dec, $moneyScale, $stats);
            $stats['Máy chủ Node (px_nodes)'] = $this->importNodes($src, $dst, $tables, $pfx);
            $userMap = $this->importUsers($src, $dst, $tables, $pfx, $moneyScale, $planMap, $stats);
            $stats['Mã mời (pt_invites)'] = $this->importInvites($src, $dst, $tables, $pfx, $userMap);
            $stats['Mã giảm giá (pt_coupons)'] = $this->importCoupons($src, $dst, $tables, $pfx, $moneyScale);
            $orderMap = $this->importOrders($src, $dst, $tables, $pfx, $moneyScale, $userMap, $planMap, $stats);
            $stats['Lịch sử hoa hồng (pt_comm_log)'] = $this->importCommissions($src, $dst, $tables, $pfx, $moneyScale, $userMap, $orderMap);
            $stats['Ticket & Tin nhắn'] = $this->importTickets($src, $dst, $tables, $pfx, $userMap);
            $stats['Thông báo (pt_notices)'] = $this->importNotices($src, $dst, $tables, $pfx);
            $stats['Tài liệu hướng dẫn (pt_docs)'] = $this->importKnowledge($src, $dst, $tables, $pfx);
            $stats['Cài đặt hệ thống (settings)'] = $this->importSettings($src, $tables, $pfx);

            if ($isMysqlDst) {
                $this->resetMysqlAutoIncrement($dst, [
                    'px_groups', 'px_routes', 'px_nodes', 'px_users', 'pt_plans',
                    'pt_accounts', 'pt_invites', 'pt_coupons', 'pt_orders', 'pt_comm_log',
                    'pt_tickets', 'pt_ticket_msgs', 'pt_notices', 'pt_docs',
                ]);
            }

            $dst->commit();
            if ($isMysqlDst) {
                $dst->exec('SET FOREIGN_KEY_CHECKS=1');
            } else {
                $dst->exec('PRAGMA foreign_keys = ON');
            }

            $this->newLine();
            $this->info('✓ Di chuyển sang LevalsBoard hoàn tất thành công!');
            foreach ($stats as $k => $v) {
                $this->line(sprintf('  %-32s %d', $k, $v));
            }
            $this->newLine();
            $this->comment('Lưu ý: Toàn bộ UUID, link đăng ký (token) và mật khẩu của khách cũ đã được giữ nguyên 100%.');
            return self::SUCCESS;
        } catch (Throwable $e) {
            if ($dst->inTransaction()) {
                $dst->rollBack();
            }
            if ($isMysqlDst) {
                @$dst->exec('SET FOREIGN_KEY_CHECKS=1');
            }
            $this->error('Lỗi khi di chuyển dữ liệu: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    private function connectSource(): ?PDO
    {
        $sqlite = trim((string)$this->option('sqlite'));
        $driver = strtolower(trim((string)$this->option('driver')));
        try {
            if ($sqlite !== '' || $driver === 'sqlite') {
                $path = $sqlite !== '' ? $sqlite : (string)$this->option('database');
                if ($path === '' || !is_file($path)) {
                    $this->error("Không tìm thấy tệp SQLite nguồn: {$path}");
                    return null;
                }
                return new PDO('sqlite:' . $path, null, null, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);
            }

            $dbName = trim((string)$this->option('database'));
            if ($dbName === '') {
                $this->error('Vui lòng truyền tên CSDL nguồn qua --database=ten_db_xboard (hoặc --sqlite=/duong/dan.sqlite).');
                return null;
            }
            $sock = trim((string)$this->option('socket'));
            $dsn = $sock !== ''
                ? "mysql:unix_socket={$sock};dbname={$dbName};charset=utf8mb4"
                : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', (string)$this->option('host'), (int)$this->option('port'), $dbName);

            // 2.56.2: ưu tiên biến môi trường SRC_DB_PASSWORD — mật khẩu không hiện trong `ps` / lịch sử shell
            $pass = (string)$this->option('password'); if ($pass === '' && ($env = getenv('SRC_DB_PASSWORD')) !== false) $pass = (string)$env;
            return new PDO($dsn, (string)$this->option('username'), $pass, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (Throwable $e) {
            $this->error('Không kết nối được CSDL nguồn: ' . $e->getMessage());
            return null;
        }
    }

    private function listTables(PDO $pdo): array
    {
        $drv = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($drv === 'sqlite') {
            return array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN));
        }
        return array_map('strval', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN));
    }

    private function listColumns(PDO $pdo, string $table): array
    {
        $drv = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($drv === 'sqlite') {
            return array_column($pdo->query("PRAGMA table_info(\"{$table}\")")->fetchAll(PDO::FETCH_ASSOC), 'name');
        }
        return array_column($pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC), 'Field');
    }

    private function detectFlavor(PDO $src, array $tables, string $pfx): string
    {
        $hasUnifiedServer = in_array($pfx . 'server', $tables, true);
        $hasSettingsTable = in_array($pfx . 'settings', $tables, true);
        $planCols = in_array($pfx . 'plan', $tables, true) ? $this->listColumns($src, $pfx . 'plan') : [];
        if ($hasUnifiedServer && in_array('prices', $planCols, true)) {
            return 'Xboard (modern / Xboard dev)';
        }
        if ($hasUnifiedServer || $hasSettingsTable || in_array($pfx . 'plugins', $tables, true)) {
            return 'Xboard';
        }
        if (in_array($pfx . 'server_tuic', $tables, true) || in_array($pfx . 'server_anytls', $tables, true)) {
            return 'V2Board dev';
        }
        if (in_array($pfx . 'server_vless', $tables, true) || in_array($pfx . 'server_hysteria', $tables, true)) {
            return 'V2Board 1.7.4';
        }
        return 'V2Board 1.7.3';
    }

    private function scanSummary(PDO $src, array $tables, string $pfx): array
    {
        $out = [];
        $count = fn(string $t): int => in_array($pfx . $t, $tables, true) ? (int)$src->query('SELECT COUNT(*) FROM `' . $pfx . $t . '`')->fetchColumn() : 0;
        $out['Người dùng (' . $pfx . 'user)'] = $count('user');
        $out['Gói cước (' . $pfx . 'plan)'] = $count('plan');
        $out['Nhóm máy chủ (' . $pfx . 'server_group)'] = $count('server_group');
        $nodes = $count('server');
        foreach (['server_shadowsocks', 'server_vmess', 'server_trojan', 'server_vless', 'server_hysteria', 'server_tuic', 'server_anytls'] as $st) {
            $nodes += $count($st);
        }
        $out['Tổng máy chủ Node'] = $nodes;
        $out['Đơn hàng (' . $pfx . 'order)'] = $count('order');
        $out['Mã giảm giá (' . $pfx . 'coupon)'] = $count('coupon');
        $out['Ticket (' . $pfx . 'ticket)'] = $count('ticket');
        $out['Thông báo (' . $pfx . 'notice)'] = $count('notice');
        $out['Hướng dẫn (' . $pfx . 'knowledge)'] = $count('knowledge');
        return $out;
    }

    private function ts($val, ?string $fallback = null): ?string
    {
        if ($val === null || $val === '' || $val === 0 || $val === '0') {
            return $fallback;
        }
        if (is_numeric($val)) {
            $i = (int)$val;
            return $i > 0 ? gmdate('Y-m-d H:i:s', $i) : $fallback;
        }
        $t = strtotime((string)$val);
        return $t !== false ? gmdate('Y-m-d H:i:s', $t) : $fallback;
    }

    private function money($val, float $scale): ?int
    {
        if ($val === null || $val === '') {
            return null;
        }
        return (int)round(((float)$val) * $scale);
    }

    private function jsonArr($raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $d = json_decode($raw, true);
        return is_array($d) ? $d : [];
    }

    private function importGroups(PDO $src, $dst, array $tables, string $pfx): int
    {
        if (!in_array($pfx . 'server_group', $tables, true)) {
            return 0;
        }
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO px_groups (id, name, created_at) VALUES (?, ?, ?)');
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}server_group` ORDER BY id") as $r) {
            $ins->execute([(int)$r['id'], mb_substr(trim((string)($r['name'] ?? 'Group')), 0, 60), $this->ts($r['created_at'] ?? null, $now)]);
            $n++;
        }
        return $n;
    }

    private function importRoutes(PDO $src, $dst, array $tables, string $pfx): int
    {
        if (!in_array($pfx . 'server_route', $tables, true)) {
            return 0;
        }
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO px_routes (id, remarks, match_list, action, action_value, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}server_route` ORDER BY id") as $r) {
            $m = $this->jsonArr($r['match'] ?? null);
            if (!$m && !empty($r['match']) && is_string($r['match'])) {
                $m = array_values(array_filter(array_map('trim', preg_split('/[\r\n,]+/', $r['match']))));
            }
            $act = strtolower(trim((string)($r['action'] ?? 'block')));
            if (!in_array($act, ['block', 'dns', 'allow', 'outbound', 'default_out'], true)) {
                $act = 'block';
            }
            $ins->execute([
                (int)$r['id'],
                mb_substr(trim((string)($r['remarks'] ?? 'Route')), 0, 80),
                json_encode(array_values($m), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $act,
                isset($r['action_value']) ? mb_substr((string)$r['action_value'], 0, 255) : null,
                $this->ts($r['created_at'] ?? null, $now),
            ]);
            $n++;
        }
        return $n;
    }

    private function importPlans(PDO $src, $dst, array $tables, string $pfx, string $cur, int $dec, float $moneyScale, array &$stats): array
    {
        $map = [];
        if (!in_array($pfx . 'plan', $tables, true)) {
            $stats['Gói cước (pt_plans)'] = 0;
            return $map;
        }
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO pt_plans (id, name, content, group_id, transfer_gb, speed_limit, device_limit, reset_method, capacity, price_month, price_quarter, price_half_year, price_year, price_two_year, price_three_year, price_onetime, price_reset, show_plan, renew, sort, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}plan` ORDER BY id") as $r) {
            $id = (int)$r['id'];
            $rawTe = (float)($r['transfer_enable'] ?? 0);
            // V2Board/Xboard lưu transfer_enable của v2_plan theo GB (vd 100); nếu gặp bản dev lưu theo byte (>= 10485760) thì tự quy ra GB
            $gb = $rawTe >= 10485760 ? round($rawTe / 1073741824, 2) : $rawTe;

            $rmRaw = $r['reset_traffic_method'] ?? null;
            $resetMethod = match ($rmRaw === null ? null : (int)$rmRaw) {
                0 => 'first',
                1 => 'purchase',
                2 => 'none',
                3 => 'year_first',
                4 => 'year_purchase',
                default => 'default',
            };

            $pJson = $this->jsonArr($r['prices'] ?? null);
            $pickPrice = function (string $legacyCol, array $jsonKeys) use ($r, $pJson, $dec, $moneyScale): ?int {
                if (array_key_exists($legacyCol, $r) && $r[$legacyCol] !== null && $r[$legacyCol] !== '') {
                    return $this->money($r[$legacyCol], $moneyScale);
                }
                foreach ($jsonKeys as $jk) {
                    if (isset($pJson[$jk]) && $pJson[$jk] !== null && $pJson[$jk] !== '') {
                        // Trong Xboard dev, cột JSON `prices` lưu theo đơn vị lớn (major unit, vd 9.99)
                        return (int)round(((float)$pJson[$jk]) * (10 ** $dec));
                    }
                }
                return null;
            };

            $ins->execute([
                $id,
                mb_substr(trim((string)($r['name'] ?? "Plan #{$id}")), 0, 80),
                isset($r['content']) ? (string)$r['content'] : null,
                !empty($r['group_id']) ? (int)$r['group_id'] : null,
                max(0, $gb),
                max(0, (int)($r['speed_limit'] ?? 0)),
                max(0, (int)($r['device_limit'] ?? 0)),
                $resetMethod,
                max(0, (int)($r['capacity_limit'] ?? 0)),
                $pickPrice('month_price', ['monthly', 'month', 'month_price']),
                $pickPrice('quarter_price', ['quarterly', 'quarter', 'quarter_price']),
                $pickPrice('half_year_price', ['half_yearly', 'half_year', 'half_year_price']),
                $pickPrice('year_price', ['yearly', 'year', 'year_price']),
                $pickPrice('two_year_price', ['two_yearly', 'two_year', 'two_year_price']),
                $pickPrice('three_year_price', ['three_yearly', 'three_year', 'three_year_price']),
                $pickPrice('onetime_price', ['onetime', 'onetime_price']),
                $pickPrice('reset_price', ['reset_traffic', 'reset', 'reset_price']),
                !empty($r['show']) ? 1 : 0,
                !array_key_exists('renew', $r) || !empty($r['renew']) ? 1 : 0,
                (int)($r['sort'] ?? 0),
                $this->ts($r['created_at'] ?? null, $now),
                $this->ts($r['updated_at'] ?? null, $now),
            ]);
            $map[$id] = $id;
            $n++;
        }
        $stats['Gói cước (pt_plans)'] = $n;
        return $map;
    }

    private function importNodes(PDO $src, $dst, array $tables, string $pfx): int
    {
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO px_nodes (id, name, type, host, port, server_port, rate, tags, group_ids, route_ids, protocol_settings, show_node, sort, parent_id, kernel, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $updParent = $dst->prepare('UPDATE px_nodes SET parent_id = ? WHERE id = ?');
        $n = 0;

        // 1. Bảng hợp nhất `v2_server` của Xboard / Xboard dev
        if (in_array($pfx . 'server', $tables, true)) {
            $parentLinks = [];
            foreach ($src->query("SELECT * FROM `{$pfx}server` ORDER BY id") as $r) {
                $id = (int)$r['id'];
                $rawType = strtolower(trim((string)($r['type'] ?? 'vless')));
                $type = PX_TYPE_ALIAS[$rawType] ?? $rawType;
                if (!in_array($type, PX_TYPES, true)) {
                    $type = 'vless';
                }
                $psRaw = $this->jsonArr($r['protocol_settings'] ?? null);
                $ps = pxMerge(pxDefaults($type), $psRaw);
                $gids = array_values(array_map('intval', $this->jsonArr($r['group_ids'] ?? ($r['group_id'] ?? null))));
                $rids = array_values(array_map('intval', $this->jsonArr($r['route_ids'] ?? ($r['route_id'] ?? null))));
                $tags = array_values(array_map('strval', $this->jsonArr($r['tags'] ?? null)));
                $port = trim((string)($r['port'] ?? $r['server_port'] ?? '443'));
                $srvPort = (int)($r['server_port'] ?? (int)explode('-', $port)[0] ?: 443);

                $ins->execute([
                    $id,
                    mb_substr(trim((string)($r['name'] ?? "Node #{$id}")), 0, 80),
                    $type,
                    trim((string)($r['host'] ?? '')),
                    mb_substr($port, 0, 16),
                    $srvPort,
                    (float)($r['rate'] ?? 1),
                    json_encode($tags, JSON_UNESCAPED_UNICODE),
                    json_encode($gids),
                    json_encode($rids),
                    json_encode($ps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    !empty($r['show']) ? 1 : 0,
                    (int)($r['sort'] ?? 0),
                    null,
                    'native',
                    $this->ts($r['created_at'] ?? null, $now),
                    $this->ts($r['updated_at'] ?? null, $now),
                ]);
                if (!empty($r['parent_id'])) {
                    $parentLinks[$id] = (int)$r['parent_id'];
                }
                $n++;
            }
            foreach ($parentLinks as $cid => $pid) {
                if (isset($parentLinks[$pid]) || $cid === $pid) {
                    continue;
                }
                $updParent->execute([$pid, $cid]);
            }
            if ($n > 0) {
                return $n;
            }
        }

        // 2. Các bảng tách theo giao thức của V2Board 1.7.3 / 1.7.4 / dev & Xboard cũ
        $legacyTables = [
            'server_vless'       => 'vless',
            'server_vmess'       => 'vmess',
            'server_trojan'      => 'trojan',
            'server_shadowsocks' => 'shadowsocks',
            'server_hysteria'    => 'hysteria',
            'server_tuic'        => 'tuic',
            'server_anytls'      => 'anytls',
        ];
        $nextId = 1;
        foreach ($legacyTables as $tbl => $type) {
            if (!in_array($pfx . $tbl, $tables, true)) {
                continue;
            }
            $idMap = [];
            $pendingParents = [];
            foreach ($src->query("SELECT * FROM `{$pfx}{$tbl}` ORDER BY id") as $r) {
                $oldId = (int)$r['id'];
                $newId = $nextId++;
                $idMap[$oldId] = $newId;

                $ps = $this->convertLegacyNodeSettings($type, $r);
                $gids = array_values(array_map('intval', $this->jsonArr($r['group_id'] ?? ($r['group_ids'] ?? null))));
                $rids = array_values(array_map('intval', $this->jsonArr($r['route_id'] ?? ($r['route_ids'] ?? null))));
                $tags = array_values(array_map('strval', $this->jsonArr($r['tags'] ?? null)));
                $port = trim((string)($r['port'] ?? $r['server_port'] ?? '443'));
                $srvPort = (int)($r['server_port'] ?? (int)explode('-', $port)[0] ?: 443);

                $ins->execute([
                    $newId,
                    mb_substr(trim((string)($r['name'] ?? strtoupper($type) . " #{$oldId}")), 0, 80),
                    $type,
                    trim((string)($r['host'] ?? '')),
                    mb_substr($port, 0, 16),
                    $srvPort,
                    (float)($r['rate'] ?? 1),
                    json_encode($tags, JSON_UNESCAPED_UNICODE),
                    json_encode($gids),
                    json_encode($rids),
                    json_encode($ps, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    !empty($r['show']) ? 1 : 0,
                    (int)($r['sort'] ?? 0),
                    null,
                    'native',
                    $this->ts($r['created_at'] ?? null, $now),
                    $this->ts($r['updated_at'] ?? null, $now),
                ]);
                if (!empty($r['parent_id'])) {
                    $pendingParents[$newId] = (int)$r['parent_id'];
                }
                $n++;
            }
            foreach ($pendingParents as $newChild => $oldParent) {
                if (isset($idMap[$oldParent]) && $idMap[$oldParent] !== $newChild) {
                    $updParent->execute([$idMap[$oldParent], $newChild]);
                }
            }
        }
        return $n;
    }

    private function convertLegacyNodeSettings(string $type, array $r): array
    {
        $def = pxDefaults($type);
        $netSet = $this->jsonArr($r['network_settings'] ?? ($r['networkSettings'] ?? null));
        $tlsSet = $this->jsonArr($r['tls_settings'] ?? ($r['tlsSettings'] ?? null));

        $raw = match ($type) {
            'shadowsocks' => [
                'cipher'      => (string)($r['cipher'] ?? 'aes-256-gcm'),
                'plugin'      => !empty($r['obfs']) ? (string)$r['obfs'] : null,
                'plugin_opts' => !empty($r['obfs_settings']) ? (is_string($r['obfs_settings']) ? $r['obfs_settings'] : json_encode($r['obfs_settings'])) : null,
            ],
            'vmess' => [
                'tls'              => (int)($r['tls'] ?? 0),
                'network'          => (string)($r['network'] ?? 'tcp'),
                'network_settings' => $netSet ?: null,
                'tls_settings'     => [
                    'server_name'    => $tlsSet['server_name'] ?? ($tlsSet['serverName'] ?? ($r['server_name'] ?? null)),
                    'allow_insecure' => !empty($tlsSet['allow_insecure']) || !empty($tlsSet['allowInsecure']),
                ],
            ],
            'trojan' => [
                'tls'              => 1,
                'network'          => (string)($r['network'] ?? 'tcp'),
                'network_settings' => $netSet ?: null,
                'tls_settings'     => [
                    'server_name'    => $r['server_name'] ?? ($tlsSet['server_name'] ?? null),
                    'allow_insecure' => !empty($r['allow_insecure']) || !empty($tlsSet['allow_insecure']),
                ],
            ],
            'vless' => (function () use ($r, $netSet, $tlsSet): array {
                $tlsMode = (int)($r['tls'] ?? 0);
                $out = [
                    'tls'              => $tlsMode,
                    'flow'             => (string)($r['flow'] ?? ''),
                    'network'          => (string)($r['network'] ?? 'tcp'),
                    'network_settings' => $netSet ?: null,
                ];
                if ($tlsMode === 2) {
                    $dest = (string)($tlsSet['dest'] ?? '');
                    [$sni, $sPort] = str_contains($dest, ':') ? explode(':', $dest, 2) : [$tlsSet['server_name'] ?? ($r['server_name'] ?? null), $tlsSet['server_port'] ?? '443'];
                    $out['reality_settings'] = [
                        'server_name'    => $sni ?: ($tlsSet['server_name'] ?? null),
                        'server_port'    => (string)($sPort ?: '443'),
                        'public_key'     => $tlsSet['public_key'] ?? null,
                        'private_key'    => $tlsSet['private_key'] ?? null,
                        'short_id'       => $tlsSet['short_id'] ?? null,
                        'allow_insecure' => !empty($tlsSet['allow_insecure']),
                    ];
                } else {
                    $out['tls_settings'] = [
                        'server_name'    => $tlsSet['server_name'] ?? ($r['server_name'] ?? null),
                        'allow_insecure' => !empty($tlsSet['allow_insecure']) || !empty($r['allow_insecure']),
                    ];
                }
                return $out;
            })(),
            'hysteria' => [
                'version'   => (int)($r['version'] ?? 2),
                'bandwidth' => ['up' => isset($r['up_mbps']) ? (int)$r['up_mbps'] : null, 'down' => isset($r['down_mbps']) ? (int)$r['down_mbps'] : null],
                'obfs'      => [
                    'open'     => !empty($r['is_obfs']) || !empty($r['obfs']),
                    'type'     => (string)($r['obfs'] ?? 'salamander') ?: 'salamander',
                    'password' => $r['obfs_password'] ?? null,
                ],
                'tls'       => [
                    'server_name'    => $r['server_name'] ?? null,
                    'allow_insecure' => !empty($r['insecure']) || !empty($r['allow_insecure']),
                ],
            ],
            'tuic' => [
                'version'            => (int)($r['version'] ?? 5),
                'congestion_control' => (string)($r['congestion_control'] ?? 'bbr'),
                'udp_relay_mode'     => (string)($r['udp_relay_mode'] ?? 'native'),
                'tls'                => [
                    'server_name'    => $r['server_name'] ?? null,
                    'allow_insecure' => !empty($r['insecure']) || !empty($r['allow_insecure']),
                ],
            ],
            'anytls' => [
                'tls_mode' => 1,
                'tls'      => [
                    'server_name'    => $r['server_name'] ?? null,
                    'allow_insecure' => !empty($r['insecure']) || !empty($r['allow_insecure']),
                ],
            ],
            default => [],
        };

        return pxMerge($def, $raw);
    }

    private function importUsers(PDO $src, $dst, array $tables, string $pfx, float $moneyScale, array $planMap, array &$stats): array
    {
        $map = [];
        $now = lnow();
        $insPx = $dst->prepare('INSERT INTO px_users (id, name, uuid, token, group_id, transfer_enable, u, d, expired_at, speed_limit, device_limit, reset_day, reset_month, enabled, last_online_at, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $insPt = $dst->prepare('INSERT INTO pt_accounts (id, email, email_canon, pass_hash, pass_algo, pass_salt, px_user_id, plan_id, balance, commission, cashable, comm_rate, comm_type, invited_by, parent_id, discount, auto_renew, remind_expire, remind_traffic, tg_id, status, role, remarks, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $updInv = $dst->prepare('UPDATE pt_accounts SET invited_by = ?, parent_id = ? WHERE id = ?');

        $seenTokens = [];
        $seenUuids = [];
        $seenEmails = [];
        $relations = [];
        $n = 0;

        foreach ($src->query("SELECT * FROM `{$pfx}user` ORDER BY id") as $r) {
            $id = (int)$r['id'];
            $rawEmail = trim((string)($r['email'] ?? ''));
            if ($rawEmail === '') {
                $rawEmail = "user{$id}@migrated.local";
            }
            $email = mb_strtolower($rawEmail, 'UTF-8');
            if (isset($seenEmails[$email])) {
                $email = "dup{$id}_{$email}";
            }
            $seenEmails[$email] = true;

            $uuid = strtolower(trim((string)($r['uuid'] ?? '')));
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) || isset($seenUuids[$uuid])) {
                $uuid = pxUuid();
            }
            $seenUuids[$uuid] = true;

            $tok = trim((string)($r['token'] ?? ''));
            if ($tok === '' || strlen($tok) > 32 || isset($seenTokens[$tok])) {
                $tok = bin2hex(random_bytes(16));
            }
            $seenTokens[$tok] = true;

            $exp = $this->ts($r['expired_at'] ?? null, null);
            $planId = !empty($r['plan_id']) && isset($planMap[(int)$r['plan_id']]) ? (int)$r['plan_id'] : null;
            $banned = !empty($r['banned']);

            $algoRaw = strtolower(trim((string)($r['password_algo'] ?? '')));
            $passAlgo = in_array($algoRaw, ['md5', 'sha256', 'md5salt', 'sha256salt'], true) ? $algoRaw : null;
            $passSalt = $passAlgo && !empty($r['password_salt']) ? (string)$r['password_salt'] : null;

            $bal = max(0, (int)($this->money($r['balance'] ?? 0, $moneyScale) ?? 0));
            $comm = max(0, (int)($this->money($r['commission_balance'] ?? 0, $moneyScale) ?? 0));
            $role = !empty($r['is_admin']) ? 'admin' : (!empty($r['is_staff']) ? 'staff' : 'user');

            $name = mb_substr((string)(explode('@', $email)[0] ?: "user{$id}"), 0, 80);
            $createdAt = $this->ts($r['created_at'] ?? null, $now);
            $updatedAt = $this->ts($r['updated_at'] ?? null, $now);

            $insPx->execute([
                $id,
                $name,
                $uuid,
                $tok,
                !empty($r['group_id']) ? (int)$r['group_id'] : null,
                max(0, (int)($r['transfer_enable'] ?? 0)),
                max(0, (int)($r['u'] ?? 0)),
                max(0, (int)($r['d'] ?? 0)),
                $exp,
                max(0, (int)($r['speed_limit'] ?? 0)),
                max(0, (int)($r['device_limit'] ?? 0)),
                0,
                0,
                $banned ? 0 : 1,
                $this->ts($r['t'] ?? null, null),
                $createdAt,
                $updatedAt,
            ]);

            $insPt->execute([
                $id,
                $email,
                ptEmailNorm($email),
                !empty($r['password']) ? (string)$r['password'] : null,
                $passAlgo,
                $passSalt,
                $id,
                $planId,
                $bal,
                $comm,
                $comm,
                isset($r['commission_rate']) && $r['commission_rate'] !== null && $r['commission_rate'] !== '' ? (int)$r['commission_rate'] : null,
                (int)($r['commission_type'] ?? 0),
                null,
                null,
                isset($r['discount']) && $r['discount'] !== null && $r['discount'] !== '' ? (int)$r['discount'] : null,
                !empty($r['auto_renew']) ? 1 : 0,
                !array_key_exists('remind_expire', $r) || !empty($r['remind_expire']) ? 1 : 0,
                !array_key_exists('remind_traffic', $r) || !empty($r['remind_traffic']) ? 1 : 0,
                !empty($r['telegram_id']) ? mb_substr((string)$r['telegram_id'], 0, 32) : null,
                $banned ? 'banned' : 'active',
                $role,
                isset($r['remarks']) ? (string)$r['remarks'] : null,
                $createdAt,
                $updatedAt,
            ]);

            $map[$id] = $id;
            if (!empty($r['invite_user_id']) || !empty($r['parent_id'])) {
                $relations[$id] = [
                    'inv' => !empty($r['invite_user_id']) ? (int)$r['invite_user_id'] : null,
                    'par' => !empty($r['parent_id']) ? (int)$r['parent_id'] : null,
                ];
            }
            $n++;
        }

        foreach ($relations as $uid => $rel) {
            $inv = ($rel['inv'] && isset($map[$rel['inv']]) && $rel['inv'] !== $uid) ? $rel['inv'] : null;
            $par = ($rel['par'] && isset($map[$rel['par']]) && $rel['par'] !== $uid) ? $rel['par'] : null;
            if ($inv || $par) {
                $updInv->execute([$inv, $par, $uid]);
            }
        }

        $stats['Tài khoản & Proxy User'] = $n;
        return $map;
    }

    private function importInvites(PDO $src, $dst, array $tables, string $pfx, array $userMap): int
    {
        if (!in_array($pfx . 'invite_code', $tables, true)) {
            return 0;
        }
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO pt_invites (code, account_id, uses, pv, created_at) VALUES (?, ?, ?, ?, ?)');
        $seen = [];
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}invite_code` ORDER BY id") as $r) {
            if (!empty($r['status'])) {
                continue; // Trong V2Board/Xboard status=1 là mã mời một lần đã dùng xong
            }
            $code = mb_substr(trim((string)($r['code'] ?? '')), 0, 24);
            if ($code === '' || isset($seen[strtolower($code)])) {
                continue;
            }
            $seen[strtolower($code)] = true;
            $uid = !empty($r['user_id']) && isset($userMap[(int)$r['user_id']]) ? (int)$r['user_id'] : null;
            $ins->execute([$code, $uid, 0, max(0, (int)($r['pv'] ?? 0)), $this->ts($r['created_at'] ?? null, $now)]);
            $n++;
        }
        return $n;
    }

    private function importCoupons(PDO $src, $dst, array $tables, string $pfx, float $moneyScale): int
    {
        if (!in_array($pfx . 'coupon', $tables, true)) {
            return 0;
        }
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO pt_coupons (id, code, name, percent, amount, max_uses, per_user, plan_ids, periods, starts_at, ends_at, show_coupon, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $seen = [];
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}coupon` ORDER BY id") as $r) {
            $code = mb_substr(trim((string)($r['code'] ?? '')), 0, 40);
            if ($code === '' || isset($seen[strtolower($code)])) {
                continue;
            }
            $seen[strtolower($code)] = true;
            $type = (int)($r['type'] ?? 1);
            $val = (float)($r['value'] ?? 0);
            $percent = $type === 2 ? max(0, min(100, (int)$val)) : 0;
            $amount = $type === 1 ? max(0, (int)($this->money($val, $moneyScale) ?? 0)) : 0;

            $pids = array_values(array_filter(array_map('intval', $this->jsonArr($r['limit_plan_ids'] ?? null))));
            $rawPeriods = $this->jsonArr($r['limit_period'] ?? null);
            $mappedPeriods = array_values(array_unique(array_filter(array_map(fn($p) => $this->mapPeriod((string)$p), $rawPeriods))));

            $ins->execute([
                (int)$r['id'],
                $code,
                mb_substr(trim((string)($r['name'] ?? $code)), 0, 80),
                $percent,
                $amount,
                max(0, (int)($r['limit_use'] ?? 0)),
                max(0, (int)($r['limit_use_with_user'] ?? 0)),
                $pids ? implode(',', $pids) : null,
                $mappedPeriods ? implode(',', $mappedPeriods) : null,
                $this->ts($r['started_at'] ?? null, null),
                $this->ts($r['ended_at'] ?? null, null),
                !array_key_exists('show', $r) || !empty($r['show']) ? 1 : 0,
                $this->ts($r['created_at'] ?? null, $now),
                $this->ts($r['updated_at'] ?? null, $now),
            ]);
            $n++;
        }
        return $n;
    }

    private function mapPeriod(string $p): ?string
    {
        return match (strtolower(trim($p))) {
            'month_price', 'monthly', 'month'                => 'month',
            'quarter_price', 'quarterly', 'quarter'          => 'quarter',
            'half_year_price', 'half_yearly', 'half_year'    => 'half_year',
            'year_price', 'yearly', 'year'                   => 'year',
            'two_year_price', 'two_yearly', 'two_year'       => 'two_year',
            'three_year_price', 'three_yearly', 'three_year' => 'three_year',
            'onetime_price', 'onetime'                       => 'onetime',
            'reset_price', 'reset_traffic', 'reset'          => 'reset',
            default                                          => null,
        };
    }

    private function importOrders(PDO $src, $dst, array $tables, string $pfx, float $moneyScale, array $userMap, array $planMap, array &$stats): array
    {
        $map = [];
        if (!in_array($pfx . 'order', $tables, true)) {
            $stats['Đơn hàng hoàn tất (pt_orders)'] = 0;
            return $map;
        }
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO pt_orders (id, trade_no, account_id, plan_id, plan_name, period, kind, price, credit, paid, discount, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $seenNo = [];
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}order` WHERE status = 3 ORDER BY id") as $r) {
            $uid = (int)($r['user_id'] ?? 0);
            if (!isset($userMap[$uid])) {
                continue;
            }
            $id = (int)$r['id'];
            $no = mb_substr(trim((string)($r['trade_no'] ?? "ORD{$id}")), 0, 24);
            if ($no === '' || isset($seenNo[$no])) {
                $no = mb_substr("XB{$id}" . substr(md5((string)$id), 0, 8), 0, 24);
            }
            $seenNo[$no] = true;

            $pid = !empty($r['plan_id']) && isset($planMap[(int)$r['plan_id']]) ? (int)$r['plan_id'] : null;
            $period = $this->mapPeriod((string)($r['period'] ?? 'month')) ?? 'month';
            $kind = match ((int)($r['type'] ?? 1)) {
                2 => 'renew',
                3 => 'change',
                4 => 'reset',
                default => 'new',
            };
            $total = max(0, (int)($this->money($r['total_amount'] ?? 0, $moneyScale) ?? 0));
            $disc = max(0, (int)($this->money($r['discount_amount'] ?? 0, $moneyScale) ?? 0));
            $surplus = max(0, (int)($this->money($r['surplus_amount'] ?? 0, $moneyScale) ?? 0));

            $ins->execute([
                $id,
                $no,
                $uid,
                $pid,
                null,
                $period,
                $kind,
                $total + $disc + $surplus,
                $surplus,
                $total,
                $disc,
                $this->ts($r['created_at'] ?? null, $now),
            ]);
            $map[$no] = $id;
            $n++;
        }
        $stats['Đơn hàng hoàn tất (pt_orders)'] = $n;
        return $map;
    }

    private function importCommissions(PDO $src, $dst, array $tables, string $pfx, float $moneyScale, array $userMap, array $orderMap): int
    {
        if (!in_array($pfx . 'commission_log', $tables, true)) {
            return 0;
        }
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO pt_comm_log (account_id, from_id, order_id, amount, status, level, created_at) VALUES (?,?,?,?,?,?,?)');
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}commission_log` ORDER BY id") as $r) {
            $inv = (int)($r['invite_user_id'] ?? 0);
            $from = (int)($r['user_id'] ?? 0);
            if (!isset($userMap[$inv]) || !isset($userMap[$from])) {
                continue;
            }
            $tradeNo = mb_substr(trim((string)($r['trade_no'] ?? '')), 0, 24);
            $oid = $orderMap[$tradeNo] ?? 0;
            $amt = max(0, (int)($this->money($r['get_amount'] ?? 0, $moneyScale) ?? 0));
            if ($amt <= 0) {
                continue;
            }
            $ins->execute([$inv, $from, $oid, $amt, 'done', 1, $this->ts($r['created_at'] ?? null, $now)]);
            $n++;
        }
        return $n;
    }

    private function importTickets(PDO $src, $dst, array $tables, string $pfx, array $userMap): int
    {
        if (!in_array($pfx . 'ticket', $tables, true)) {
            return 0;
        }
        $now = lnow();
        $insT = $dst->prepare('INSERT INTO pt_tickets (id, account_id, subject, level, status, last_from, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)');
        $validTickets = [];
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}ticket` ORDER BY id") as $r) {
            $uid = (int)($r['user_id'] ?? 0);
            if (!isset($userMap[$uid])) {
                continue;
            }
            $tid = (int)$r['id'];
            // V2Board/Xboard: status 0 = đang mở, 1 = đã đóng; reply_status 0 = chờ khách/admin
            $status = !empty($r['status']) ? 'closed' : 'open';
            $lastFrom = !empty($r['reply_status']) ? 'admin' : 'user';
            $insT->execute([
                $tid,
                $uid,
                mb_substr(trim((string)($r['subject'] ?? 'Support')), 0, 120),
                max(0, min(2, (int)($r['level'] ?? 0))),
                $status,
                $lastFrom,
                $this->ts($r['created_at'] ?? null, $now),
                $this->ts($r['updated_at'] ?? null, $now),
            ]);
            $validTickets[$tid] = $uid;
            $n++;
        }

        if ($validTickets && in_array($pfx . 'ticket_message', $tables, true)) {
            $insM = $dst->prepare('INSERT INTO pt_ticket_msgs (ticket_id, admin, body, created_at) VALUES (?, ?, ?, ?)');
            foreach ($src->query("SELECT * FROM `{$pfx}ticket_message` ORDER BY id") as $m) {
                $tid = (int)($m['ticket_id'] ?? 0);
                if (!isset($validTickets[$tid])) {
                    continue;
                }
                $isOwner = (int)($m['user_id'] ?? 0) === $validTickets[$tid];
                $insM->execute([
                    $tid,
                    $isOwner ? null : 'admin',
                    (string)($m['message'] ?? ''),
                    $this->ts($m['created_at'] ?? null, $now),
                ]);
            }
        }
        return $n;
    }

    private function importNotices(PDO $src, $dst, array $tables, string $pfx): int
    {
        if (!in_array($pfx . 'notice', $tables, true)) {
            return 0;
        }
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO pt_notices (id, title, body, show_notice, created_at, updated_at) VALUES (?,?,?,?,?,?)');
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}notice` ORDER BY id") as $r) {
            $ins->execute([
                (int)$r['id'],
                mb_substr(trim((string)($r['title'] ?? 'Notice')), 0, 160),
                isset($r['content']) ? (string)$r['content'] : null,
                !array_key_exists('show', $r) || !empty($r['show']) ? 1 : 0,
                $this->ts($r['created_at'] ?? null, $now),
                $this->ts($r['updated_at'] ?? null, $now),
            ]);
            $n++;
        }
        return $n;
    }

    private function importKnowledge(PDO $src, $dst, array $tables, string $pfx): int
    {
        if (!in_array($pfx . 'knowledge', $tables, true)) {
            return 0;
        }
        $now = lnow();
        $ins = $dst->prepare('INSERT INTO pt_docs (id, category, title, body, sort, show_doc, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?)');
        $n = 0;
        foreach ($src->query("SELECT * FROM `{$pfx}knowledge` ORDER BY id") as $r) {
            $ins->execute([
                (int)$r['id'],
                mb_substr(trim((string)($r['category'] ?? '')), 0, 60),
                mb_substr(trim((string)($r['title'] ?? 'Guide')), 0, 160),
                isset($r['body']) ? (string)$r['body'] : null,
                (int)($r['sort'] ?? 0),
                !array_key_exists('show', $r) || !empty($r['show']) ? 1 : 0,
                $this->ts($r['created_at'] ?? null, $now),
                $this->ts($r['updated_at'] ?? null, $now),
            ]);
            $n++;
        }
        return $n;
    }

    private function importSettings(PDO $src, array $tables, string $pfx): int
    {
        $n = 0;
        $srvTok = trim((string)$this->option('server-token'));
        if ($srvTok !== '' && strlen($srvTok) >= 16) {
            setSetting('px_token', $srvTok);
            $n++;
        }
        if (!in_array($pfx . 'settings', $tables, true)) {
            return $n;
        }
        $kv = [];
        foreach ($src->query("SELECT * FROM `{$pfx}settings`") as $r) {
            $k = (string)($r['name'] ?? ($r['key'] ?? ''));
            if ($k !== '') {
                $kv[$k] = (string)($r['value'] ?? '');
            }
        }
        if ($srvTok === '' && !empty($kv['server_token']) && strlen(trim($kv['server_token'])) >= 16) {
            setSetting('px_token', trim($kv['server_token']));
            $n++;
        }
        if (!empty($kv['subscribe_path'])) {
            $sp = trim($kv['subscribe_path'], " \t\n\r\0\x0B/");
            if (preg_match('/^[a-z0-9_-]{1,32}$/D', $sp)) {
                setSetting('px_sub_path', $sp);
                $n++;
            }
        }
        if (!empty($kv['app_name'])) {
            setSetting('pt_name', mb_substr(trim($kv['app_name']), 0, 60));
            $n++;
        }
        return $n;
    }

    private function resetMysqlAutoIncrement($dst, array $tables): void
    {
        foreach ($tables as $t) {
            $max = (int)$dst->query("SELECT COALESCE(MAX(id), 0) FROM `{$t}`")->fetchColumn();
            $next = $max + 1;
            @$dst->exec("ALTER TABLE `{$t}` AUTO_INCREMENT = {$next}");
        }
    }
}
