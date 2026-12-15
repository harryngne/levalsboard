<?php

declare(strict_types=1);

namespace App\Services\Plugin;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Trình quản lý vòng đời Plugin tương thích Xboard:
 *  - Quét đồng thời cả hai thư mục `plugins-core/` (tích hợp sẵn, được bảo vệ) và `plugins/` (do người dùng tải lên)
 *  - Tự động nạp lớp PSR-4 cho không gian tên `Plugin\{Studly}\*`
 *  - An toàn với Laravel Octane, cô lập lỗi từng plugin để plugin người dùng hỏng không bao giờ làm sập bảng điều khiển
 *  - Kiểm tra bảo mật nghiêm ngặt khi tải lên gói `.zip` (chống ZipSlip, symlink, thực thi file ngoài thư mục plugin).
 */
class PluginManager
{
    /** Biểu thức chính quy kiểm tra mã plugin chuẩn */
    public const CODE_REGEX = '/^[a-z][a-z0-9_]{1,48}$/';

    /** Giới hạn dung lượng gói .zip tải lên (10 MB) */
    public const MAX_UPLOAD_BYTES = 10485760;

    /** Đánh dấu đã đăng ký SPL autoloader hay chưa */
    private static bool $autoloaderRegistered = false;

    /** Danh sách route của plugin đã nạp trong tiến trình worker hiện tại (tránh nạp trùng trên Octane) */
    private static array $loadedRoutes = [];

    /** Danh sách các đối tượng AbstractPlugin đang chạy trong yêu cầu hiện tại */
    private array $bootedPlugins = [];

    public function __construct(
        protected PluginConfigService $configService,
    ) {
        self::registerAutoloader();
    }

    /**
     * Đăng ký bộ tự động nạp lớp PSR-4 cho namespace `Plugin\{Studly}\*` trỏ tới `plugins-core/{Studly}/` hoặc `plugins/{Studly}/`.
     */
    public static function registerAutoloader(): void
    {
        if (self::$autoloaderRegistered) {
            return;
        }

        spl_autoload_register(static function (string $class): void {
            if (!str_starts_with($class, 'Plugin\\')) {
                return;
            }

            $relative = substr($class, strlen('Plugin\\'));
            $segments = explode('\\', $relative);
            if (count($segments) < 2) {
                return;
            }

            $studly = array_shift($segments);
            if ($studly === '' || !preg_match('/^[A-Za-z][A-Za-z0-9]*$/D', $studly)) {
                return;
            }

            foreach ($segments as $seg) {
                if ($seg === '' || str_contains($seg, '..') || str_contains($seg, '/') || str_contains($seg, "\0")) {
                    return;
                }
            }

            $subPath = implode('/', $segments) . '.php';
            $coreFile = base_path('plugins-core/' . $studly . '/' . $subPath);
            if (is_file($coreFile)) {
                require_once $coreFile;
                return;
            }

            $customFile = base_path('plugins/' . $studly . '/' . $subPath);
            if (is_file($customFile)) {
                require_once $customFile;
            }
        });

        self::$autoloaderRegistered = true;
    }

    /**
     * Kiểm tra mã plugin có hợp lệ hay không.
     */
    public function isValidCode(string $code): bool
    {
        return (bool)preg_match(self::CODE_REGEX, $code);
    }

    /**
     * Kiểm tra plugin có thuộc nhóm tích hợp sẵn trong `plugins-core/` hay không.
     */
    public function isCorePlugin(string $code): bool
    {
        if (!$this->isValidCode($code)) {
            return false;
        }
        return is_dir(base_path('plugins-core/' . Str::studly($code)));
    }

    /**
     * Tìm đường dẫn thư mục gốc của plugin (ưu tiên `plugins-core` trước `plugins`).
     */
    public function getPluginPath(string $code): ?string
    {
        if (!$this->isValidCode($code)) {
            return null;
        }
        $studly = Str::studly($code);
        $coreDir = base_path('plugins-core/' . $studly);
        if (is_dir($coreDir)) {
            return $coreDir;
        }
        $customDir = base_path('plugins/' . $studly);
        if (is_dir($customDir)) {
            return $customDir;
        }
        return null;
    }

    /**
     * Trả về tên lớp chính đầy đủ của plugin (`Plugin\{Studly}\Plugin`).
     */
    public function getPluginClass(string $code): string
    {
        return 'Plugin\\' . Str::studly($code) . '\\Plugin';
    }

    /**
     * Đọc file `config.json` tại một thư mục plugin cụ thể.
     */
    protected function readManifestFromDir(string $dir): ?array
    {
        $manifestFile = rtrim($dir, '/\\') . '/config.json';
        if (!is_file($manifestFile)) {
            return null;
        }
        $content = @file_get_contents($manifestFile);
        if (!is_string($content) || $content === '') {
            return null;
        }
        $json = json_decode($content, true);
        if (!is_array($json)) {
            return null;
        }
        $code = (string)($json['code'] ?? '');
        if (!$this->isValidCode($code)) {
            return null;
        }
        return $json;
    }

    /**
     * Quét toàn bộ hai thư mục `plugins-core` và `plugins` để thu thập danh sách plugin trên đĩa.
     *
     * @return array<string, array{manifest: array, path: string, is_core: bool}>
     */
    protected function discoverOnDisk(): array
    {
        $discovered = [];
        $sources = [
            [base_path('plugins-core'), true],
            [base_path('plugins'), false],
        ];

        foreach ($sources as [$root, $isCore]) {
            if (!is_dir($root)) {
                continue;
            }
            $entries = @scandir($root) ?: [];
            sort($entries);
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                    continue;
                }
                $dir = $root . '/' . $entry;
                if (!is_dir($dir) || is_link($dir)) {
                    continue;
                }
                $manifest = $this->readManifestFromDir($dir);
                if ($manifest === null) {
                    continue;
                }
                $code = (string)$manifest['code'];
                // Nếu trùng mã giữa plugins-core và plugins thì luôn giữ bản plugins-core để đảm bảo an toàn
                if (isset($discovered[$code])) {
                    continue;
                }
                $discovered[$code] = [
                    'manifest' => $manifest,
                    'path' => $dir,
                    'is_core' => $isCore,
                ];
            }
        }

        return $discovered;
    }

    /**
     * Lấy danh sách bản ghi đã cài đặt trong bảng `v2_plugins` (trả mảng rỗng nếu chưa chạy migrate).
     *
     * @return array<string, object>
     */
    protected function fetchInstalledMap(): array
    {
        try {
            if (!Schema::hasTable('v2_plugins')) {
                return [];
            }
            $rows = DB::table('v2_plugins')->get();
            $map = [];
            foreach ($rows as $row) {
                $map[(string)$row->code] = $row;
            }
            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Liệt kê toàn bộ plugin hiện có kèm trạng thái cài đặt, phiên bản, README và lược đồ cấu hình.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAll(?string $type = null): array
    {
        $onDisk = $this->discoverOnDisk();
        $installedMap = $this->fetchInstalledMap();
        $filterType = $type !== null ? strtolower(trim($type)) : '';

        $list = [];
        foreach ($onDisk as $code => $info) {
            $manifest = $info['manifest'];
            $path = $info['path'];
            $isCore = $info['is_core'];
            $dbRow = $installedMap[$code] ?? null;

            $pluginType = strtolower((string)($manifest['type'] ?? ($dbRow->type ?? 'feature')));
            if ($filterType !== '' && $pluginType !== $filterType) {
                continue;
            }

            $localVersion = (string)($manifest['version'] ?? '1.0.0');
            $installedVersion = $dbRow ? (string)$dbRow->version : $localVersion;
            $isInstalled = $dbRow !== null;
            $isEnabled = $dbRow ? (bool)$dbRow->is_enabled : false;
            $needUpgrade = $isInstalled && version_compare($localVersion, $installedVersion, '>');

            $readmePath = $path . '/README.md';
            $readme = is_file($readmePath) ? (string)@file_get_contents($readmePath) : '';

            $configSchema = $this->configService->getSchemaWithValues(
                $code,
                $manifest,
                $dbRow ? ($dbRow->config ?? null) : null
            );

            $configValues = [];
            foreach ($configSchema as $cfgKey => $cfgItem) {
                $configValues[$cfgKey] = $cfgItem['value'] ?? null;
            }

            $bundledThemes = $this->scanBundledThemes($path, $localVersion);

            $list[] = [
                'code' => $code,
                'name' => (string)($manifest['name'] ?? $code),
                'version' => $installedVersion,
                'local_version' => $localVersion,
                'latest_version' => $localVersion,
                'description' => (string)($manifest['description'] ?? ''),
                'author' => (string)($manifest['author'] ?? ''),
                'url' => (string)($manifest['url'] ?? ''),
                'type' => $pluginType,
                'source' => $isCore ? 'plugins-core' : 'plugins',
                'dir' => $isCore ? 'plugins-core' : 'plugins',
                'requires' => $manifest['requires'] ?? [],
                'is_core' => $isCore,
                'is_installed' => $isInstalled,
                'is_enabled' => $isEnabled,
                'is_protected' => $isCore,
                'can_be_deleted' => !$isCore && !$isEnabled,
                'need_upgrade' => $needUpgrade,
                'installed_at' => $dbRow->installed_at ?? null,
                'config' => $configSchema,
                'values' => $configValues,
                'readme' => $readme,
                'themes_count' => count($bundledThemes),
                'themes' => $bundledThemes,
            ];
        }

        return $list;
    }

    /**
     * Quét danh sách gói giao diện đính kèm bên trong thư mục `themes/` của một plugin.
     *
     * @return array<int, array{code: string, name: string, version: string}>
     */
    protected function scanBundledThemes(string $pluginPath, string $fallbackVersion = '1.0.0'): array
    {
        $themesDir = rtrim($pluginPath, '/\\') . '/themes';
        if (!is_dir($themesDir) || is_link($themesDir)) {
            return [];
        }

        $bundled = [];
        $entries = @scandir($themesDir) ?: [];
        sort($entries);

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue;
            }
            $tDir = $themesDir . '/' . $entry;
            if (!is_dir($tDir) || is_link($tDir) || !is_file($tDir . '/config.json')) {
                continue;
            }
            $raw = @file_get_contents($tDir . '/config.json');
            $json = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
            if (!is_array($json)) {
                continue;
            }
            $tCode = strtolower(trim((string)($json['code'] ?? $entry)));
            $tCode = preg_replace('/[^a-z0-9_-]/', '', $tCode) ?? '';
            if ($tCode === '') {
                continue;
            }
            $bundled[] = [
                'code' => $tCode,
                'name' => (string)($json['name'] ?? Str::headline($tCode)),
                'version' => (string)($json['version'] ?? $fallbackVersion),
            ];
        }

        return $bundled;
    }

    /**
     * Lấy thông tin chi tiết của một plugin theo mã code.
     *
     * @return array<string, mixed>|null
     */
    public function findPluginInfo(string $code): ?array
    {
        foreach ($this->listAll() as $item) {
            if ($item['code'] === $code) {
                return $item;
            }
        }
        return null;
    }

    /**
     * Khởi tạo đối tượng lớp Plugin kèm đường dẫn gốc và cấu hình đã giải mã.
     */
    public function resolvePluginInstance(string $code, ?string $path = null, ?array $manifest = null, mixed $rawDbConfig = null): AbstractPlugin
    {
        self::registerAutoloader();

        $path ??= $this->getPluginPath($code);
        if ($path === null) {
            throw new RuntimeException("Không tìm thấy thư mục của plugin '{$code}'.");
        }

        $pluginFile = $path . '/Plugin.php';
        if (!is_file($pluginFile)) {
            throw new RuntimeException("Plugin '{$code}' thiếu tệp Plugin.php.");
        }

        require_once $pluginFile;
        $class = $this->getPluginClass($code);
        if (!class_exists($class)) {
            throw new RuntimeException("Không tìm thấy lớp '{$class}' trong Plugin.php.");
        }

        $instance = new $class($code);
        if (!$instance instanceof AbstractPlugin) {
            throw new RuntimeException("Lớp '{$class}' phải kế thừa App\\Services\\Plugin\\AbstractPlugin.");
        }

        $instance->setBasePath($path);
        $resolvedConfig = $this->configService->getResolvedValues($code, $manifest, $rawDbConfig);
        $instance->setConfig($resolvedConfig);

        return $instance;
    }

    /**
     * Nạp thư mục giao diện Blade của plugin (nếu có `resources/views` hoặc `views`).
     */
    protected function loadViews(string $code, string $path): void
    {
        foreach ([$path . '/resources/views', $path . '/views'] as $viewDir) {
            if (is_dir($viewDir)) {
                View::addNamespace('plugin_' . $code, $viewDir);
                View::addNamespace(Str::studly($code), $viewDir);
                break;
            }
        }
    }

    /**
     * Nạp tệp định tuyến riêng của plugin (chỉ nạp một lần duy nhất trên mỗi worker Octane).
     */
    protected function loadRoutes(string $code, string $path): void
    {
        if (isset(self::$loadedRoutes[$code])) {
            return;
        }
        self::$loadedRoutes[$code] = true;

        foreach ([$path . '/routes/api.php', $path . '/routes/web.php'] as $routeFile) {
            if (is_file($routeFile)) {
                require $routeFile;
            }
        }
    }

    /**
     * Chạy các tệp migration riêng bên trong thư mục `database/migrations` của plugin (nếu có).
     */
    protected function runPluginMigrations(string $path, bool $rollback = false): void
    {
        $migrationDir = $path . '/database/migrations';
        if (!is_dir($migrationDir)) {
            return;
        }
        $relPath = ltrim(str_replace(base_path(), '', $migrationDir), '/\\');
        if ($relPath === '') {
            return;
        }
        Artisan::call($rollback ? 'migrate:rollback' : 'migrate', [
            '--path' => $relPath,
            '--force' => true,
        ]);
    }

    /**
     * Khởi chạy toàn bộ các plugin đang được bật trong bảng `v2_plugins` (an toàn với Octane, bắt lỗi từng plugin).
     */
    public function initializeEnabledPlugins(): void
    {
        HookManager::reset();
        $this->bootedPlugins = [];

        try {
            if (!Schema::hasTable('v2_plugins')) {
                return;
            }
            $enabledRows = DB::table('v2_plugins')->where('is_enabled', true)->get();
        } catch (Throwable) {
            return;
        }

        foreach ($enabledRows as $row) {
            $code = (string)$row->code;
            try {
                $path = $this->getPluginPath($code);
                if ($path === null) {
                    continue;
                }
                $manifest = $this->readManifestFromDir($path);
                $plugin = $this->resolvePluginInstance($code, $path, $manifest, $row->config ?? null);
                $this->loadViews($code, $path);
                $this->loadRoutes($code, $path);
                $plugin->boot();
                $this->bootedPlugins[$code] = $plugin;
            } catch (Throwable $e) {
                // Cô lập hoàn toàn lỗi của từng plugin để không bao giờ làm gián đoạn toàn bộ hệ thống
                error_log("[plugin:{$code}] lỗi khởi tạo: " . $e->getMessage());
                try {
                    Log::error("[PluginManager] Không thể khởi chạy plugin '{$code}': " . $e->getMessage());
                } catch (Throwable) {
                }
            }
        }
    }

    /**
     * Lấy danh sách các đối tượng plugin đang hoạt động sau khi boot.
     *
     * @return array<string, AbstractPlugin>
     */
    public function getBootedPlugins(): array
    {
        return $this->bootedPlugins;
    }

    /**
     * Lấy đối tượng của một plugin đang chạy theo mã code (nếu đã bật).
     */
    public function getBootedPlugin(string $code): ?AbstractPlugin
    {
        return $this->bootedPlugins[$code] ?? null;
    }

    /**
     * Kiểm tra điều kiện yêu cầu phiên bản PHP / Laravel trong `requires` của `config.json`.
     */
    protected function assertRequirements(array $manifest): void
    {
        $requires = $manifest['requires'] ?? null;
        if (!is_array($requires)) {
            return;
        }
        if (!empty($requires['php']) && is_string($requires['php'])) {
            $minPhp = ltrim(trim($requires['php']), '^>=~v ');
            if ($minPhp !== '' && preg_match('/^\d+\.\d+/', $minPhp, $m) && version_compare(PHP_VERSION, $m[0], '<')) {
                throw new RuntimeException("Plugin yêu cầu PHP >= {$m[0]} (hiện tại: " . PHP_VERSION . ').');
            }
        }
    }

    /**
     * Cài đặt một plugin vào bảng `v2_plugins` và chạy phương thức `install()`.
     *
     * @return array<string, mixed>
     */
    public function install(string $code): array
    {
        if (!$this->isValidCode($code)) {
            throw new InvalidArgumentException('Mã plugin không hợp lệ.');
        }
        if (!Schema::hasTable('v2_plugins')) {
            throw new RuntimeException('Bảng v2_plugins chưa tồn tại. Vui lòng chạy migrate trước.');
        }

        $path = $this->getPluginPath($code);
        if ($path === null) {
            throw new RuntimeException("Không tìm thấy thư mục plugin '{$code}'.");
        }

        $manifest = $this->readManifestFromDir($path);
        if ($manifest === null) {
            throw new RuntimeException("Tệp config.json của plugin '{$code}' không hợp lệ.");
        }

        $this->assertRequirements($manifest);

        $existing = DB::table('v2_plugins')->where('code', $code)->first();
        if ($existing) {
            return $this->findPluginInfo($code) ?? [];
        }

        $defaultConfigJson = $this->configService->buildDefaultStorageJson($code, $manifest);
        $instance = $this->resolvePluginInstance($code, $path, $manifest, $defaultConfigJson);

        $this->runPluginMigrations($path, false);
        $instance->install();

        $now = function_exists('lnow') ? lnow() : gmdate('Y-m-d H:i:s');
        $requiresJson = isset($manifest['requires'])
            ? (is_string($manifest['requires']) ? $manifest['requires'] : json_encode($manifest['requires'], JSON_UNESCAPED_UNICODE))
            : null;

        DB::table('v2_plugins')->insert([
            'code' => $code,
            'name' => mb_substr((string)($manifest['name'] ?? $code), 0, 128),
            'version' => mb_substr((string)($manifest['version'] ?? '1.0.0'), 0, 32),
            'type' => mb_substr(strtolower((string)($manifest['type'] ?? 'feature')), 0, 32),
            'description' => isset($manifest['description']) ? (string)$manifest['description'] : null,
            'author' => isset($manifest['author']) ? mb_substr((string)$manifest['author'], 0, 128) : null,
            'url' => isset($manifest['url']) ? mb_substr((string)$manifest['url'], 0, 255) : null,
            'requires' => $requiresJson,
            'config' => $defaultConfigJson,
            'is_enabled' => false,
            'installed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findPluginInfo($code) ?? [];
    }

    /**
     * Gỡ cài đặt plugin khỏi bảng `v2_plugins` (tự động tắt trước nếu đang bật và gọi `cleanup()`).
     */
    public function uninstall(string $code): void
    {
        if (!$this->isValidCode($code) || !Schema::hasTable('v2_plugins')) {
            return;
        }

        $row = DB::table('v2_plugins')->where('code', $code)->first();
        if (!$row) {
            return;
        }

        if ((bool)$row->is_enabled) {
            $this->disable($code);
        }

        $path = $this->getPluginPath($code);
        if ($path !== null) {
            try {
                $manifest = $this->readManifestFromDir($path);
                $instance = $this->resolvePluginInstance($code, $path, $manifest, $row->config ?? null);
                $instance->cleanup();
                $this->runPluginMigrations($path, true);
            } catch (Throwable $e) {
                Log::warning("[PluginManager] Cảnh báo khi dọn dẹp plugin '{$code}': " . $e->getMessage());
            }
        }

        DB::table('v2_plugins')->where('code', $code)->delete();
    }

    /**
     * Bật kích hoạt một plugin (nếu chưa cài đặt nhưng đã có trên đĩa sẽ tự động cài đặt trước).
     */
    public function enable(string $code): void
    {
        if (!$this->isValidCode($code)) {
            throw new InvalidArgumentException('Mã plugin không hợp lệ.');
        }
        if (!Schema::hasTable('v2_plugins')) {
            throw new RuntimeException('Bảng v2_plugins chưa tồn tại.');
        }

        $row = DB::table('v2_plugins')->where('code', $code)->first();
        if (!$row) {
            $this->install($code);
            $row = DB::table('v2_plugins')->where('code', $code)->first();
        }

        // Khởi tạo thử plugin trước khi bật chính thức để phát hiện lỗi cú pháp / cấu hình sớm
        $path = $this->getPluginPath($code);
        if ($path === null) {
            throw new RuntimeException("Không tìm thấy thư mục của plugin '{$code}'.");
        }
        $manifest = $this->readManifestFromDir($path);
        $this->resolvePluginInstance($code, $path, $manifest, $row->config ?? null);

        $now = function_exists('lnow') ? lnow() : gmdate('Y-m-d H:i:s');
        DB::table('v2_plugins')->where('code', $code)->update([
            'is_enabled' => true,
            'updated_at' => $now,
        ]);

        $this->initializeEnabledPlugins();
    }

    /**
     * Tắt kích hoạt một plugin đang chạy và nạp lại danh sách hook.
     */
    public function disable(string $code): void
    {
        if (!$this->isValidCode($code) || !Schema::hasTable('v2_plugins')) {
            return;
        }

        if (isset($this->bootedPlugins[$code])) {
            $this->bootedPlugins[$code]->removeListener();
            unset($this->bootedPlugins[$code]);
        }

        $now = function_exists('lnow') ? lnow() : gmdate('Y-m-d H:i:s');
        DB::table('v2_plugins')->where('code', $code)->update([
            'is_enabled' => false,
            'updated_at' => $now,
        ]);

        $this->initializeEnabledPlugins();
    }

    /**
     * Cập nhật phiên bản và lược đồ của plugin từ `config.json` mới trên đĩa.
     *
     * @return array<string, mixed>
     */
    public function update(string $code): array
    {
        if (!$this->isValidCode($code)) {
            throw new InvalidArgumentException('Mã plugin không hợp lệ.');
        }
        if (!Schema::hasTable('v2_plugins')) {
            throw new RuntimeException('Bảng v2_plugins chưa tồn tại.');
        }

        $row = DB::table('v2_plugins')->where('code', $code)->first();
        if (!$row) {
            throw new RuntimeException("Plugin '{$code}' chưa được cài đặt.");
        }

        $path = $this->getPluginPath($code);
        if ($path === null) {
            throw new RuntimeException("Không tìm thấy thư mục của plugin '{$code}'.");
        }

        $manifest = $this->readManifestFromDir($path);
        if ($manifest === null) {
            throw new RuntimeException("Tệp config.json của plugin '{$code}' không hợp lệ.");
        }

        $this->assertRequirements($manifest);

        $oldVersion = (string)$row->version;
        $newVersion = (string)($manifest['version'] ?? $oldVersion);

        $instance = $this->resolvePluginInstance($code, $path, $manifest, $row->config ?? null);
        $this->runPluginMigrations($path, false);
        $instance->update($oldVersion, $newVersion);

        // Hợp nhất cấu hình hiện tại của người dùng với các khoá mặc định mới phát sinh trong config.json
        $resolvedCurrent = $this->configService->getResolvedValues($code, $manifest, $row->config ?? null);
        $this->configService->updateConfig($code, $resolvedCurrent);

        $now = function_exists('lnow') ? lnow() : gmdate('Y-m-d H:i:s');
        DB::table('v2_plugins')->where('code', $code)->update([
            'name' => mb_substr((string)($manifest['name'] ?? $row->name), 0, 128),
            'version' => mb_substr($newVersion, 0, 32),
            'type' => mb_substr(strtolower((string)($manifest['type'] ?? $row->type)), 0, 32),
            'description' => isset($manifest['description']) ? (string)$manifest['description'] : $row->description,
            'author' => isset($manifest['author']) ? mb_substr((string)$manifest['author'], 0, 128) : $row->author,
            'url' => isset($manifest['url']) ? mb_substr((string)$manifest['url'], 0, 255) : $row->url,
            'updated_at' => $now,
        ]);

        if ((bool)$row->is_enabled) {
            $this->initializeEnabledPlugins();
        }

        // Nếu plugin đi kèm gói giao diện và có theme đang active, tự động đồng bộ bản mới ngay lập tức
        if (is_dir($path . '/themes') && class_exists(\App\Services\ThemePackageService::class)) {
            try {
                app(\App\Services\ThemePackageService::class)->refreshIfActiveFromPlugin($code);
            } catch (Throwable $e) {
                Log::warning("[PluginManager] Cảnh báo khi làm mới theme từ plugin '{$code}': " . $e->getMessage());
            }
        }

        return $this->findPluginInfo($code) ?? [];
    }

    /**
     * Xoá hoàn toàn một plugin người dùng khỏi thư mục `plugins/` (nghiêm cấm xoá plugin lõi `plugins-core/`).
     */
    public function delete(string $code): void
    {
        if (!$this->isValidCode($code)) {
            throw new InvalidArgumentException('Mã plugin không hợp lệ.');
        }

        if ($this->isCorePlugin($code)) {
            throw new RuntimeException('Không thể xoá plugin tích hợp sẵn của hệ thống (plugins-core).');
        }

        if (Schema::hasTable('v2_plugins')) {
            $row = DB::table('v2_plugins')->where('code', $code)->first();
            if ($row) {
                if ((bool)$row->is_enabled) {
                    throw new RuntimeException('Vui lòng tắt plugin trước khi thực hiện xoá.');
                }
                $this->uninstall($code);
            }
        }

        $pluginsBase = base_path('plugins');
        $targetDir = $pluginsBase . '/' . Str::studly($code);
        if (!is_dir($targetDir)) {
            return;
        }

        $realBase = realpath($pluginsBase);
        $realTarget = realpath($targetDir);
        if ($realBase === false || $realTarget === false || !str_starts_with($realTarget, $realBase . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Đường dẫn thư mục plugin không hợp lệ.');
        }

        File::deleteDirectory($realTarget);
    }

    /**
     * Tải lên và giải nén an toàn gói plugin `.zip` (<= 10 MB) vào thư mục `plugins/{Studly}`.
     * Chặn tuyệt đối lỗ hổng ZipSlip (`..`, `/`), liên kết tượng trưng (symlink), tệp nguy hiểm và mã ghi đè plugin lõi.
     *
     * @return array<string, mixed>
     */
    public function upload(UploadedFile $file): array
    {
        if (!$file->isValid()) {
            throw new RuntimeException('Tải tệp lên không thành công.');
        }

        $size = (int)$file->getSize();
        if ($size <= 0 || $size > self::MAX_UPLOAD_BYTES) {
            throw new InvalidArgumentException('Kích thước gói plugin phải lớn hơn 0 và không vượt quá 10 MB.');
        }

        $ext = strtolower((string)$file->getClientOriginalExtension());
        if ($ext !== 'zip') {
            throw new InvalidArgumentException('Chỉ chấp nhận gói plugin định dạng .zip.');
        }

        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Máy chủ chưa bật tiện ích mở rộng PHP ZipArchive.');
        }

        $zip = new ZipArchive();
        $openRes = $zip->open($file->getRealPath());
        if ($openRes !== true) {
            throw new InvalidArgumentException('Không mở được tệp nén .zip (tệp bị hỏng hoặc sai định dạng).');
        }

        $stagingDir = storage_path('app/plugin_stage_' . bin2hex(random_bytes(8)));

        try {
            if ($zip->numFiles <= 0 || $zip->numFiles > 2000) {
                throw new InvalidArgumentException('Số lượng tệp bên trong gói .zip không hợp lệ.');
            }

            $entries = [];
            $configEntryName = null;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $rawName = $zip->getNameIndex($i);
                if (!is_string($rawName) || $rawName === '' || str_contains($rawName, "\0")) {
                    throw new InvalidArgumentException('Gói .zip chứa tên tệp không hợp lệ.');
                }

                // Chống ZipSlip: chặn tuyệt đối dấu gạch chéo ngược mở đầu, đường dẫn tuyệt đối hoặc '..'
                $norm = str_replace('\\', '/', $rawName);
                if (
                    str_starts_with($norm, '/') ||
                    preg_match('#^[A-Za-z]:/#', $norm) ||
                    str_contains($norm, '../') ||
                    str_contains($norm, '/..') ||
                    $norm === '..'
                ) {
                    throw new InvalidArgumentException('Phát hiện đường dẫn nguy hiểm (ZipSlip) bên trong gói .zip.');
                }

                // Chặn liên kết tượng trưng (Unix symlink: mode S_IFLNK = 0120000)
                $opsys = 0;
                $attr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                    $unixMode = ($attr >> 16) & 0170000;
                    if ($unixMode === 0120000) {
                        throw new InvalidArgumentException('Gói .zip không được phép chứa liên kết tượng trưng (symlink).');
                    }
                }

                // Bỏ qua các tệp rác của macOS (__MACOSX, .DS_Store)
                if (str_starts_with($norm, '__MACOSX/') || str_ends_with($norm, '/.DS_Store') || $norm === '.DS_Store') {
                    continue;
                }

                // Chặn các phần mở rộng cấu hình máy chủ hoặc phar nguy hiểm
                $lowerBase = strtolower(basename($norm));
                if (
                    in_array($lowerBase, ['.htaccess', '.user.ini', 'php.ini'], true) ||
                    preg_match('/\.(phar|phtml|php[3-8]|sh|cgi|pl)$/i', $lowerBase)
                ) {
                    throw new InvalidArgumentException("Tệp '{$lowerBase}' không được phép có mặt trong gói plugin.");
                }

                $entries[] = $norm;
                if ($norm === 'config.json' || (substr_count($norm, '/') === 1 && str_ends_with($norm, '/config.json'))) {
                    if ($configEntryName === null) {
                        $configEntryName = $norm;
                    }
                }
            }

            if ($configEntryName === null) {
                throw new InvalidArgumentException('Không tìm thấy tệp config.json ở thư mục gốc của gói plugin.');
            }

            // Xác định tiền tố thư mục bao ngoài (nếu nén dạng {PluginFolder}/config.json thay vì nén phẳng)
            $prefix = str_contains($configEntryName, '/')
                ? substr($configEntryName, 0, strpos($configEntryName, '/') + 1)
                : '';

            // Đảm bảo không có bất kỳ tệp nào (đặc biệt tệp .php) nằm ngoài thư mục gốc của plugin
            foreach ($entries as $norm) {
                if ($prefix !== '') {
                    $trimmedDir = rtrim($prefix, '/');
                    if ($norm !== $trimmedDir && !str_starts_with($norm, $prefix)) {
                        throw new InvalidArgumentException('Mọi tệp trong gói .zip phải nằm gọn bên trong thư mục duy nhất của plugin.');
                    }
                }
            }

            // Kiểm tra config.json hợp lệ
            $manifestRaw = $zip->getFromName($configEntryName);
            $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
            if (!is_array($manifest)) {
                throw new InvalidArgumentException('Tệp config.json không phải là dữ liệu JSON hợp lệ.');
            }

            $code = trim((string)($manifest['code'] ?? ''));
            if (!$this->isValidCode($code)) {
                throw new InvalidArgumentException('Mã plugin (code) trong config.json phải khớp mẫu ^[a-z][a-z0-9_]{1,48}$.');
            }
            if (trim((string)($manifest['name'] ?? '')) === '') {
                throw new InvalidArgumentException('Tệp config.json thiếu trường tên plugin (name).');
            }
            if ($this->isCorePlugin($code)) {
                throw new InvalidArgumentException("Mã '{$code}' trùng với plugin lõi của hệ thống và không thể bị ghi đè.");
            }

            // Kiểm tra sự tồn tại và khai báo lớp của Plugin.php
            $pluginEntryName = $prefix . 'Plugin.php';
            $pluginSource = $zip->getFromName($pluginEntryName);
            if (!is_string($pluginSource) || trim($pluginSource) === '') {
                throw new InvalidArgumentException('Gói plugin bắt buộc phải có tệp Plugin.php hợp lệ.');
            }

            $studly = Str::studly($code);
            $expectedNs = 'Plugin\\' . $studly;
            if (!preg_match('/namespace\s+' . preg_quote($expectedNs, '/') . '\s*;/', $pluginSource)) {
                throw new InvalidArgumentException("Tệp Plugin.php phải khai báo đúng 'namespace {$expectedNs};'.");
            }

            // Giải nén thủ công từng mục đã kiểm duyệt vào thư mục tạm (không dùng extractTo thô)
            File::ensureDirectoryExists($stagingDir, 0775, true);
            $totalExtractedBytes = 0;

            foreach ($entries as $norm) {
                $relPath = $prefix !== '' ? substr($norm, strlen($prefix)) : $norm;
                $relPath = ltrim($relPath, '/');
                if ($relPath === '') {
                    continue;
                }

                $destPath = $stagingDir . '/' . $relPath;
                if (str_ends_with($norm, '/')) {
                    File::ensureDirectoryExists($destPath, 0775, true);
                    continue;
                }

                $stream = $zip->getStream($norm);
                if (!is_resource($stream)) {
                    throw new RuntimeException("Không thể đọc nội dung tệp '{$relPath}' trong gói .zip.");
                }

                File::ensureDirectoryExists(dirname($destPath), 0775, true);
                $out = fopen($destPath, 'wb');
                if (!is_resource($out)) {
                    fclose($stream);
                    throw new RuntimeException('Không thể tạo tệp giải nén tạm trên máy chủ.');
                }

                while (!feof($stream)) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false) {
                        break;
                    }
                    $totalExtractedBytes += strlen($chunk);
                    // Chống Zip Bomb: tổng dung lượng sau giải nén không được vượt quá 30 MB
                    if ($totalExtractedBytes > 31457280) {
                        fclose($out);
                        fclose($stream);
                        throw new InvalidArgumentException('Tổng dung lượng giải nén vượt ngưỡng an toàn (30 MB).');
                    }
                    fwrite($out, $chunk);
                }

                fclose($out);
                fclose($stream);
            }

            $zip->close();

            // Kiểm tra cú pháp PHP của mọi tệp .php trong stagingDir trước khi đưa vào plugins/
            foreach (File::allFiles($stagingDir) as $extractedFile) {
                if (strtolower($extractedFile->getExtension()) === 'php') {
                    $cmd = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($extractedFile->getPathname()) . ' 2>&1';
                    $lintOutput = [];
                    $lintCode = 0;
                    @exec($cmd, $lintOutput, $lintCode);
                    if ($lintCode !== 0) {
                        throw new InvalidArgumentException(
                            'Tệp PHP trong gói plugin bị lỗi cú pháp (' . $extractedFile->getFilename() . ').'
                        );
                    }
                }
            }

            // Chuyển thư mục đã kiểm duyệt sang base_path('plugins/' . $studly)
            $pluginsDir = base_path('plugins');
            File::ensureDirectoryExists($pluginsDir, 0775, true);
            $finalDir = $pluginsDir . '/' . $studly;

            if (is_dir($finalDir)) {
                File::deleteDirectory($finalDir);
            }
            if (!File::moveDirectory($stagingDir, $finalDir, true)) {
                File::copyDirectory($stagingDir, $finalDir);
                File::deleteDirectory($stagingDir);
            }

            return $this->findPluginInfo($code) ?? [
                'code' => $code,
                'name' => (string)$manifest['name'],
                'version' => (string)($manifest['version'] ?? '1.0.0'),
            ];
        } finally {
            try {
                $zip->close();
            } catch (Throwable) {
            }
            if (is_dir($stagingDir)) {
                File::deleteDirectory($stagingDir);
            }
        }
    }
}
