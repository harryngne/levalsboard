<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Levals PanelOTA™ (Levals tự phát triển):
 * Tự cập nhật từ xa và khôi phục (rollback) trực tiếp cho cả `levals-vpn` lẫn `levalsboard`
 * kèm thanh tiến trình thời gian thực (0% → 100%), sao lưu tự động và tự lùi bản khi lỗi khởi động.
 */
class PanelOtaService
{
    private const REMOTE_CACHE_KEY = 'vpn:panel_ota:remote:v1';
    private const MAX_BACKUPS = 5;
    private const STALE_RUNNING_SEC = 300;

    public function otaDir(): string
    {
        $dir = storage_path('app/vpn/ota');
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir;
    }

    public function backupDir(): string
    {
        $dir = $this->otaDir() . '/backups';
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        return $dir;
    }

    public function statusPath(): string
    {
        return $this->otaDir() . '/status.json';
    }

    public function installedMetaPath(): string
    {
        return $this->otaDir() . '/installed.json';
    }

    public function lockPath(): string
    {
        return $this->otaDir() . '/ota.lock';
    }

    public function currentVersion(): string
    {
        $v = @file_get_contents(base_path('VERSION'));
        $v = trim((string)$v);
        return $v !== '' ? ltrim($v, 'vV') : '0.0.0';
    }

    /**
     * Tự động nhận diện kho nguồn (`harryngne/levalsboard` hoặc `harryngne/levals-vpn`) từ `composer.json`.
     * Cho phép ghi đè qua biến môi trường `VPN_OTA_REPO` / `VPN_OTA_BRANCH` hoặc cài đặt hệ thống.
     *
     * @return array{edition: string, repo: string, branch: string, has_token: bool}
     */
    public function resolveTargetRepo(): array
    {
        $composerName = '';
        $cjRaw = @file_get_contents(base_path('composer.json'));
        if (is_string($cjRaw) && $cjRaw !== '') {
            $cj = json_decode($cjRaw, true);
            if (is_array($cj) && !empty($cj['name'])) {
                $composerName = trim((string)$cj['name']);
            }
        }

        $defaultRepo = ($composerName === 'harryngne/levalsboard')
            ? 'harryngne/levalsboard'
            : 'harryngne/levals-vpn';

        $cfgRepo = trim((string)(function_exists('setting') ? (setting('vpn_ota_repo', '') ?: '') : ''));
        if ($cfgRepo === '') {
            $cfgRepo = trim((string)env('VPN_OTA_REPO', ''));
        }
        $repo = preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#D', $cfgRepo) ? $cfgRepo : $defaultRepo;

        $cfgBranch = trim((string)(function_exists('setting') ? (setting('vpn_ota_branch', '') ?: '') : ''));
        if ($cfgBranch === '') {
            $cfgBranch = trim((string)env('VPN_OTA_BRANCH', 'main'));
        }
        $branch = preg_match('#^[A-Za-z0-9_./-]{1,64}$#D', $cfgBranch) ? $cfgBranch : 'main';

        $edition = str_ends_with(strtolower($repo), '/levalsboard') ? 'levalsboard' : 'levals-vpn';
        $token = $this->resolveGithubToken();

        return [
            'edition' => $edition,
            'repo' => $repo,
            'branch' => $branch,
            'has_token' => $token !== '',
        ];
    }

    private function resolveGithubToken(): string
    {
        $tok = '';
        if (function_exists('setting')) {
            $tok = trim((string)(setting('vpn_ota_gh_token', '') ?: ''));
        }
        if ($tok === '') {
            $tok = trim((string)env('VPN_OTA_TOKEN', ''));
        }
        return $tok;
    }

    /**
     * Lưu cấu hình kho OTA / GitHub Read Token (được mã hoá AEAD tự động qua `setSetting('vpn_ota_gh_token', ...)`).
     */
    public function saveConfig(array $input): void
    {
        if (!function_exists('setSetting')) {
            throw new RuntimeException('Hệ thống cài đặt chưa sẵn sàng.');
        }
        if (array_key_exists('repo', $input)) {
            $r = trim((string)$input['repo']);
            if ($r !== '' && !preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#D', $r)) {
                throw new RuntimeException('Tên kho GitHub phải có dạng owner/repo (vd: harryngne/levalsboard).');
            }
            setSetting('vpn_ota_repo', $r);
        }
        if (array_key_exists('branch', $input)) {
            $b = trim((string)$input['branch']);
            if ($b !== '' && !preg_match('#^[A-Za-z0-9_./-]{1,64}$#D', $b)) {
                throw new RuntimeException('Tên nhánh không hợp lệ.');
            }
            setSetting('vpn_ota_branch', $b ?: 'main');
        }
        if (array_key_exists('gh_token', $input)) {
            $t = trim((string)$input['gh_token']);
            if ($t !== '••••••') {
                setSetting('vpn_ota_gh_token', $t);
            }
        }
        try {
            Cache::forget(self::REMOTE_CACHE_KEY);
        } catch (Throwable) {
        }
    }

    /**
     * Tìm thư mục git cục bộ có sẵn trên máy chủ (nếu user chạy web có quyền đọc).
     */
    private function findLocalGitRepo(string $expectedRepo): ?string
    {
        $slug = strtolower( basename($expectedRepo) );
        $candidates = [
            dirname(base_path()),
            '/root/levalsboard-repo',
            '/root/vpn-repo',
        ];
        foreach ($candidates as $dir) {
            if (!is_string($dir) || $dir === '' || !@is_dir($dir . '/.git') || !@is_readable($dir . '/.git/HEAD')) {
                continue;
            }
            $cfg = (string)@file_get_contents($dir . '/.git/config');
            if ($cfg === '' || stripos($cfg, $slug) !== false || is_file($dir . '/server/VERSION')) {
                return $dir;
            }
        }
        return null;
    }

    /**
     * Truy vấn phiên bản & commit mới nhất từ GitHub (hoặc kho git cục bộ dự phòng).
     */
    public function checkRemote(bool $force = false): array
    {
        $meta = $this->resolveTargetRepo();
        $repo = $meta['repo'];
        $branch = $meta['branch'];
        $token = $this->resolveGithubToken();
        $cacheKey = self::REMOTE_CACHE_KEY . ':' . md5($repo . '@' . $branch . ':' . ($token !== '' ? 'auth' : 'pub'));

        if (!$force) {
            try {
                $cached = Cache::get($cacheKey);
                if (is_array($cached)) {
                    return $cached;
                }
            } catch (Throwable) {
            }
        }

        $headers = [
            'Accept: application/vnd.github+json',
            'User-Agent: LevalsBoard-PanelOTA',
            'X-GitHub-Api-Version: 2022-11-28',
        ];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $commitUrl = 'https://api.github.com/repos/' . $repo . '/commits/' . rawurlencode($branch);
        [$st, $rawBody] = $this->httpGet($commitUrl, $headers, 7);

        if ($st === 200) {
            $cj = json_decode($rawBody, true);
            $sha = is_array($cj) ? (string)($cj['sha'] ?? '') : '';
            $msg = is_array($cj) ? trim(explode("\n", (string)($cj['commit']['message'] ?? ''))[0]) : '';
            $date = is_array($cj) ? (string)($cj['commit']['committer']['date'] ?? '') : '';

            // Đọc server/VERSION từ cùng nhánh
            $remoteVer = '';
            if ($token !== '') {
                $verHeaders = [
                    'Accept: application/vnd.github.raw+json',
                    'User-Agent: LevalsBoard-PanelOTA',
                    'Authorization: Bearer ' . $token,
                ];
                [$vst, $vBody] = $this->httpGet(
                    'https://api.github.com/repos/' . $repo . '/contents/server/VERSION?ref=' . rawurlencode($branch),
                    $verHeaders,
                    6
                );
                if ($vst === 200) {
                    $remoteVer = ltrim(trim($vBody), 'vV');
                }
            } else {
                [$vst, $vBody] = $this->httpGet(
                    'https://raw.githubusercontent.com/' . $repo . '/' . rawurlencode($branch) . '/server/VERSION?t=' . time(),
                    ['User-Agent: LevalsBoard-PanelOTA'],
                    6
                );
                if ($vst === 200) {
                    $remoteVer = ltrim(trim($vBody), 'vV');
                }
            }

            $res = [
                'ok' => true,
                'source' => 'github',
                'latest_version' => preg_match('/^\d+\.\d+\.\d+/', $remoteVer) ? $remoteVer : '',
                'latest_commit' => $sha,
                'commit_short' => $sha !== '' ? substr($sha, 0, 7) : '',
                'commit_message' => $msg,
                'commit_date' => $date,
                'needs_token' => false,
                'error' => null,
                'checked_at' => gmdate('c'),
            ];
            try {
                Cache::put($cacheKey, $res, 300);
            } catch (Throwable) {
            }
            return $res;
        }

        // Dự phòng: đọc từ kho git cục bộ nếu có quyền truy cập và tiến trình hiện tại cho phép exec
        if (self::shellUsable() && ($localGit = $this->findLocalGitRepo($repo))) {
            @exec('timeout 25 git -C ' . escapeshellarg($localGit) . ' fetch -q origin ' . escapeshellarg($branch) . ' 2>/dev/null');
            $sha = trim($this->execCapture('git -C ' . escapeshellarg($localGit) . ' rev-parse ' . escapeshellarg("origin/$branch") . ' 2>/dev/null'));
            if (preg_match('/^[0-9a-f]{40}$/iD', $sha)) {
                $ver = trim($this->execCapture('git -C ' . escapeshellarg($localGit) . ' show ' . escapeshellarg("origin/$branch:server/VERSION") . ' 2>/dev/null'));
                $msg = trim($this->execCapture('git -C ' . escapeshellarg($localGit) . ' log -1 --format=%s ' . escapeshellarg($sha) . ' 2>/dev/null'));
                $date = trim($this->execCapture('git -C ' . escapeshellarg($localGit) . ' log -1 --format=%cI ' . escapeshellarg($sha) . ' 2>/dev/null'));
                $res = [
                    'ok' => true,
                    'source' => 'local_git',
                    'latest_version' => ltrim($ver, 'vV'),
                    'latest_commit' => $sha,
                    'commit_short' => substr($sha, 0, 7),
                    'commit_message' => $msg,
                    'commit_date' => $date,
                    'needs_token' => false,
                    'error' => null,
                    'checked_at' => gmdate('c'),
                ];
                try {
                    Cache::put($cacheKey, $res, 180);
                } catch (Throwable) {
                }
                return $res;
            }
        }

        $needsToken = in_array($st, [401, 403, 404], true) && $meta['edition'] === 'levals-vpn' && $token === '';
        return [
            'ok' => false,
            'source' => 'none',
            'latest_version' => '',
            'latest_commit' => '',
            'commit_short' => '',
            'commit_message' => '',
            'commit_date' => '',
            'needs_token' => $needsToken,
            'error' => $needsToken
                ? 'Kho ' . $repo . ' là kho riêng tư — hãy dán GitHub Read Token (Fine-grained PAT quyền Contents: Read-only) bên dưới để kích hoạt cập nhật PanelOTA trực tiếp.'
                : ('Không kiểm tra được bản mới trên GitHub (HTTP ' . $st . ').'),
            'checked_at' => gmdate('c'),
        ];
    }

    /**
     * Toàn bộ thông tin trạng thái PanelOTA trả về cho giao diện Quản trị.
     */
    public function getOverview(bool $forceCheck = false): array
    {
        $curVer = $this->currentVersion();
        $meta = $this->resolveTargetRepo();
        $remote = $this->checkRemote($forceCheck);
        $installed = $this->readJson($this->installedMetaPath()) ?: [];
        $curCommit = (string)($installed['commit'] ?? '');
        if ($curCommit === '' && ($lg = $this->findLocalGitRepo($meta['repo']))) {
            $head = $this->readGitHeadPurePhp($lg);
            if ($head === '' && self::shellUsable()) {
                $head = trim($this->execCapture('git -C ' . escapeshellarg($lg) . ' rev-parse HEAD 2>/dev/null'));
            }
            if (preg_match('/^[0-9a-f]{40}$/iD', $head)) {
                $curCommit = $head;
            }
        }

        $latestVer = (string)($remote['latest_version'] ?? '');
        $latestCommit = (string)($remote['latest_commit'] ?? '');
        $hasUpdate = false;
        if ($latestVer !== '' && version_compare($latestVer, $curVer, '>')) {
            $hasUpdate = true;
        } elseif ($latestVer === $curVer && $latestCommit !== '' && $curCommit !== '' && $latestCommit !== $curCommit) {
            $hasUpdate = true;
        }

        $freeBytes = @disk_free_space(base_path());

        return [
            'edition' => $meta['edition'],
            'repo' => $meta['repo'],
            'branch' => $meta['branch'],
            'has_token' => $meta['has_token'],
            'http_mode' => strtolower((string)env('VPN_HTTP', 'fpm')),
            'writable' => is_writable(base_path()) && is_writable(app_path()),
            'free_mb' => is_numeric($freeBytes) ? (int)round($freeBytes / 1048576) : null,
            'current_version' => $curVer,
            'current_commit' => $curCommit !== '' ? substr($curCommit, 0, 7) : '',
            'remote' => $remote,
            'has_update' => $hasUpdate,
            'status' => $this->getStatus(),
            'backups' => $this->listBackups(),
        ];
    }

    /**
     * Đọc trạng thái tiến trình OTA hiện tại (tự phục hồi nếu tiến trình treo quá 5 phút).
     */
    public function getStatus(): array
    {
        $st = $this->readJson($this->statusPath());
        if (!is_array($st) || empty($st['state'])) {
            return [
                'state' => 'idle',
                'mode' => 'update',
                'phase' => 'idle',
                'progress' => 0,
                'downloaded_bytes' => 0,
                'total_bytes' => 0,
                'current_version' => $this->currentVersion(),
                'target_version' => '',
                'message' => '',
                'logs' => [],
                'updated_at' => time(),
            ];
        }
        if (($st['state'] ?? '') === 'running' && is_file($this->pendingPath()) && (time() - (int)(@filemtime($this->pendingPath()) ?: time())) > 60) {
            @unlink($this->pendingPath());
            $st['state'] = 'error';
            $st['phase'] = 'error';
            $st['message'] = 'Tiến trình nền vpn:tick không nhận yêu cầu cập nhật sau 60 giây — kiểm tra Supervisor (levals-vpn) có đang chạy, hoặc cập nhật bằng deploy/autodeploy.sh.';
            $st['updated_at'] = time();
            $this->writeJsonAtomic($this->statusPath(), $st);
        }
        if (($st['state'] ?? '') === 'running') {
            $updatedAt = (int)($st['updated_at'] ?? 0);
            if ($updatedAt > 0 && (time() - $updatedAt) > self::STALE_RUNNING_SEC) {
                $st['state'] = 'error';
                $st['phase'] = 'error';
                $st['message'] = 'Tiến trình cập nhật trước đó đã quá thời gian chờ — bạn có thể bấm thử lại.';
                $st['updated_at'] = time();
                $this->writeJsonAtomic($this->statusPath(), $st);
            }
        }
        $st['live_version'] = $this->currentVersion();
        return $st;
    }

    /**
     * Danh sách các bản sao lưu tự động có thể khôi phục (1-Click Rollback).
     */
    public function listBackups(): array
    {
        $files = glob($this->backupDir() . '/backup-*.tar.gz') ?: [];
        usort($files, static fn(string $a, string $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
        $out = [];
        foreach (array_slice($files, 0, self::MAX_BACKUPS) as $f) {
            $base = basename($f);
            $ver = '';
            if (preg_match('/^backup-v([0-9A-Za-z._-]+)-\d+/', $base, $m)) {
                $ver = $m[1];
            }
            $out[] = [
                'id' => $base,
                'version' => $ver ?: 'snapshot',
                'size_mb' => round((@filesize($f) ?: 0) / 1048576, 1),
                'created_at' => gmdate('c', @filemtime($f) ?: time()),
            ];
        }
        return $out;
    }

    /**
     * Khởi chạy tiến trình cập nhật Panel ở nền (`artisan panel:ota-run`).
     */
    public function startUpdate(bool $force = false): array
    {
        $this->assertCanRunOta();
        $remote = $this->checkRemote(true);
        if (empty($remote['ok'])) {
            throw new RuntimeException((string)($remote['error'] ?? 'Không kiểm tra được phiên bản mới từ kho phát hành.'));
        }
        $curVer = $this->currentVersion();
        $targetVer = (string)($remote['latest_version'] ?: $curVer);
        $targetCommit = (string)($remote['latest_commit'] ?? '');

        $installed = $this->readJson($this->installedMetaPath()) ?: [];
        if (
            !$force
            && $latestEq = ($targetVer !== '' && version_compare($curVer, $targetVer, '>='))
            && ($targetCommit === '' || ($installed['commit'] ?? '') === $targetCommit)
        ) {
            throw new RuntimeException("Panel đang ở phiên bản mới nhất (v{$curVer}). Bật tuỳ chọn cài đè nếu muốn đồng bộ lại.");
        }

        $init = [
            'state' => 'running',
            'mode' => 'update',
            'phase' => 'preparing',
            'progress' => 4,
            'downloaded_bytes' => 0,
            'total_bytes' => 0,
            'current_version' => $curVer,
            'target_version' => $targetVer,
            'target_commit' => $targetCommit !== '' ? substr($targetCommit, 0, 7) : '',
            'message' => "Đang khởi tạo tiến trình cập nhật Levals PanelOTA™ lên v{$targetVer}…",
            'logs' => [
                '[' . date('H:i:s') . "] Khởi chạy cập nhật Panel v{$curVer} → v{$targetVer}" . ($targetCommit !== '' ? ' (' . substr($targetCommit, 0, 7) . ')' : ''),
            ],
            'started_at' => time(),
            'updated_at' => time(),
        ];
        $this->writeJsonAtomic($this->statusPath(), $init);
        $this->spawnBackgroundWorker(['--mode=update', $force ? '--force' : '']);

        return $init;
    }

    /**
     * Khởi chạy tiến trình khôi phục (Rollback) từ một bản sao lưu đã lưu.
     */
    public function startRollback(string $backupId): array
    {
        $this->assertCanRunOta();
        $cleanId = basename(trim($backupId));
        if (!preg_match('/^backup-[A-Za-z0-9._-]+\.tar\.gz$/D', $cleanId)) {
            throw new RuntimeException('Mã bản sao lưu không hợp lệ.');
        }
        $file = $this->backupDir() . '/' . $cleanId;
        if (!is_file($file)) {
            throw new RuntimeException('Không tìm thấy tệp sao lưu này trên máy chủ.');
        }
        $targetVer = 'backup';
        if (preg_match('/^backup-v([0-9A-Za-z._-]+)-\d+/', $cleanId, $m)) {
            $targetVer = $m[1];
        }
        $curVer = $this->currentVersion();
        $init = [
            'state' => 'running',
            'mode' => 'rollback',
            'phase' => 'preparing',
            'progress' => 5,
            'downloaded_bytes' => 0,
            'total_bytes' => 0,
            'current_version' => $curVer,
            'target_version' => $targetVer,
            'target_commit' => '',
            'message' => "Đang chuẩn bị khôi phục Panel về bản v{$targetVer}…",
            'logs' => [
                '[' . date('H:i:s') . "] Bắt đầu khôi phục (Rollback) từ gói {$cleanId}",
            ],
            'started_at' => time(),
            'updated_at' => time(),
        ];
        $this->writeJsonAtomic($this->statusPath(), $init);
        $this->spawnBackgroundWorker(['--mode=rollback', '--backup=' . $cleanId]);

        return $init;
    }

    private function assertCanRunOta(): void
    {
        $cur = $this->getStatus();
        if (($cur['state'] ?? '') === 'running') {
            throw new RuntimeException('Đang có một tiến trình cập nhật PanelOTA khác chạy — vui lòng chờ hoàn tất.');
        }
        if (!is_writable(base_path()) || !is_writable(app_path())) {
            throw new RuntimeException('Thư mục mã nguồn Panel (' . base_path() . ') chưa cấp quyền ghi cho tiến trình web — hãy chạy chown -R www:www (hoặc www-data:www-data) một lần.');
        }
        $free = @disk_free_space(base_path());
        if (is_numeric($free) && $free < 150 * 1048576) {
            throw new RuntimeException('Dung lượng ổ đĩa trống dưới 150 MB — hãy dọn bớt dung lượng trước khi cập nhật.');
        }
    }

    /**
     * Xác định lệnh PHP CLI thực thi được trên cả FrankenPHP lẫn PHP-FPM hệ thống (aaPanel / Ubuntu / Docker).
     *
     * @return string[]
     */
    public function resolvePhpCliCommand(): array
    {
        $parentBin = dirname(base_path()) . '/bin/frankenphp';
        if (is_executable($parentBin)) {
            return [$parentBin, 'php-cli'];
        }
        $localBin = base_path('frankenphp');
        if (is_executable($localBin)) {
            return [$localBin, 'php-cli'];
        }
        if (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && !str_contains(PHP_BINARY, 'php-fpm')) {
            if (str_contains(basename(PHP_BINARY), 'frankenphp')) {
                return [PHP_BINARY, 'php-cli'];
            }
            return [PHP_BINARY];
        }
        foreach ([
            '/www/server/php/84/bin/php',
            '/www/server/php/83/bin/php',
            '/www/server/php/82/bin/php',
            '/usr/local/bin/php',
            '/usr/bin/php8.4',
            '/usr/bin/php8.3',
            '/usr/bin/php8.2',
            '/usr/bin/php',
        ] as $cand) {
            if (is_executable($cand)) {
                return [$cand];
            }
        }
        return ['php'];
    }

    /** `exec` có dùng được không (aaPanel gia cố thường tắt `exec` cho tiến trình web — xem README). */
    public static function shellUsable(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }
        $disabled = array_map('trim', explode(',', strtolower((string)ini_get('disable_functions'))));
        return !in_array('exec', $disabled, true);
    }

    /** Chạy lệnh và thu toàn bộ stdout an toàn qua `exec` (không bao giờ gọi `shell_exec` vốn thường bị aaPanel tắt). */
    private function execCapture(string $cmd): string
    {
        if (!self::shellUsable()) {
            return '';
        }
        $out = [];
        $rc = 0;
        @exec($cmd, $out, $rc);
        return $rc === 0 ? implode("\n", $out) : '';
    }

    /** Đọc mã SHA commit hiện tại từ `.git/HEAD` bằng PHP thuần (chạy được cả khi PHP-FPM tắt `exec`). */
    private function readGitHeadPurePhp(string $repoDir): string
    {
        $headRaw = trim((string)@file_get_contents($repoDir . '/.git/HEAD'));
        if ($headRaw === '') {
            return '';
        }
        if (preg_match('/^[0-9a-f]{40}$/iD', $headRaw)) {
            return strtolower($headRaw);
        }
        if (str_starts_with($headRaw, 'ref:')) {
            $ref = trim(substr($headRaw, 4));
            if ($ref !== '' && !str_contains($ref, '..')) {
                $refFile = $repoDir . '/.git/' . ltrim($ref, '/');
                $sha = trim((string)@file_get_contents($refFile));
                if (preg_match('/^[0-9a-f]{40}$/iD', $sha)) {
                    return strtolower($sha);
                }
                $packed = (string)@file_get_contents($repoDir . '/.git/packed-refs');
                if ($packed !== '') {
                    foreach (explode("\n", $packed) as $line) {
                        $line = trim($line);
                        if ($line === '' || $line[0] === '#' || $line[0] === '^') {
                            continue;
                        }
                        $parts = preg_split('/\s+/', $line, 2);
                        if (count($parts) === 2 && $parts[1] === $ref && preg_match('/^[0-9a-f]{40}$/iD', $parts[0])) {
                            return strtolower($parts[0]);
                        }
                    }
                }
            }
        }
        return '';
    }

    private function pendingPath(): string
    {
        return $this->otaDir() . '/pending.json';
    }

    /**
     * Gọi từ vòng `vpn:tick` (tiến trình CLI do Supervisor chạy, thường KHÔNG bị disable_functions của web):
     * nhận yêu cầu cập nhật mà tiến trình web không tự khởi chạy được vì `exec` bị tắt.
     */
    public function dispatchPending(): bool
    {
        $p = $this->pendingPath();
        if (!is_file($p)) {
            return false;
        }
        $req = $this->readJson($p) ?: [];
        @unlink($p);
        $args = array_values(array_filter((array)($req['args'] ?? []), static fn($a) => is_string($a) && preg_match('/^--(mode=(update|rollback)|force|backup=backup-[A-Za-z0-9._-]+\.tar\.gz)$/D', $a)));
        if (!self::shellUsable()) {
            $st = $this->readJson($this->statusPath()) ?: [];
            $st['state'] = 'error';
            $st['phase'] = 'error';
            $st['message'] = 'Không khởi chạy được PanelOTA: hàm exec bị tắt cả ở tiến trình CLI. Bỏ "exec" khỏi disable_functions của PHP CLI, hoặc cập nhật bằng deploy/autodeploy.sh.';
            $st['updated_at'] = time();
            $this->writeJsonAtomic($this->statusPath(), $st);
            return false;
        }
        $this->appendLog('Tiến trình nền vpn:tick đã nhận yêu cầu và khởi chạy cập nhật.');
        $this->spawnBackgroundWorker($args);
        return true;
    }

    private function appendLog(string $line): void
    {
        $st = $this->readJson($this->statusPath());
        if (!is_array($st)) {
            return;
        }
        $st['logs'] = array_slice(array_merge((array)($st['logs'] ?? []), ['[' . date('H:i:s') . '] ' . $line]), -200);
        $st['updated_at'] = time();
        $this->writeJsonAtomic($this->statusPath(), $st);
    }

    private function spawnBackgroundWorker(array $extraArgs): void
    {
        if (!self::shellUsable()) {
            // Tiến trình web bị tắt exec (cấu hình aaPanel gia cố) → giao cho vpn:tick (CLI) khởi chạy trong ≤ 5 giây.
            $this->writeJsonAtomic($this->pendingPath(), ['args' => array_values(array_filter($extraArgs, static fn($a) => $a !== '')), 'at' => time()]);
            $this->appendLog('Tiến trình web không có quyền exec — đã chuyển yêu cầu cho tiến trình nền vpn:tick.');
            return;
        }
        $phpCmd = array_map('escapeshellarg', $this->resolvePhpCliCommand());
        $artisan = escapeshellarg(base_path('artisan'));
        $args = implode(' ', array_map('escapeshellarg', array_values(array_filter($extraArgs, static fn($a) => $a !== ''))));
        $logFile = escapeshellarg(storage_path('logs/panel-ota.log'));
        $cmd = 'nohup ' . implode(' ', $phpCmd) . " {$artisan} panel:ota-run {$args} >> {$logFile} 2>&1 </dev/null &";
        @exec($cmd);
    }

    /**
     * Thực thi toàn bộ quy trình cập nhật bên trong tiến trình CLI nền độc lập (`artisan panel:ota-run`).
     */
    public function executeCliPipeline(string $mode = 'update', string $backupId = '', bool $force = false): int
    {
        @set_time_limit(900);
        @ignore_user_abort(true);

        $lockFp = @fopen($this->lockPath(), 'c+');
        if (!$lockFp || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
            return 0;
        }

        try {
            if ($mode === 'rollback') {
                $this->runRollbackPipeline($backupId);
            } else {
                $this->runUpdatePipeline($force);
            }
            return 0;
        } catch (Throwable $e) {
            $this->updateProgress('error', 'error', null, 'Lỗi PanelOTA: ' . $e->getMessage(), true);
            return 1;
        } finally {
            @flock($lockFp, LOCK_UN);
            @fclose($lockFp);
        }
    }

    private function runUpdatePipeline(bool $force): void
    {
        $meta = $this->resolveTargetRepo();
        $repo = $meta['repo'];
        $branch = $meta['branch'];
        $token = $this->resolveGithubToken();
        $curVer = $this->currentVersion();

        $this->updateProgress('running', 'preparing', 8, "Đang kiểm tra thông tin gói phát hành {$repo}@{$branch}…", true);
        $remote = $this->checkRemote(true);
        if (empty($remote['ok'])) {
            throw new RuntimeException((string)($remote['error'] ?? 'Không lấy được thông tin bản mới từ kho phát hành.'));
        }
        $targetVer = (string)($remote['latest_version'] ?: $curVer);
        $targetCommit = (string)($remote['latest_commit'] ?? '');

        $workDir = $this->otaDir() . '/staging-' . getmypid();
        $tarPath = $workDir . '/release.tar.gz';
        $extractDir = $workDir . '/extracted';
        @mkdir($extractDir, 0750, true);

        try {
            // Giai đoạn 2 (12% → 52%): Tải gói mã nguồn
            if (($remote['source'] ?? '') === 'github') {
                $dlUrl = $token !== ''
                    ? ('https://api.github.com/repos/' . $repo . '/tarball/' . rawurlencode($branch))
                    : ('https://codeload.github.com/' . $repo . '/tar.gz/refs/heads/' . rawurlencode($branch));
                $this->updateProgress('running', 'downloading', 12, "Đang tải gói cập nhật v{$targetVer} từ GitHub…", true);
                $this->downloadTarballWithProgress($dlUrl, $tarPath, $token, $targetVer);
            } elseif ($localGit = $this->findLocalGitRepo($repo)) {
                $this->updateProgress('running', 'downloading', 20, "Đang đóng gói bản mới từ kho git cục bộ ({$localGit})…", true);
                $rc = 0;
                $out = [];
                @exec(
                    'git -C ' . escapeshellarg($localGit) . ' archive --format=tar.gz -o ' . escapeshellarg($tarPath) . ' ' . escapeshellarg("origin/$branch") . ' 2>&1',
                    $out,
                    $rc
                );
                if ($rc !== 0 || !is_file($tarPath) || filesize($tarPath) < 10240) {
                    throw new RuntimeException('Không xuất được gói cập nhật từ kho git cục bộ: ' . implode(' ', $out));
                }
                $sz = (int)filesize($tarPath);
                $this->updateProgress('running', 'downloading', 52, sprintf('Đã chuẩn bị gói cập nhật (%.1f MiB).', $sz / 1048576), true, $sz, $sz);
            } else {
                throw new RuntimeException('Không có nguồn tải gói cập nhật hợp lệ.');
            }

            // Giai đoạn 3 (52% → 62%): Giải nén & kiểm tra cú pháp PHP
            $this->updateProgress('running', 'preparing', 55, 'Đang giải nén và kiểm tra tính toàn vẹn mã nguồn…', true);
            $this->extractTarGz($tarPath, $extractDir);
            $stagedServer = $this->locateExtractedServerDir($extractDir);
            if ($stagedServer === null || !is_file($stagedServer . '/artisan') || !is_dir($stagedServer . '/app')) {
                throw new RuntimeException('Gói tải về không chứa cấu trúc thư mục server/ hợp lệ.');
            }
            $stagedVer = is_file($stagedServer . '/VERSION') ? ltrim(trim((string)file_get_contents($stagedServer . '/VERSION')), 'vV') : $targetVer;
            if ($stagedVer !== '') {
                $targetVer = $stagedVer;
            }
            $this->verifyPhpSyntax($stagedServer);
            $this->updateProgress('running', 'preparing', 62, "Đã xác thực cú pháp PHP hợp lệ cho gói v{$targetVer}.", true);

            // Giai đoạn 4 (62% → 72%): Tạo bản sao lưu tự động trước khi ghi đè
            $this->updateProgress('running', 'backing_up', 64, "Đang sao lưu bản hiện tại (v{$curVer}) để bảo vệ an toàn…", true);
            $backupPath = $this->createSnapshotBackup($curVer);
            $this->updateProgress('running', 'backing_up', 72, 'Đã tạo bản sao lưu ' . basename($backupPath) . '.', true);

            $prevLockHash = @md5_file(base_path('composer.lock')) ?: '';

            // Giai đoạn 5 (72% → 86%): Đồng bộ mã nguồn nguyên tử, không rớt tài nguyên tĩnh
            $this->updateProgress('running', 'syncing', 75, "Đang đồng bộ mã nguồn và giao diện v{$targetVer}…", true);
            try {
                $this->syncServerTree($stagedServer, base_path());
            } catch (Throwable $syncErr) {
                $this->updateProgress('running', 'backing_up', 78, 'Đồng bộ gặp lỗi — đang tự động khôi phục từ bản sao lưu…', true);
                $this->restoreSnapshotBackup($backupPath);
                throw $syncErr;
            }
            $this->updateProgress('running', 'syncing', 85, 'Đã đồng bộ xong tệp hệ thống và tài nguyên giao diện.', true);

            // Dọn trực tiếp bootstrap/cache/*.php bằng PHP thuần trước khi gọi artisan subprocess
            // (tránh lỗi crash sớm nếu bản cũ từng lưu cache ServiceProvider/Config không còn tồn tại).
            $this->clearBootstrapCacheFiles();

            // Giai đoạn 6 (86% → 95%): Composer (nếu đổi lock) + Migrate CSDL + Dọn cache
            $newLockHash = @md5_file(base_path('composer.lock')) ?: '';
            if ($newLockHash !== '' && $newLockHash !== $prevLockHash) {
                $this->updateProgress('running', 'migrating', 87, 'Phát hiện thay đổi thư viện PHP — đang chạy Composer…', true);
                $this->runComposerIfAvailable();
                $this->clearBootstrapCacheFiles();
            }

            $this->updateProgress('running', 'migrating', 90, 'Đang cập nhật cấu trúc CSDL (migrate) và làm mới bộ đệm…', true);
            $this->runArtisanSubprocess(['package:discover', '--ansi']);
            $this->runArtisanSubprocess(['migrate', '--force', '--no-interaction']);
            $this->runArtisanSubprocess(['config:clear']);
            $this->runArtisanSubprocess(['view:clear']);

            // Kiểm tra khởi động thực tế sau cập nhật; nếu lỗi cú pháp/provider → tự động lùi bản ngay!
            $this->updateProgress('running', 'migrating', 95, 'Đang kiểm tra sức khoẻ khởi động ứng dụng…', true);
            if (!$this->verifyBootHealth()) {
                $this->updateProgress('running', 'backing_up', 96, 'Kiểm tra khởi động thất bại — đang tự động khôi phục bản cũ…', true);
                $this->restoreSnapshotBackup($backupPath);
                $this->clearBootstrapCacheFiles();
                throw new RuntimeException('Bản cập nhật mới không vượt qua kiểm tra khởi động — hệ thống đã tự động khôi phục an toàn về v' . $curVer . '.');
            }

            $this->writeJsonAtomic($this->installedMetaPath(), [
                'version' => $targetVer,
                'commit' => $targetCommit,
                'updated_at' => gmdate('c'),
                'locked_against' => '',
            ]);
            try {
                Cache::forget(self::REMOTE_CACHE_KEY);
            } catch (Throwable) {
            }

            // Giai đoạn 7 (96% → 100%): Khởi động lại tiến trình nền (Octane / Horizon / WebSocket)
            $this->updateProgress('running', 'restarting', 98, 'Đang nạp nóng dịch vụ nền (Octane / Horizon / WebSocket)…', true);
            $this->writeDoneStatus('update', $curVer, $targetVer, $targetCommit);
            usleep(600000);
            $this->reloadBackgroundDaemons();
        } finally {
            $this->removeDirRecursive($workDir);
        }
    }

    private function runRollbackPipeline(string $backupId): void
    {
        $cleanId = basename(trim($backupId));
        $backupPath = $this->backupDir() . '/' . $cleanId;
        if (!is_file($backupPath)) {
            throw new RuntimeException('Không tìm thấy tệp sao lưu: ' . $cleanId);
        }
        $curVer = $this->currentVersion();
        $targetVer = 'snapshot';
        if (preg_match('/^backup-v([0-9A-Za-z._-]+)-\d+/', $cleanId, $m)) {
            $targetVer = $m[1];
        }

        $this->updateProgress('running', 'backing_up', 25, "Đang giải nén gói sao lưu {$cleanId}…", true);
        $this->restoreSnapshotBackup($backupPath);
        $this->clearBootstrapCacheFiles();

        $this->updateProgress('running', 'migrating', 75, 'Đang làm mới bộ đệm cấu hình và kiểm tra khởi động…', true);
        $this->runArtisanSubprocess(['package:discover', '--ansi']);
        $this->runArtisanSubprocess(['config:clear']);
        $this->runArtisanSubprocess(['view:clear']);

        if (!$this->verifyBootHealth()) {
            throw new RuntimeException('Không kiểm tra được khởi động sau khi giải nén bản sao lưu.');
        }

        $remote = $this->checkRemote(false);
        $restoredVer = $this->currentVersion();
        $this->writeJsonAtomic($this->installedMetaPath(), [
            'version' => $restoredVer,
            'commit' => '',
            'updated_at' => gmdate('c'),
            'locked_against' => (string)($remote['latest_commit'] ?? ''),
        ]);

        $this->updateProgress('running', 'restarting', 96, 'Đang khởi động lại dịch vụ nền…', true);
        $this->writeDoneStatus('rollback', $curVer, $restoredVer ?: $targetVer, '');
        usleep(600000);
        $this->reloadBackgroundDaemons();
    }

    private function writeDoneStatus(string $mode, string $fromVer, string $toVer, string $commit): void
    {
        $st = $this->readJson($this->statusPath()) ?: [];
        $logs = is_array($st['logs'] ?? null) ? $st['logs'] : [];
        $msg = $mode === 'rollback'
            ? "Đã khôi phục Panel thành công về v{$toVer} (100%)."
            : "Đã cập nhật Panel thành công từ v{$fromVer} lên v{$toVer} (100%).";
        $logs[] = '[' . date('H:i:s') . '] ✓ ' . $msg;
        $st = array_merge($st, [
            'state' => 'done',
            'mode' => $mode,
            'phase' => 'done',
            'progress' => 100,
            'target_version' => $toVer,
            'target_commit' => $commit !== '' ? substr($commit, 0, 7) : ($st['target_commit'] ?? ''),
            'message' => $msg,
            'logs' => array_slice($logs, -60),
            'updated_at' => time(),
            'finished_at' => time(),
        ]);
        $this->writeJsonAtomic($this->statusPath(), $st);
    }

    private function downloadTarballWithProgress(string $url, string $destFile, string $token, string $ver): void
    {
        $fp = @fopen($destFile, 'wb');
        if (!$fp) {
            throw new RuntimeException('Không tạo được tệp tạm để tải gói cập nhật.');
        }

        $headers = [
            'User-Agent: LevalsBoard-PanelOTA',
            'Accept: application/vnd.github+json',
        ];
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }

        $lastPct = 12;
        $lastAt = microtime(true);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 6,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => function ($res, $dlTotal, $dlNow) use (&$lastPct, &$lastAt, $ver): int {
                $dlTotal = (int)$dlTotal;
                $dlNow = (int)$dlNow;
                if ($dlNow <= 0) {
                    return 0;
                }
                if ($dlTotal > 0) {
                    $pct = 12 + (int)round(min(1.0, $dlNow / $dlTotal) * 40);
                } else {
                    $est = 25 * 1048576;
                    $pct = 12 + (int)round(min(0.95, $dlNow / $est) * 38);
                }
                $pct = max(12, min(52, $pct));
                $now = microtime(true);
                if (($pct - $lastPct >= 3 && ($now - $lastAt) >= 0.25) || ($now - $lastAt) >= 0.8) {
                    $lastPct = $pct;
                    $lastAt = $now;
                    $label = $dlTotal > 0
                        ? sprintf('Đang tải gói v%s: %.1f / %.1f MiB (%d%%)…', $ver, $dlNow / 1048576, $dlTotal / 1048576, $pct)
                        : sprintf('Đang tải gói v%s: %.1f MiB…', $ver, $dlNow / 1048576);
                    $this->updateProgress('running', 'downloading', $pct, $label, false, $dlNow, $dlTotal);
                }
                return 0;
            },
        ]);

        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        @fclose($fp);

        if ($ok === false || $code < 200 || $code >= 300) {
            @unlink($destFile);
            throw new RuntimeException('Tải gói cập nhật thất bại (HTTP ' . $code . ($err !== '' ? ': ' . $err : '') . ').');
        }
        $size = (int)(@filesize($destFile) ?: 0);
        if ($size < 50 * 1024) {
            @unlink($destFile);
            throw new RuntimeException('Kích thước gói cập nhật tải về bất thường (' . $size . ' byte).');
        }
        $this->updateProgress('running', 'downloading', 52, sprintf('Đã tải xong gói cập nhật (%.1f MiB).', $size / 1048576), true, $size, $size);
    }

    private function extractTarGz(string $tarPath, string $destDir): void
    {
        $rc = 0;
        $out = [];
        @exec('tar -xzf ' . escapeshellarg($tarPath) . ' -C ' . escapeshellarg($destDir) . ' 2>&1', $out, $rc);
        if ($rc === 0) {
            return;
        }
        if (class_exists(\PharData::class)) {
            $phar = new \PharData($tarPath);
            $phar->extractTo($destDir, null, true);
            return;
        }
        throw new RuntimeException('Không giải nén được gói tar.gz: ' . implode(' ', $out));
    }

    private function locateExtractedServerDir(string $extractDir): ?string
    {
        if (is_file($extractDir . '/server/artisan') && is_dir($extractDir . '/server/app')) {
            return $extractDir . '/server';
        }
        if (is_file($extractDir . '/artisan') && is_dir($extractDir . '/app')) {
            return $extractDir;
        }
        foreach (glob($extractDir . '/*', GLOB_ONLYDIR) ?: [] as $sub) {
            if (is_file($sub . '/server/artisan') && is_dir($sub . '/server/app')) {
                return $sub . '/server';
            }
            if (is_file($sub . '/artisan') && is_dir($sub . '/app')) {
                return $sub;
            }
        }
        return null;
    }

    private function verifyPhpSyntax(string $stagedServer): void
    {
        $php = implode(' ', array_map('escapeshellarg', $this->resolvePhpCliCommand()));
        $critical = [
            $stagedServer . '/vpn.php',
            $stagedServer . '/app/Core/core.php',
            $stagedServer . '/app/Core/kernel.php',
            $stagedServer . '/app/Core/Legacy/proxy.php',
        ];
        foreach ($critical as $f) {
            if (!is_file($f)) {
                continue;
            }
            $out = [];
            $rc = 0;
            @exec($php . ' -l ' . escapeshellarg($f) . ' 2>&1', $out, $rc);
            if ($rc !== 0) {
                throw new RuntimeException('Phát hiện lỗi cú pháp PHP trong gói tải về (' . basename($f) . '): ' . implode(' ', $out));
            }
        }
    }

    private function createSnapshotBackup(string $ver): string
    {
        $safeVer = preg_replace('/[^0-9A-Za-z._-]/', '', $ver) ?: '0.0.0';
        $name = 'backup-v' . $safeVer . '-' . date('Ymd_His') . '.tar.gz';
        $dest = $this->backupDir() . '/' . $name;

        $cmd = 'tar -czf ' . escapeshellarg($dest)
            . ' -C ' . escapeshellarg(base_path())
            . ' --exclude=./storage --exclude=./vendor --exclude=./plugins --exclude=./.env --exclude=./.env.* --exclude=./frankenphp --exclude=./node_modules --exclude=./bootstrap/cache/*.php'
            . ' . 2>&1';
        $out = [];
        $rc = 0;
        @exec($cmd, $out, $rc);
        if ($rc !== 0 || !is_file($dest) || (@filesize($dest) ?: 0) < 10240) {
            @unlink($dest);
            throw new RuntimeException('Không tạo được bản sao lưu an toàn trước khi cập nhật: ' . implode(' ', $out));
        }

        // Giữ tối đa MAX_BACKUPS bản gần nhất
        $all = glob($this->backupDir() . '/backup-*.tar.gz') ?: [];
        usort($all, static fn(string $a, string $b) => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
        foreach (array_slice($all, self::MAX_BACKUPS) as $old) {
            @unlink($old);
        }

        return $dest;
    }

    private function restoreSnapshotBackup(string $backupPath): void
    {
        $out = [];
        $rc = 0;
        @exec(
            'tar -xzf ' . escapeshellarg($backupPath) . ' -C ' . escapeshellarg(base_path()) . ' 2>&1',
            $out,
            $rc
        );
        if ($rc !== 0) {
            throw new RuntimeException('Giải nén khôi phục bản sao lưu thất bại: ' . implode(' ', $out));
        }
    }

    /**
     * Đồng bộ cây thư mục `server/` không gây 404 tạm thời cho các chunk JS/CSS đang mở:
     * 1) Chép toàn bộ chunk mới vào `public/assets` trước.
     * 2) Đồng bộ `app`, `routes`, `config`, `database`, `bootstrap`, `resources/spa`, `plugins-core` và các file gốc.
     * 3) Dọn các chunk cũ không còn tồn tại trong bản mới ở `public/assets`.
     */
    private function syncServerTree(string $srcServer, string $dstServer): void
    {
        $hasRsync = trim($this->execCapture('command -v rsync 2>/dev/null')) !== '';

        // 1. Nạp trước các chunk mới trong public/assets (chưa xoá chunk cũ)
        if (is_dir($srcServer . '/public/assets')) {
            @mkdir($dstServer . '/public/assets', 0755, true);
            $this->copyDirContents($srcServer . '/public/assets', $dstServer . '/public/assets', false, $hasRsync);
        }

        // 2. Đồng bộ có xoá file thừa cho các thư mục mã nguồn cốt lõi
        foreach (['app', 'routes', 'resources/spa', 'config', 'database', 'plugins-core'] as $dir) {
            if (is_dir($srcServer . '/' . $dir)) {
                @mkdir($dstServer . '/' . $dir, 0755, true);
                $this->copyDirContents($srcServer . '/' . $dir, $dstServer . '/' . $dir, true, $hasRsync);
            }
        }

        // 3. Đồng bộ không xoá cho bootstrap (giữ bootstrap/cache) và public (ngoài assets)
        if (is_dir($srcServer . '/bootstrap')) {
            $this->copyDirContents($srcServer . '/bootstrap', $dstServer . '/bootstrap', false, $hasRsync, ['cache']);
        }
        if (is_dir($srcServer . '/resources')) {
            $this->copyDirContents($srcServer . '/resources', $dstServer . '/resources', false, $hasRsync, ['spa']);
        }
        if (is_dir($srcServer . '/public')) {
            $this->copyDirContents($srcServer . '/public', $dstServer . '/public', false, $hasRsync, ['assets']);
        }

        // 4. Các tệp lẻ ở gốc server/ (tuyệt đối giữ nguyên .env và frankenphp)
        foreach (['VERSION', 'vpn.php', 'artisan', 'Caddyfile', 'composer.json', 'composer.lock', '.env.example'] as $rootFile) {
            if (is_file($srcServer . '/' . $rootFile)) {
                $tmp = $dstServer . '/.' . $rootFile . '.ota-tmp';
                if (!@copy($srcServer . '/' . $rootFile, $tmp) || !@rename($tmp, $dstServer . '/' . $rootFile)) {
                    @unlink($tmp);
                    if (!@copy($srcServer . '/' . $rootFile, $dstServer . '/' . $rootFile)) {
                        throw new RuntimeException('Không ghi đè được tệp ' . $rootFile);
                    }
                }
                if ($rootFile === 'artisan') {
                    @chmod($dstServer . '/artisan', 0755);
                }
            }
        }

        // 5. Sau khi HTML mới (resources/spa/*.html) đã trỏ sang chunk mới → dọn sạch chunk cũ ở public/assets
        if (is_dir($srcServer . '/public/assets') && is_dir($dstServer . '/public/assets')) {
            $this->copyDirContents($srcServer . '/public/assets', $dstServer . '/public/assets', true, $hasRsync);
        }
    }

    private function copyDirContents(
        string $src,
        string $dst,
        bool $deleteExtra,
        bool $hasRsync,
        array $excludeNames = []
    ): void {
        if ($hasRsync) {
            $cmd = 'rsync -a' . ($deleteExtra ? ' --delete' : '');
            foreach ($excludeNames as $ex) {
                $cmd .= ' --exclude=' . escapeshellarg('/' . $ex);
            }
            $cmd .= ' ' . escapeshellarg(rtrim($src, '/') . '/') . ' ' . escapeshellarg(rtrim($dst, '/') . '/') . ' 2>&1';
            $out = [];
            $rc = 0;
            @exec($cmd, $out, $rc);
            if ($rc === 0) {
                return;
            }
        }

        // Dự phòng thuần PHP nếu môi trường container/minimal không cài rsync
        @mkdir($dst, 0755, true);
        $keep = [];
        foreach (scandir($src) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || in_array($entry, $excludeNames, true)) {
                continue;
            }
            $keep[$entry] = true;
            $sp = $src . '/' . $entry;
            $dp = $dst . '/' . $entry;
            if (is_dir($sp) && !is_link($sp)) {
                $this->copyDirContents($sp, $dp, $deleteExtra, false);
            } else {
                $tmp = $dp . '.ota-tmp-' . getmypid();
                if (@copy($sp, $tmp)) {
                    @rename($tmp, $dp);
                } else {
                    @unlink($tmp);
                    if (!@copy($sp, $dp)) {
                        throw new RuntimeException('Không chép được tệp: ' . $dp);
                    }
                }
            }
        }
        if ($deleteExtra) {
            foreach (scandir($dst) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || isset($keep[$entry]) || in_array($entry, $excludeNames, true)) {
                    continue;
                }
                $dp = $dst . '/' . $entry;
                if (is_dir($dp) && !is_link($dp)) {
                    $this->removeDirRecursive($dp);
                } else {
                    @unlink($dp);
                }
            }
        }
    }

    private function runComposerIfAvailable(): void
    {
        if (!self::shellUsable()) {
            return;
        }
        $php = implode(' ', array_map('escapeshellarg', $this->resolvePhpCliCommand()));
        $composerCmd = '';
        foreach (['/root/composer.phar', '/usr/local/bin/composer', '/usr/bin/composer'] as $cand) {
            if (is_readable($cand)) {
                $composerCmd = str_ends_with($cand, '.phar')
                    ? ($php . ' ' . escapeshellarg($cand))
                    : ($php . ' ' . escapeshellarg($cand));
                break;
            }
        }
        if ($composerCmd === '') {
            $which = trim($this->execCapture('command -v composer 2>/dev/null'));
            if ($which !== '') {
                $composerCmd = escapeshellarg($which);
            }
        }
        if ($composerCmd === '') {
            return;
        }
        $cmd = 'cd ' . escapeshellarg(base_path())
            . ' && COMPOSER_ALLOW_SUPERUSER=1 timeout 300 ' . $composerCmd
            . ' install --no-dev -o -q --no-interaction 2>&1';
        @exec($cmd);
    }

    private function clearBootstrapCacheFiles(): void
    {
        foreach (glob(base_path('bootstrap/cache/*.php')) ?: [] as $cachedPhp) {
            @unlink($cachedPhp);
        }
    }

    private function runArtisanSubprocess(array $artisanArgs): bool
    {
        $php = implode(' ', array_map('escapeshellarg', $this->resolvePhpCliCommand()));
        $art = escapeshellarg(base_path('artisan'));
        $args = implode(' ', array_map('escapeshellarg', $artisanArgs));
        $out = [];
        $rc = 0;
        @exec('cd ' . escapeshellarg(base_path()) . " && timeout 120 {$php} {$art} {$args} 2>&1", $out, $rc);
        return $rc === 0;
    }

    private function verifyBootHealth(): bool
    {
        return $this->runArtisanSubprocess(['--version']);
    }

    /**
     * Nạp lại sạch Octane, Horizon và daemon `vpn.php` (Supervisor / systemd / Docker sẽ tự bật lại ngay lập tức).
     */
    private function reloadBackgroundDaemons(): void
    {
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        $this->runArtisanSubprocess(['horizon:terminate']);
        $this->runArtisanSubprocess(['queue:restart']);

        $srv = base_path();
        $myPid = getmypid();
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $cf) {
            $pid = (int)basename(dirname($cf));
            if ($pid <= 1 || $pid === $myPid) {
                continue;
            }
            $cmd = str_replace("\0", ' ', (string)@file_get_contents($cf));
            if ($cmd !== '' && str_contains($cmd, $srv . '/vpn.php')) {
                if (function_exists('posix_kill')) {
                    @posix_kill($pid, 15);
                } else {
                    @exec("kill -TERM {$pid} 2>/dev/null");
                }
            }
        }
    }

    private function updateProgress(
        string $state,
        string $phase,
        ?int $progress,
        string $message,
        bool $appendLog,
        ?int $downloadedBytes = null,
        ?int $totalBytes = null
    ): void {
        $st = $this->readJson($this->statusPath()) ?: [];
        $st['state'] = $state;
        $st['phase'] = $phase;
        if ($progress !== null) {
            $st['progress'] = max(0, min(100, $progress));
        }
        if ($downloadedBytes !== null) {
            $st['downloaded_bytes'] = max(0, $downloadedBytes);
        }
        if ($totalBytes !== null) {
            $st['total_bytes'] = max(0, $totalBytes);
        }
        $st['message'] = $message;
        $st['updated_at'] = time();
        if ($appendLog) {
            $logs = is_array($st['logs'] ?? null) ? $st['logs'] : [];
            $logs[] = '[' . date('H:i:s') . '] ' . $message;
            $st['logs'] = array_slice($logs, -60);
        }
        $this->writeJsonAtomic($this->statusPath(), $st);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function httpGet(string $url, array $headers, int $timeoutSec): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => $timeoutSec,
            CURLOPT_TIMEOUT => $timeoutSec + 3,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$code, is_string($body) ? $body : ''];
    }

    private function readJson(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private function writeJsonAtomic(string $path, array $data): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $tmp = $path . '.tmp-' . getmypid() . '-' . mt_rand(1000, 9999);
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (@file_put_contents($tmp, $json . "\n") !== false) {
            @chmod($tmp, 0640);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);
                @file_put_contents($path, $json . "\n");
            }
        }
    }

    private function removeDirRecursive(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $p = $dir . '/' . $entry;
            if (is_dir($p) && !is_link($p)) {
                $this->removeDirRecursive($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }
}
