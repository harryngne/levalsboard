<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Plugin\PluginManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Dịch vụ Quản lý Gói Giao diện (Theme Manager kiểu Xboard + Theme qua Plugin + Gói ZIP / GitHub).
 *
 * Hợp nhất 3 nguồn giao diện:
 *  1) `builtin`: 5 gói giao diện chuẩn tích hợp sẵn của Levals Studio
 *  2) `plugin`: Các gói giao diện đóng gói kèm bên trong `plugins-core/<Plugin>/themes/` hoặc `plugins/<Plugin>/themes/`
 *  3) `custom`: Các gói giao diện quản trị viên tải lên qua `.zip` hoặc cài đặt/cập nhật từ GitHub / URL (`storage/theme/<code>`)
 *     — hỗ trợ cả chế độ `preset` (Levals Studio) lẫn `standalone` (SPA độc lập chuẩn Xboard có `index.html`).
 */
class ThemePackageService
{
    /** Khoá lưu mã theme đang kích hoạt cho Cổng khách hàng */
    public const ACTIVE_PORTAL_KEY = 'pt_active_theme';

    /** Khoá lưu mã theme đang kích hoạt cho Trang giới thiệu (Landing) */
    public const ACTIVE_LANDING_KEY = 'pt_active_landing_theme';

    /** Khoá lưu mã theme SPA độc lập kiểu Xboard (rỗng nếu đang dùng giao diện gốc Levals) */
    public const STANDALONE_KEY = 'pt_standalone_theme';

    /** Tiền tố khoá lưu giá trị cấu hình riêng của từng theme (`pt_theme_cfg_<code>`) */
    public const CONFIG_PREFIX = 'pt_theme_cfg_';

    /** Mã theme mặc định gốc của hệ thống */
    public const DEFAULT_THEME_CODE = 'levals_default';

    /** Giới hạn tệp nén .zip tải lên / tải về tối đa 25 MB */
    public const MAX_ZIP_BYTES = 26214400;

    /** Giới hạn tổng dung lượng giải nén tối đa 50 MB (chống Zip Bomb) */
    public const MAX_EXTRACTED_BYTES = 52428800;

    /** Giới hạn tổng số tệp bên trong gói giao diện .zip */
    public const MAX_ZIP_FILES = 400;

    /** Danh sách mã của 5 theme tích hợp sẵn (được bảo vệ, không cho phép xoá hay ghi đè) */
    public const BUILTIN_CODES = [
        'levals_default',
        'cyber_neon',
        'minimal_swiss',
        'aurora_bento',
        'enterprise_ocean',
    ];

    /** Các tên tệp ảnh chụp màn hình tự động nhận diện trong thư mục theme */
    private const SCREENSHOT_CANDIDATES = [
        'preview.png',
        'preview.webp',
        'preview.jpg',
        'preview.jpeg',
        'preview.svg',
        'screenshot.png',
        'screenshot.webp',
        'screenshot.jpg',
        'screenshot.svg',
    ];

    /** Các tên tệp cấu hình máy chủ bị cấm tuyệt đối trong gói ZIP giao diện */
    private const FORBIDDEN_BASENAMES = [
        '.htaccess',
        '.htpasswd',
        '.user.ini',
        'php.ini',
        '.env',
    ];

    public function __construct(
        protected LandingService $landingService,
        protected ThemeService $themeService,
        protected PluginManager $pluginManager,
    ) {
    }

    /**
     * Liệt kê toàn bộ gói giao diện từ cả 3 nguồn (`builtin`, `plugin`, `custom`) kèm trạng thái kích hoạt & cấu hình.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listThemes(): array
    {
        $active = $this->getActiveState();
        $items = [];
        $seen = [];

        foreach ($this->collectAllDefinitions() as $code => $def) {
            if (isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $items[] = $this->formatPackageItem($def, $active);
        }

        return $items;
    }

    /**
     * Tìm thông tin chuẩn hoá của một gói giao diện theo mã `code`.
     *
     * @return array<string, mixed>|null
     */
    public function findTheme(string $code): ?array
    {
        $code = strtolower(trim($code));
        if ($code === '') {
            return null;
        }
        $defs = $this->collectAllDefinitions();
        if (!isset($defs[$code])) {
            return null;
        }
        return $this->formatPackageItem($defs[$code], $this->getActiveState());
    }

    /**
     * Trả về trạng thái kích hoạt hiện tại của hệ thống giao diện.
     *
     * @return array{portal: string, landing: string, standalone: string}
     */
    public function getActiveState(): array
    {
        $portal = trim((string)($this->readRawSetting(self::ACTIVE_PORTAL_KEY) ?? ''));
        $landing = trim((string)($this->readRawSetting(self::ACTIVE_LANDING_KEY) ?? ''));
        $standalone = trim((string)($this->readRawSetting(self::STANDALONE_KEY) ?? ''));

        return [
            'portal' => $portal !== '' ? $portal : self::DEFAULT_THEME_CODE,
            'landing' => $landing !== '' ? $landing : self::DEFAULT_THEME_CODE,
            'standalone' => $standalone,
        ];
    }

    /**
     * Đọc mảng giá trị cấu hình hiện tại (`config_values`) của một theme (kết hợp mặc định từ `configs` và dữ liệu đã lưu).
     *
     * @return array<string, mixed>
     */
    public function getThemeConfigValues(string $code): array
    {
        $defs = $this->collectAllDefinitions();
        $def = $defs[$code] ?? null;
        $normalizedConfigs = $this->normalizeThemeConfigs($def['configs'] ?? []);
        return $this->resolveThemeConfigValues($code, $normalizedConfigs);
    }

    /**
     * Kích hoạt một gói giao diện cho `portal`, `landing` hoặc đồng thời cả hai (`both`).
     * Tự động cài đặt & bật plugin cha nếu gói giao diện đến từ Plugin chưa bật.
     *
     * @return array<string, mixed>
     */
    public function activate(string $code, string $target = 'both'): array
    {
        $code = strtolower(trim($code));
        $target = strtolower(trim($target));
        if (!in_array($target, ['both', 'portal', 'landing'], true)) {
            throw new InvalidArgumentException('Mục tiêu kích hoạt giao diện phải là both, portal hoặc landing.');
        }

        $defs = $this->collectAllDefinitions();
        if (!isset($defs[$code])) {
            throw new InvalidArgumentException("Không tìm thấy gói giao diện '{$code}'.");
        }

        $def = $defs[$code];
        $mode = (string)($def['mode'] ?? 'preset');

        if ($mode === 'standalone' && $target === 'landing') {
            throw new InvalidArgumentException('Giao diện độc lập (Standalone SPA) chỉ áp dụng cho Cổng khách hàng.');
        }

        // Nếu là theme đi kèm Plugin mà plugin cha chưa được cài đặt hoặc chưa bật -> tự động cài & bật mượt mà
        if (($def['source'] ?? '') === 'plugin' && !empty($def['plugin_code'])) {
            $pluginCode = (string)$def['plugin_code'];
            if (Schema::hasTable('v2_plugins')) {
                $pInfo = $this->pluginManager->findPluginInfo($pluginCode);
                if ($pInfo !== null && empty($pInfo['is_installed'])) {
                    $this->pluginManager->install($pluginCode);
                }
                if ($pInfo === null || empty($pInfo['is_enabled'])) {
                    $this->pluginManager->enable($pluginCode);
                }
                // Làm mới lại định nghĩa sau khi bật plugin
                $defs = $this->collectAllDefinitions();
                $def = $defs[$code] ?? $def;
            }
        }

        $configs = $this->normalizeThemeConfigs($def['configs'] ?? []);
        $configValues = $this->resolveThemeConfigValues($code, $configs);

        // 1. Áp dụng cho Cổng khách hàng (`portal` hoặc `both`)
        if ($target === 'portal' || $target === 'both') {
            if ($mode === 'standalone') {
                $themeDir = (string)($def['path'] ?? storage_path('theme/' . $code));
                if (!is_file($themeDir . '/index.html')) {
                    throw new RuntimeException("Gói giao diện độc lập '{$code}' thiếu tệp index.html.");
                }
                $this->writeRawSetting(self::STANDALONE_KEY, $code);
                $this->writeRawSetting(self::ACTIVE_PORTAL_KEY, $code);
            } else {
                $portalPatch = $this->buildSafePortalPatch(
                    is_array($def['portal_ui'] ?? null) ? $def['portal_ui'] : [],
                    $configValues
                );
                $savedUi = $this->themeService->save($portalPatch);
                $this->writeRawSetting(self::STANDALONE_KEY, '');
                $this->writeRawSetting(self::ACTIVE_PORTAL_KEY, $code);

                if (!empty($savedUi['accent']) && preg_match('/^#[0-9a-fA-F]{6}$/D', (string)$savedUi['accent'])) {
                    $this->writeRawSetting('pt_accent', (string)$savedUi['accent']);
                }
            }
        }

        // 2. Áp dụng cho Trang giới thiệu (`landing`, hoặc `both` nếu là gói `preset` hỗ trợ landing)
        $targets = is_array($def['targets'] ?? null) ? $def['targets'] : ['portal', 'landing'];
        if ($mode === 'preset' && ($target === 'landing' || ($target === 'both' && in_array('landing', $targets, true)))) {
            $landingPatch = $this->buildSafeLandingPatch(
                is_array($def['landing_cfg'] ?? null) ? $def['landing_cfg'] : [],
                $configValues
            );
            $this->landingService->save($landingPatch);
            $this->writeRawSetting(self::ACTIVE_LANDING_KEY, $code);
        }

        return [
            'theme' => $this->findTheme($code),
            'active_theme' => $this->getActiveState(),
        ];
    }

    /**
     * Lưu giá trị cấu hình tuỳ chỉnh kiểu Xboard (`pt_theme_cfg_<code>`) cho một gói giao diện.
     * Nếu gói giao diện đó đang được kích hoạt ở Portal hoặc Landing, tự động đồng bộ ngay các thuộc tính sang dịch vụ tương ứng.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    public function saveThemeConfig(string $code, array $values): array
    {
        $code = strtolower(trim($code));
        $defs = $this->collectAllDefinitions();
        if (!isset($defs[$code])) {
            throw new InvalidArgumentException("Không tìm thấy gói giao diện '{$code}'.");
        }

        $def = $defs[$code];
        $configs = $this->normalizeThemeConfigs($def['configs'] ?? []);
        $existing = $this->resolveThemeConfigValues($code, $configs);

        $cleanValues = $existing;
        $schemaByKey = [];
        foreach ($configs as $field) {
            $schemaByKey[(string)$field['name']] = $field;
        }

        foreach ($values as $k => $v) {
            if (!is_string($k) || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $k)) {
                continue;
            }
            if (isset($schemaByKey[$k])) {
                $cleanValues[$k] = $this->castConfigFieldValue($schemaByKey[$k], $v);
            } elseif (is_scalar($v) || $v === null) {
                $cleanValues[$k] = is_bool($v) ? $v : LandingService::cleanMultilineText($v ?? '', 4000);
            }
        }

        $json = json_encode($cleanValues, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $this->writeRawSetting(self::CONFIG_PREFIX . $code, $json);

        // Nếu theme đang active (chế độ preset), đồng bộ ngay các khoá liên quan sang ThemeService & LandingService
        $active = $this->getActiveState();
        if (($def['mode'] ?? 'preset') === 'preset') {
            if ($active['portal'] === $code && $active['standalone'] === '') {
                $portalSync = $this->extractConfigOverridesForPortal($cleanValues);
                if (!empty($portalSync)) {
                    $savedUi = $this->themeService->save($portalSync);
                    if (!empty($savedUi['accent']) && preg_match('/^#[0-9a-fA-F]{6}$/D', (string)$savedUi['accent'])) {
                        $this->writeRawSetting('pt_accent', (string)$savedUi['accent']);
                    }
                }
            }

            if ($active['landing'] === $code) {
                $landingSync = $this->extractConfigOverridesForLanding($cleanValues);
                if (!empty($landingSync)) {
                    $this->landingService->save($landingSync);
                }
            }
        }

        return $cleanValues;
    }

    /**
     * Đồng bộ lại cấu hình từ nguồn gói giao diện nếu mã theme đang được kích hoạt.
     * Dùng khi vừa cập nhật theme từ ZIP/URL hoặc nâng cấp Plugin chứa theme.
     */
    public function syncActiveFromSource(string $code): bool
    {
        $code = strtolower(trim($code));
        $active = $this->getActiveState();
        $isPortal = $active['portal'] === $code;
        $isLanding = $active['landing'] === $code;

        if (!$isPortal && !$isLanding) {
            return false;
        }

        if ($isPortal && $isLanding) {
            $this->activate($code, 'both');
        } elseif ($isPortal) {
            $this->activate($code, 'portal');
        } else {
            $this->activate($code, 'landing');
        }

        return true;
    }

    /**
     * Tự động làm mới mọi theme thuộc một Plugin đang được kích hoạt ngay sau khi nâng cấp Plugin đó.
     *
     * @return int Số lượng theme đang active đã được đồng bộ lại
     */
    public function refreshIfActiveFromPlugin(string $pluginCode): int
    {
        $pluginPath = $this->pluginManager->getPluginPath($pluginCode);
        if ($pluginPath === null || !is_dir($pluginPath . '/themes')) {
            return 0;
        }

        $synced = 0;
        $entries = @scandir($pluginPath . '/themes') ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue;
            }
            $tDir = $pluginPath . '/themes/' . $entry;
            if (!is_dir($tDir) || is_link($tDir) || !is_file($tDir . '/config.json')) {
                continue;
            }
            $manifest = json_decode((string)@file_get_contents($tDir . '/config.json'), true);
            if (!is_array($manifest)) {
                continue;
            }
            $tCode = $this->deriveThemeCode($manifest, $entry);
            if ($this->syncActiveFromSource($tCode)) {
                $synced++;
            }
        }

        return $synced;
    }

    /**
     * Kiểm tra bảo mật nghiêm ngặt và giải nén nguyên tử gói giao diện `.zip` vào `storage/theme/<code>`.
     * Chặn tuyệt đối ZipSlip, symlink, Zip Bomb (> 50 MB hoặc > 400 tệp) và mọi đuôi tệp thực thi máy chủ.
     *
     * @return array<string, mixed>
     */
    public function installFromZip(string $zipFilePath, ?string $sourceUrl = null): array
    {
        if (!is_file($zipFilePath)) {
            throw new InvalidArgumentException('Không tìm thấy tệp nén .zip của gói giao diện.');
        }

        $fileSize = (int)@filesize($zipFilePath);
        if ($fileSize <= 0 || $fileSize > self::MAX_ZIP_BYTES) {
            throw new InvalidArgumentException('Dung lượng gói giao diện .zip phải lớn hơn 0 và không vượt quá 25 MB.');
        }

        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Máy chủ chưa bật tiện ích mở rộng PHP ZipArchive.');
        }

        $zip = new ZipArchive();
        if ($zip->open($zipFilePath) !== true) {
            throw new InvalidArgumentException('Không thể mở tệp .zip (tệp bị hỏng hoặc không đúng định dạng nén).');
        }

        $stagingDir = storage_path('app/theme_stage_' . bin2hex(random_bytes(8)));

        try {
            if ($zip->numFiles <= 0 || $zip->numFiles > self::MAX_ZIP_FILES) {
                throw new InvalidArgumentException('Số lượng tệp trong gói .zip không hợp lệ (tối đa cho phép 400 tệp).');
            }

            $entries = [];
            $configEntryName = null;
            $declaredTotalBytes = 0;

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $rawName = $zip->getNameIndex($i);
                if (!is_string($rawName) || $rawName === '' || str_contains($rawName, "\0")) {
                    throw new InvalidArgumentException('Gói .zip chứa tên tệp rỗng hoặc ký tự null không hợp lệ.');
                }

                // Chặn tuyệt đối ZipSlip: backslash '\', đường dẫn bắt đầu bằng '/', ổ đĩa Windows hoặc '..'
                if (
                    str_contains($rawName, '\\') ||
                    str_starts_with($rawName, '/') ||
                    preg_match('#^[A-Za-z]:#', $rawName) ||
                    str_contains($rawName, '../') ||
                    str_contains($rawName, '/..') ||
                    $rawName === '..'
                ) {
                    throw new InvalidArgumentException('Phát hiện đường dẫn nguy hiểm (ZipSlip) bên trong gói giao diện.');
                }

                $segments = explode('/', rtrim($rawName, '/'));
                foreach ($segments as $seg) {
                    if ($seg === '..') {
                        throw new InvalidArgumentException('Phát hiện đường dẫn leo thư mục (..) trong gói giao diện.');
                    }
                }

                // Chặn symlink qua cả statIndex lẫn getExternalAttributesIndex (Unix mode S_IFLNK = 0120000)
                $stat = $zip->statIndex($i);
                if (is_array($stat)) {
                    $declaredTotalBytes += max(0, (int)($stat['size'] ?? 0));
                    if ($declaredTotalBytes > self::MAX_EXTRACTED_BYTES) {
                        throw new InvalidArgumentException('Tổng dung lượng giải nén vượt quá giới hạn an toàn 50 MB.');
                    }
                    if (isset($stat['external_attributes'])) {
                        $statMode = (((int)$stat['external_attributes']) >> 16) & 0170000;
                        if ($statMode === 0120000) {
                            throw new InvalidArgumentException('Gói giao diện không được phép chứa liên kết tượng trưng (symlink).');
                        }
                    }
                }

                $opsys = 0;
                $attr = 0;
                if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX) {
                    if ((($attr >> 16) & 0170000) === 0120000) {
                        throw new InvalidArgumentException('Gói giao diện không được phép chứa liên kết tượng trưng (symlink).');
                    }
                }

                // Bỏ qua các tệp siêu dữ liệu rác của macOS
                if (str_starts_with($rawName, '__MACOSX/') || str_ends_with($rawName, '/.DS_Store') || $rawName === '.DS_Store') {
                    continue;
                }

                // Chặn tuyệt đối mọi đuôi tệp thực thi phía máy chủ & tệp cấu hình ẩn
                if (!str_ends_with($rawName, '/')) {
                    $this->assertSafeThemeEntryFilename($rawName);
                }

                $entries[] = $rawName;
                if ($rawName === 'config.json' || (substr_count($rawName, '/') === 1 && str_ends_with($rawName, '/config.json'))) {
                    if ($configEntryName === null || $rawName === 'config.json') {
                        $configEntryName = $rawName;
                    }
                }
            }

            if ($configEntryName === null) {
                throw new InvalidArgumentException('Gói giao diện bắt buộc phải có tệp config.json ở thư mục gốc hoặc thư mục con cấp 1.');
            }

            $prefix = str_contains($configEntryName, '/')
                ? substr($configEntryName, 0, strpos($configEntryName, '/') + 1)
                : '';
            $folderHint = $prefix !== '' ? rtrim($prefix, '/') : '';

            foreach ($entries as $entryName) {
                if ($prefix !== '') {
                    if ($entryName !== $folderHint && !str_starts_with($entryName, $prefix)) {
                        throw new InvalidArgumentException('Mọi tệp trong gói .zip phải nằm bên trong cùng một thư mục gốc của giao diện.');
                    }
                }
            }

            $manifestRaw = $zip->getFromName($configEntryName);
            $manifest = is_string($manifestRaw) ? json_decode($manifestRaw, true) : null;
            if (!is_array($manifest)) {
                throw new InvalidArgumentException('Tệp config.json trong gói giao diện không phải JSON hợp lệ.');
            }

            $code = $this->deriveThemeCode($manifest, $folderHint);
            if (in_array($code, self::BUILTIN_CODES, true)) {
                throw new InvalidArgumentException("Mã giao diện '{$code}' thuộc nhóm tích hợp sẵn của hệ thống và không được phép ghi đè.");
            }
            if ($this->isPluginTheme($code)) {
                throw new InvalidArgumentException("Mã giao diện '{$code}' đang thuộc về một Plugin đã cài trên hệ thống.");
            }

            // Chuẩn hoá lại manifest trước khi lưu xuống ổ đĩa
            $manifest['code'] = $code;
            if (empty($manifest['name']) || !is_string($manifest['name'])) {
                $manifest['name'] = Str::headline($code);
            }
            if ($sourceUrl !== null && trim($sourceUrl) !== '' && empty($manifest['update_url'])) {
                $manifest['update_url'] = trim($sourceUrl);
            }

            File::ensureDirectoryExists($stagingDir, 0775, true);
            $extractedBytes = 0;

            foreach ($entries as $entryName) {
                $relPath = $prefix !== '' ? substr($entryName, strlen($prefix)) : $entryName;
                $relPath = ltrim($relPath, '/');
                if ($relPath === '') {
                    continue;
                }

                $destPath = $stagingDir . '/' . $relPath;
                if (str_ends_with($entryName, '/')) {
                    File::ensureDirectoryExists($destPath, 0775, true);
                    continue;
                }

                $this->assertSafeThemeEntryFilename($relPath);

                $stream = $zip->getStream($entryName);
                if (!is_resource($stream)) {
                    throw new RuntimeException("Không thể đọc nội dung tệp '{$relPath}' từ gói .zip.");
                }

                File::ensureDirectoryExists(dirname($destPath), 0775, true);
                $out = fopen($destPath, 'wb');
                if (!is_resource($out)) {
                    fclose($stream);
                    throw new RuntimeException('Không thể ghi tệp giải nén tạm trên máy chủ.');
                }

                while (!feof($stream)) {
                    $chunk = fread($stream, 65536);
                    if ($chunk === false) {
                        break;
                    }
                    $extractedBytes += strlen($chunk);
                    if ($extractedBytes > self::MAX_EXTRACTED_BYTES) {
                        fclose($out);
                        fclose($stream);
                        throw new InvalidArgumentException('Tổng dung lượng giải nén vượt quá giới hạn an toàn 50 MB (Zip Bomb).');
                    }
                    fwrite($out, $chunk);
                }

                fclose($out);
                fclose($stream);
            }

            $zip->close();

            // Ghi đè lại config.json đã chuẩn hoá mã code và update_url (nếu có)
            file_put_contents(
                $stagingDir . '/config.json',
                json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
            );

            // Thay thế nguyên tử vào storage/theme/<code>
            $themesRoot = storage_path('theme');
            File::ensureDirectoryExists($themesRoot, 0775, true);
            $finalDir = $themesRoot . '/' . $code;
            $backupDir = $themesRoot . '/.' . $code . '_bak_' . bin2hex(random_bytes(4));

            if (is_dir($finalDir)) {
                File::moveDirectory($finalDir, $backupDir, true);
            }

            try {
                if (!File::moveDirectory($stagingDir, $finalDir, true)) {
                    File::copyDirectory($stagingDir, $finalDir);
                    File::deleteDirectory($stagingDir);
                }
                if (is_dir($backupDir)) {
                    File::deleteDirectory($backupDir);
                }
            } catch (Throwable $moveErr) {
                if (!is_dir($finalDir) && is_dir($backupDir)) {
                    @File::moveDirectory($backupDir, $finalDir, true);
                }
                throw $moveErr;
            }

            // Nếu gói giao diện vừa cập nhật đang active -> tự động áp dụng cấu hình mới nhất
            $this->syncActiveFromSource($code);

            return $this->findTheme($code) ?? [
                'code' => $code,
                'name' => (string)$manifest['name'],
                'version' => (string)($manifest['version'] ?? '1.0.0'),
                'source' => 'custom',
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

    /**
     * Cài đặt mới hoặc cập nhật 1 chạm gói giao diện từ kho GitHub (`owner/repo`, `owner/repo@branch`, URL GitHub)
     * hoặc liên kết trực tiếp HTTPS tới tệp `.zip`, kèm kiểm tra chống SSRF nghiêm ngặt.
     *
     * @return array<string, mixed>
     */
    public function installOrUpdateFromUrl(string $rawUrl, ?string $expectedCode = null): array
    {
        $rawUrl = trim($rawUrl);
        if ($rawUrl === '' && $expectedCode !== null && trim($expectedCode) !== '') {
            $existing = $this->findTheme(trim($expectedCode));
            $rawUrl = trim((string)($existing['update_url'] ?? ''));
        }

        if ($rawUrl === '') {
            throw new InvalidArgumentException('Vui lòng nhập đường dẫn HTTPS tới gói .zip hoặc địa chỉ kho GitHub (owner/repo).');
        }

        $downloadUrl = $this->resolveDownloadUrl($rawUrl);
        $tmpZip = storage_path('app/theme_dl_' . bin2hex(random_bytes(8)) . '.zip');
        File::ensureDirectoryExists(dirname($tmpZip), 0775, true);

        try {
            $bytes = $this->downloadSafeHttpsBytes($downloadUrl, self::MAX_ZIP_BYTES);
            if ($bytes === '' || strlen($bytes) < 22) {
                throw new InvalidArgumentException('Tệp tải về rỗng hoặc không phải định dạng nén .zip hợp lệ.');
            }
            if (file_put_contents($tmpZip, $bytes) === false) {
                throw new RuntimeException('Không thể lưu tệp gói giao diện tạm thời trên máy chủ.');
            }

            return $this->installFromZip($tmpZip, $rawUrl);
        } finally {
            if (is_file($tmpZip)) {
                @unlink($tmpZip);
            }
        }
    }

    /**
     * Xuất toàn bộ cấu hình `portal_ui` + `landing_cfg` hiện tại của website thành gói `.zip` chuẩn Levals Theme Pack.
     *
     * @param array<string, mixed> $meta
     * @return array{filename: string, zip_base64: string, code: string}
     */
    public function exportCurrentAsZip(array $meta = []): array
    {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('Máy chủ chưa bật tiện ích mở rộng PHP ZipArchive.');
        }

        $rawCode = trim((string)($meta['code'] ?? 'custom_studio_theme'));
        $code = $this->sanitizeSlugCode($rawCode !== '' ? $rawCode : 'custom_studio_theme');
        if (in_array($code, self::BUILTIN_CODES, true) || $this->isPluginTheme($code)) {
            $code = mb_substr($code, 0, 40) . '_custom';
        }

        $name = LandingService::cleanText($meta['name'] ?? '', 100);
        if ($name === '') {
            $name = 'Giao diện Tuỳ chỉnh';
        }

        $version = preg_replace('/[^0-9A-Za-z._-]/', '', trim((string)($meta['version'] ?? '1.0.0'))) ?? '';
        if ($version === '') {
            $version = '1.0.0';
        }

        $author = LandingService::cleanText($meta['author'] ?? '', 80);
        if ($author === '') {
            $author = 'Levals Studio';
        }

        $description = LandingService::cleanText($meta['description'] ?? '', 300);
        if ($description === '') {
            $description = 'Gói giao diện tuỳ chỉnh được đóng gói từ trình thiết kế Levals Visual Studio.';
        }

        $rawUpdateUrl = trim((string)($meta['update_url'] ?? ''));
        $updateUrl = str_starts_with(strtolower($rawUpdateUrl), 'https://') || preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+(@[A-Za-z0-9_./-]+)?$#D', $rawUpdateUrl)
            ? mb_substr($rawUpdateUrl, 0, 300)
            : '';

        $portalUi = $this->themeService->get();
        $landingCfg = $this->landingService->get();

        // Không đóng gói cờ tên miền riêng lẻ show_on_main để tránh ảnh hưởng máy chủ đích khi nhập lại
        unset($landingCfg['show_on_main']);

        $c1 = !empty($portalUi['accent']) ? (string)$portalUi['accent'] : '#4f46e5';
        $c2 = !empty($portalUi['accent_secondary'])
            ? (string)$portalUi['accent_secondary']
            : (!empty($landingCfg['hero_accent']) ? (string)$landingCfg['hero_accent'] : '#7c3aed');
        $c3 = ($portalUi['default_mode'] ?? 'auto') === 'light' ? '#f8fafc' : '#0f172a';

        $configs = $this->buildStandardThemeConfigs(
            $c1,
            (string)($portalUi['accent_secondary'] ?? ''),
            (string)($portalUi['default_mode'] ?? 'auto'),
            (string)($portalUi['nav_layout'] ?? 'sidebar'),
            (string)($landingCfg['hero_accent'] ?? '#6366f1'),
            (string)($portalUi['bg_wallpaper_url'] ?? '')
        );

        $manifest = [
            'code' => $code,
            'name' => $name,
            'version' => $version,
            'author' => $author,
            'description' => $description,
            'mode' => 'preset',
            'targets' => ['portal', 'landing'],
            'preview_colors' => [$c1, $c2, $c3],
            'update_url' => $updateUrl,
            'configs' => $configs,
            'portal_ui' => $portalUi,
            'landing_cfg' => $landingCfg,
        ];

        $readme = "# {$name} (`{$code}` - v{$version})\n\n"
            . "{$description}\n\n"
            . "## Hướng dẫn cài đặt\n\n"
            . "1. Đăng nhập trang Quản trị Levals VPN → mở mục **Giao diện & Nội dung (Visual Studio)**.\n"
            . "2. Chuyển sang thẻ **Kho Giao Diện (Themes)** → bấm **Tải lên gói .zip** và chọn tệp `{$code}-v{$version}.zip`.\n"
            . "3. Bấm **Kích hoạt** cho Cổng khách hàng, Trang giới thiệu hoặc đồng thời cả hai.\n\n"
            . "Ngoài ra bạn có thể đặt thư mục `{$code}/` vào bên trong `themes/{$code}/` của một Plugin để phân phối và tự động đồng bộ qua hệ thống Plugin.\n";

        $tmpZip = storage_path('app/theme_export_' . bin2hex(random_bytes(8)) . '.zip');
        File::ensureDirectoryExists(dirname($tmpZip), 0775, true);

        try {
            $zip = new ZipArchive();
            if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Không thể khởi tạo tệp nén .zip khi xuất giao diện.');
            }
            $zip->addFromString(
                $code . '/config.json',
                json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
            );
            $zip->addFromString($code . '/README.md', $readme);
            $zip->close();

            $bytes = (string)file_get_contents($tmpZip);
            return [
                'filename' => $code . '-v' . $version . '.zip',
                'zip_base64' => base64_encode($bytes),
                'code' => $code,
            ];
        } finally {
            if (is_file($tmpZip)) {
                @unlink($tmpZip);
            }
        }
    }

    /**
     * Xoá một gói giao diện tự cài trong `storage/theme/<code>`.
     * Tự động chuyển giao diện đang kích hoạt về `levals_default` trước khi xoá nếu cần.
     */
    public function deleteTheme(string $code): void
    {
        $code = strtolower(trim($code));
        if (!preg_match('/^[a-z][a-z0-9_-]{1,48}$/D', $code)) {
            throw new InvalidArgumentException('Mã gói giao diện không hợp lệ.');
        }

        if (in_array($code, self::BUILTIN_CODES, true)) {
            throw new InvalidArgumentException('Không thể xoá gói giao diện tích hợp sẵn của hệ thống.');
        }

        if ($this->isPluginTheme($code)) {
            throw new InvalidArgumentException('Gói giao diện này đi kèm Plugin — vui lòng quản lý tại mục Plugin.');
        }

        $themesRoot = storage_path('theme');
        $targetDir = $themesRoot . '/' . $code;
        if (!is_dir($targetDir)) {
            throw new InvalidArgumentException("Không tìm thấy gói giao diện '{$code}' trong thư mục lưu trữ.");
        }

        $realBase = realpath($themesRoot);
        $realTarget = realpath($targetDir);
        if ($realBase === false || $realTarget === false || !str_starts_with($realTarget, $realBase . DIRECTORY_SEPARATOR)) {
            throw new RuntimeException('Đường dẫn thư mục gói giao diện không hợp lệ.');
        }

        // Nếu theme đang được kích hoạt (kể cả standalone), chuyển an toàn về levals_default trước khi xoá
        $active = $this->getActiveState();
        $wasPortal = $active['portal'] === $code || $active['standalone'] === $code;
        $wasLanding = $active['landing'] === $code;

        if ($wasPortal && $wasLanding) {
            $this->activate(self::DEFAULT_THEME_CODE, 'both');
        } elseif ($wasPortal) {
            $this->activate(self::DEFAULT_THEME_CODE, 'portal');
        } elseif ($wasLanding) {
            $this->activate(self::DEFAULT_THEME_CODE, 'landing');
        }

        File::deleteDirectory($realTarget);
        $this->deleteRawSetting(self::CONFIG_PREFIX . $code);
    }

    /**
     * Thu thập toàn bộ định nghĩa gói giao diện từ 3 nguồn theo thứ tự ưu tiên: `builtin` -> `plugin` -> `custom`.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function collectAllDefinitions(): array
    {
        $all = [];

        foreach ($this->builtinDefinitions() as $code => $def) {
            $all[$code] = $def;
        }

        foreach ($this->discoverPluginThemes() as $code => $def) {
            if (!isset($all[$code])) {
                $all[$code] = $def;
            }
        }

        foreach ($this->discoverCustomThemes() as $code => $def) {
            if (!isset($all[$code])) {
                $all[$code] = $def;
            }
        }

        return $all;
    }

    /**
     * Kiểm tra xem mã theme có đang thuộc về bất kỳ Plugin nào trên ổ đĩa hay không.
     */
    protected function isPluginTheme(string $code): bool
    {
        $pluginThemes = $this->discoverPluginThemes();
        return isset($pluginThemes[$code]);
    }

    /**
     * Quét toàn bộ thư mục `plugins-core/<Plugin>/themes/<Theme>/config.json` và `plugins/<Plugin>/themes/<Theme>/config.json`.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function discoverPluginThemes(): array
    {
        $found = [];
        $pluginsByCode = [];
        foreach ($this->pluginManager->listAll() as $p) {
            $pluginsByCode[(string)$p['code']] = $p;
        }

        $roots = [base_path('plugins-core'), base_path('plugins')];
        foreach ($roots as $root) {
            if (!is_dir($root)) {
                continue;
            }
            $pluginDirs = @scandir($root) ?: [];
            sort($pluginDirs);
            foreach ($pluginDirs as $pEntry) {
                if ($pEntry === '.' || $pEntry === '..' || $pEntry[0] === '.') {
                    continue;
                }
                $pDir = $root . '/' . $pEntry;
                if (!is_dir($pDir) || is_link($pDir) || !is_file($pDir . '/config.json') || !is_dir($pDir . '/themes')) {
                    continue;
                }
                $pManifest = json_decode((string)@file_get_contents($pDir . '/config.json'), true);
                if (!is_array($pManifest) || empty($pManifest['code'])) {
                    continue;
                }
                $pCode = (string)$pManifest['code'];
                $pInfo = $pluginsByCode[$pCode] ?? null;

                $themeDirs = @scandir($pDir . '/themes') ?: [];
                sort($themeDirs);
                foreach ($themeDirs as $tEntry) {
                    if ($tEntry === '.' || $tEntry === '..' || $tEntry[0] === '.') {
                        continue;
                    }
                    $tDir = $pDir . '/themes/' . $tEntry;
                    if (!is_dir($tDir) || is_link($tDir) || !is_file($tDir . '/config.json')) {
                        continue;
                    }
                    $tManifest = json_decode((string)@file_get_contents($tDir . '/config.json'), true);
                    if (!is_array($tManifest)) {
                        continue;
                    }
                    $tCode = $this->deriveThemeCode($tManifest, $tEntry);
                    if (in_array($tCode, self::BUILTIN_CODES, true) || isset($found[$tCode])) {
                        continue;
                    }

                    $mode = $this->detectThemeMode($tManifest, $tDir);
                    $found[$tCode] = [
                        'code' => $tCode,
                        'name' => (string)($tManifest['name'] ?? Str::headline($tCode)),
                        'version' => (string)($tManifest['version'] ?? ($pManifest['version'] ?? '1.0.0')),
                        'author' => (string)($tManifest['author'] ?? ($pManifest['author'] ?? '')),
                        'description' => (string)($tManifest['description'] ?? ''),
                        'source' => 'plugin',
                        'plugin_code' => $pCode,
                        'plugin_name' => (string)($pInfo['name'] ?? ($pManifest['name'] ?? $pCode)),
                        'plugin_installed' => (bool)($pInfo['is_installed'] ?? false),
                        'plugin_enabled' => (bool)($pInfo['is_enabled'] ?? false),
                        'plugin_need_upgrade' => (bool)($pInfo['need_upgrade'] ?? false),
                        'mode' => $mode,
                        'targets' => $this->resolveTargets($tManifest, $mode),
                        'preview_colors' => $this->normalizePreviewColors($tManifest),
                        'screenshot' => $this->detectScreenshotUrl($tCode, $tDir, $tManifest),
                        'update_url' => '',
                        'path' => $tDir,
                        'configs' => $tManifest['configs'] ?? [],
                        'portal_ui' => is_array($tManifest['portal_ui'] ?? null) ? $tManifest['portal_ui'] : [],
                        'landing_cfg' => is_array($tManifest['landing_cfg'] ?? null) ? $tManifest['landing_cfg'] : [],
                    ];
                }
            }
        }

        return $found;
    }

    /**
     * Quét thư mục `storage/theme/<Code>/config.json` để lấy các gói giao diện tự tải lên / cài từ GitHub / URL.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function discoverCustomThemes(): array
    {
        $found = [];
        $themesRoot = storage_path('theme');
        if (!is_dir($themesRoot)) {
            return [];
        }

        $entries = @scandir($themesRoot) ?: [];
        sort($entries);
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                continue;
            }
            $tDir = $themesRoot . '/' . $entry;
            if (!is_dir($tDir) || is_link($tDir) || !is_file($tDir . '/config.json')) {
                continue;
            }
            $manifest = json_decode((string)@file_get_contents($tDir . '/config.json'), true);
            if (!is_array($manifest)) {
                continue;
            }
            $code = preg_match('/^[a-z][a-z0-9_-]{1,48}$/D', $entry)
                ? strtolower($entry)
                : $this->deriveThemeCode($manifest, $entry);

            if (in_array($code, self::BUILTIN_CODES, true) || isset($found[$code])) {
                continue;
            }

            $mode = $this->detectThemeMode($manifest, $tDir);
            $rawUpdate = trim((string)($manifest['update_url'] ?? ''));

            $found[$code] = [
                'code' => $code,
                'name' => (string)($manifest['name'] ?? Str::headline($code)),
                'version' => (string)($manifest['version'] ?? '1.0.0'),
                'author' => (string)($manifest['author'] ?? 'Custom'),
                'description' => (string)($manifest['description'] ?? ''),
                'source' => 'custom',
                'plugin_code' => null,
                'plugin_name' => null,
                'plugin_installed' => false,
                'plugin_enabled' => false,
                'plugin_need_upgrade' => false,
                'mode' => $mode,
                'targets' => $this->resolveTargets($manifest, $mode),
                'preview_colors' => $this->normalizePreviewColors($manifest),
                'screenshot' => $this->detectScreenshotUrl($code, $tDir, $manifest),
                'update_url' => $rawUpdate,
                'path' => $tDir,
                'configs' => $manifest['configs'] ?? [],
                'portal_ui' => is_array($manifest['portal_ui'] ?? null) ? $manifest['portal_ui'] : [],
                'landing_cfg' => is_array($manifest['landing_cfg'] ?? null) ? $manifest['landing_cfg'] : [],
            ];
        }

        return $found;
    }

    /**
     * Định dạng một mục `ThemePackageItem` hoàn chỉnh trả ra API quản trị.
     *
     * @param array<string, mixed> $def
     * @param array{portal: string, landing: string, standalone: string} $active
     * @return array<string, mixed>
     */
    protected function formatPackageItem(array $def, array $active): array
    {
        $code = (string)$def['code'];
        $source = (string)($def['source'] ?? 'builtin');
        $isActiveStandalone = $active['standalone'] !== '' && $active['standalone'] === $code;
        $isActivePortal = $active['portal'] === $code;
        $isActiveLanding = $active['landing'] === $code;

        $configs = $this->normalizeThemeConfigs($def['configs'] ?? []);
        $configValues = $this->resolveThemeConfigValues($code, $configs);

        return [
            'code' => $code,
            'name' => (string)($def['name'] ?? $code),
            'version' => (string)($def['version'] ?? '1.0.0'),
            'author' => (string)($def['author'] ?? 'Levals Studio'),
            'description' => (string)($def['description'] ?? ''),
            'source' => $source,
            'plugin_code' => $def['plugin_code'] ?? null,
            'plugin_name' => $def['plugin_name'] ?? null,
            'plugin_installed' => (bool)($def['plugin_installed'] ?? false),
            'plugin_enabled' => (bool)($def['plugin_enabled'] ?? false),
            'plugin_need_upgrade' => (bool)($def['plugin_need_upgrade'] ?? false),
            'mode' => (string)($def['mode'] ?? 'preset'),
            'targets' => array_values($def['targets'] ?? ['portal', 'landing']),
            'preview_colors' => array_values($def['preview_colors'] ?? ['#4f46e5', '#7c3aed', '#0f172a']),
            'screenshot' => (string)($def['screenshot'] ?? ''),
            'update_url' => (string)($def['update_url'] ?? ''),
            'can_delete' => $source === 'custom' && !$isActiveStandalone,
            'is_active_portal' => $isActivePortal,
            'is_active_landing' => $isActiveLanding,
            'is_active_standalone' => $isActiveStandalone,
            'configs' => $configs,
            'config_values' => $configValues,
        ];
    }

    /**
     * Chuẩn hoá danh sách trường cấu hình `configs` của cả Xboard lẫn Levals về cấu trúc thống nhất.
     *
     * @return array<int, array<string, mixed>>
     */
    public function normalizeThemeConfigs(mixed $rawConfigs): array
    {
        if (!is_array($rawConfigs) || empty($rawConfigs)) {
            return [];
        }

        $out = [];
        foreach ($rawConfigs as $k => $field) {
            if (!is_array($field)) {
                if (!is_string($k) || $k === '') {
                    continue;
                }
                $type = is_bool($field) ? 'switch' : 'string';
                $out[] = [
                    'name' => $k,
                    'field_name' => $k,
                    'label' => Str::headline($k),
                    'type' => $type,
                    'field_type' => $type === 'switch' ? 'switch' : 'input',
                    'placeholder' => '',
                    'description' => '',
                    'default' => $field,
                    'default_value' => $field,
                    'options' => [],
                    'select_options' => [],
                ];
                continue;
            }

            if (!empty($field['field_name']) && is_string($field['field_name'])) {
                $fieldKey = trim($field['field_name']);
                $label = (string)($field['label'] ?? $field['name'] ?? Str::headline($fieldKey));
            } elseif (is_string($k) && !is_numeric($k)) {
                $fieldKey = trim($k);
                $label = (string)($field['label'] ?? $field['name'] ?? Str::headline($fieldKey));
            } else {
                $fieldKey = trim((string)($field['name'] ?? $field['key'] ?? ''));
                $label = (string)($field['label'] ?? Str::headline($fieldKey));
            }

            if ($fieldKey === '' || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/D', $fieldKey)) {
                continue;
            }

            $rawType = strtolower(trim((string)($field['type'] ?? $field['field_type'] ?? 'string')));
            $normType = match ($rawType) {
                'switch', 'boolean', 'bool' => 'switch',
                'select' => 'select',
                'textarea' => 'textarea',
                'color' => 'color',
                'number', 'integer' => 'number',
                default => (str_contains($fieldKey, 'color') || str_contains($fieldKey, 'accent')) ? 'color' : 'string',
            };
            $xbFieldType = match ($normType) {
                'switch' => 'switch',
                'select' => 'select',
                'textarea' => 'textarea',
                default => 'input',
            };

            $rawOpts = $field['options'] ?? $field['select_options'] ?? [];
            $optionsList = [];
            $selectMap = [];
            if (is_array($rawOpts)) {
                if (array_is_list($rawOpts)) {
                    foreach ($rawOpts as $opt) {
                        if (is_array($opt)) {
                            $ov = (string)($opt['value'] ?? $opt['label'] ?? '');
                            $ol = (string)($opt['label'] ?? $ov);
                        } else {
                            $ov = (string)$opt;
                            $ol = (string)$opt;
                        }
                        if ($ov !== '') {
                            $optionsList[] = ['label' => $ol, 'value' => $ov];
                            $selectMap[$ov] = $ol;
                        }
                    }
                } else {
                    foreach ($rawOpts as $ov => $ol) {
                        $ovStr = (string)$ov;
                        $olStr = (string)$ol;
                        $optionsList[] = ['label' => $olStr, 'value' => $ovStr];
                        $selectMap[$ovStr] = $olStr;
                    }
                }
            }

            $defaultVal = $field['default'] ?? $field['default_value'] ?? ($normType === 'switch' ? false : '');

            $out[] = [
                'name' => $fieldKey,
                'field_name' => $fieldKey,
                'label' => $label,
                'type' => $normType,
                'field_type' => $xbFieldType,
                'placeholder' => (string)($field['placeholder'] ?? ''),
                'description' => (string)($field['description'] ?? $field['desc'] ?? ''),
                'default' => $defaultVal,
                'default_value' => $defaultVal,
                'options' => $optionsList,
                'select_options' => $selectMap,
            ];
        }

        return $out;
    }

    /**
     * Kết hợp giá trị mặc định của `configs` với JSON đã lưu trong `pt_theme_cfg_<code>`.
     *
     * @param array<int, array<string, mixed>> $normalizedConfigs
     * @return array<string, mixed>
     */
    protected function resolveThemeConfigValues(string $code, array $normalizedConfigs): array
    {
        $raw = $this->readRawSetting(self::CONFIG_PREFIX . $code);
        $saved = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($saved)) {
            $saved = [];
        }

        $values = [];
        foreach ($normalizedConfigs as $field) {
            $key = (string)$field['name'];
            $rawVal = array_key_exists($key, $saved) ? $saved[$key] : $field['default'];
            $values[$key] = $this->castConfigFieldValue($field, $rawVal);
        }

        foreach ($saved as $k => $v) {
            if (is_string($k) && !array_key_exists($k, $values)) {
                $values[$k] = $v;
            }
        }

        return $values;
    }

    /**
     * Ép kiểu và làm sạch giá trị của một trường cấu hình theme.
     *
     * @param array<string, mixed> $field
     */
    protected function castConfigFieldValue(array $field, mixed $val): mixed
    {
        $type = (string)($field['type'] ?? 'string');
        if ($type === 'switch') {
            return LandingService::toBool($val);
        }
        if ($type === 'number') {
            return is_numeric($val) ? (int)$val : (int)($field['default'] ?? 0);
        }
        if ($type === 'color') {
            $s = trim((string)($val ?? ''));
            if ($s === '') {
                return '';
            }
            return preg_match('/^#[0-9a-fA-F]{6}$/D', $s) ? $s : (string)($field['default'] ?? '');
        }
        if ($type === 'select' && !empty($field['options']) && is_array($field['options'])) {
            $s = trim((string)($val ?? ''));
            $allowed = array_map(static fn(array $o) => (string)$o['value'], $field['options']);
            return in_array($s, $allowed, true) ? $s : (string)($field['default'] ?? ($allowed[0] ?? ''));
        }
        if ($type === 'textarea') {
            return LandingService::cleanMultilineText($val ?? '', 16000);
        }
        return LandingService::cleanText($val ?? '', 500);
    }

    /**
     * Hợp nhất gói `portal_ui` của theme với các override từ `config_values`, bảo toàn các liên kết hỗ trợ và menu đang ẩn của admin.
     *
     * @param array<string, mixed> $themePortalUi
     * @param array<string, mixed> $configValues
     * @return array<string, mixed>
     */
    protected function buildSafePortalPatch(array $themePortalUi, array $configValues): array
    {
        $patch = $themePortalUi;

        // Không ghi đè các cài đặt vận hành riêng của quản trị viên nếu gói theme để trống
        $preserveIfEmpty = [
            'hidden_menus',
            'menu_labels',
            'menu_order',
            'custom_blocks',
            'support_url',
            'support_label',
            'welcome_title',
            'welcome_body',
            'welcome_btn',
            'welcome_url',
        ];
        foreach ($preserveIfEmpty as $key) {
            if (array_key_exists($key, $patch) && empty($patch[$key])) {
                unset($patch[$key]);
            }
        }
        if (isset($patch['welcome_on']) && $patch['welcome_on'] === false && empty($themePortalUi['welcome_title'])) {
            unset($patch['welcome_on']);
        }

        $overrides = $this->extractConfigOverridesForPortal($configValues, $patch['bg_pattern'] ?? null);
        return array_replace($patch, $overrides);
    }

    /**
     * Hợp nhất gói `landing_cfg` của theme với `config_values`, bảo toàn `show_on_main`, `nav_links`, `footer_links`, `best_plan_id` của admin.
     *
     * @param array<string, mixed> $themeLandingCfg
     * @param array<string, mixed> $configValues
     * @return array<string, mixed>
     */
    protected function buildSafeLandingPatch(array $themeLandingCfg, array $configValues): array
    {
        $current = $this->landingService->get();
        $patch = $themeLandingCfg;

        // Không bao giờ tự ý bật/tắt cờ hiển thị Landing trên tên miền chính khi chuyển đổi theme
        unset($patch['show_on_main']);

        if (empty($patch['nav_links'])) {
            unset($patch['nav_links']);
        }
        if (empty($patch['footer_links'])) {
            unset($patch['footer_links']);
        }
        if (empty($patch['best_plan_id'])) {
            unset($patch['best_plan_id']);
            // Đồng thời giữ lại best_plan_id hiện tại của admin trong khối pricing của theme (nếu có)
            if (!empty($patch['blocks']) && is_array($patch['blocks']) && !empty($current['best_plan_id'])) {
                foreach ($patch['blocks'] as &$blk) {
                    if (is_array($blk) && ($blk['type'] ?? '') === 'pricing') {
                        $blk['data'] = is_array($blk['data'] ?? null) ? $blk['data'] : [];
                        if (empty($blk['data']['best_plan_id'])) {
                            $blk['data']['best_plan_id'] = (int)$current['best_plan_id'];
                        }
                    }
                }
                unset($blk);
            }
        }

        $overrides = $this->extractConfigOverridesForLanding($configValues);
        return array_replace($patch, $overrides);
    }

    /**
     * Trích xuất các thuộc tính `config_values` của theme ánh xạ sang `ThemeService` (`pt_portal_ui`).
     *
     * @param array<string, mixed> $configValues
     * @return array<string, mixed>
     */
    protected function extractConfigOverridesForPortal(array $configValues, ?string $baseBgPattern = null): array
    {
        $sync = [];

        $pri = trim((string)($configValues['primary_color'] ?? $configValues['accent'] ?? ''));
        if ($pri !== '' && preg_match('/^#[0-9a-fA-F]{6}$/D', $pri)) {
            $sync['accent'] = $pri;
        }

        if (array_key_exists('secondary_color', $configValues) || array_key_exists('accent_secondary', $configValues)) {
            $sec = trim((string)($configValues['secondary_color'] ?? $configValues['accent_secondary'] ?? ''));
            if ($sec === '' || preg_match('/^#[0-9a-fA-F]{6}$/D', $sec)) {
                $sync['accent_secondary'] = $sec;
            }
        }

        if (!empty($configValues['default_mode']) && is_string($configValues['default_mode'])) {
            $sync['default_mode'] = $configValues['default_mode'];
        } elseif (!empty($configValues['theme_mode']) && is_string($configValues['theme_mode'])) {
            $sync['default_mode'] = $configValues['theme_mode'];
        }

        if (!empty($configValues['nav_layout']) && is_string($configValues['nav_layout'])) {
            $sync['nav_layout'] = $configValues['nav_layout'];
        }

        if (array_key_exists('background_url', $configValues) || array_key_exists('bg_wallpaper_url', $configValues)) {
            $bgUrl = LandingService::sanitizeUrl((string)($configValues['background_url'] ?? $configValues['bg_wallpaper_url'] ?? ''));
            $sync['bg_wallpaper_url'] = $bgUrl;
            if ($bgUrl !== '') {
                $sync['bg_pattern'] = 'wallpaper';
            } elseif ($baseBgPattern !== null && $baseBgPattern !== 'wallpaper') {
                $sync['bg_pattern'] = $baseBgPattern;
            }
        }

        if (array_key_exists('custom_css', $configValues) && is_string($configValues['custom_css']) && trim($configValues['custom_css']) !== '') {
            $sync['custom_css'] = LandingService::sanitizeCss($configValues['custom_css']);
        }

        return $sync;
    }

    /**
     * Trích xuất các thuộc tính `config_values` của theme ánh xạ sang `LandingService` (`pt_landing_cfg`).
     *
     * @param array<string, mixed> $configValues
     * @return array<string, mixed>
     */
    protected function extractConfigOverridesForLanding(array $configValues): array
    {
        $sync = [];

        $heroAcc = trim((string)($configValues['hero_accent'] ?? ''));
        if ($heroAcc !== '' && preg_match('/^#[0-9a-fA-F]{6}$/D', $heroAcc)) {
            $sync['hero_accent'] = $heroAcc;
        }

        if (array_key_exists('custom_css', $configValues) && is_string($configValues['custom_css']) && trim($configValues['custom_css']) !== '') {
            $sync['custom_css'] = LandingService::sanitizeCss($configValues['custom_css']);
        }

        return $sync;
    }

    /**
     * Kiểm tra tên tệp trong gói ZIP tuyệt đối không mang phần mở rộng thực thi máy chủ hoặc tệp cấu hình nhạy cảm.
     */
    protected function assertSafeThemeEntryFilename(string $relPath): void
    {
        $lowerBase = strtolower(basename($relPath));
        if (
            in_array($lowerBase, self::FORBIDDEN_BASENAMES, true) ||
            str_starts_with($lowerBase, '.htaccess') ||
            str_starts_with($lowerBase, '.env.')
        ) {
            throw new InvalidArgumentException("Tệp cấu hình nhạy cảm '{$lowerBase}' bị cấm có mặt trong gói giao diện.");
        }

        if (preg_match('/\.(php[0-9]*|phtml|phar|cgi|pl|py|sh|bash|exe|dll|so)(\.|$)/i', $lowerBase)) {
            throw new InvalidArgumentException("Tệp thực thi máy chủ '{$lowerBase}' bị chặn hoàn toàn vì lý do bảo mật.");
        }
    }

    /**
     * Phân tích địa chỉ GitHub shorthand (`owner/repo`, `owner/repo@branch`, `https://github.com/owner/repo`)
     * hoặc URL `.zip` trực tiếp thành URL tải gói nén HTTPS an toàn.
     */
    protected function resolveDownloadUrl(string $rawUrl): string
    {
        // 1. Shorthand owner/repo hoặc owner/repo@branch
        if (preg_match('#^([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?(?:@([A-Za-z0-9_./-]+))?$#D', $rawUrl, $m)) {
            return $this->resolveGithubRepoZipUrl($m[1], $m[2], $m[3] ?? '');
        }

        // 2. URL trang kho GitHub https://github.com/owner/repo hoặc /tree/branch (không phải link .zip trực tiếp)
        if (
            preg_match('#^https://github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(?:\.git)?(?:/tree/([A-Za-z0-9_./-]+))?/?$#iD', $rawUrl, $m) &&
            !str_ends_with(strtolower($rawUrl), '.zip')
        ) {
            return $this->resolveGithubRepoZipUrl($m[1], $m[2], $m[3] ?? '');
        }

        // 3. URL HTTPS trực tiếp tới tệp .zip
        $this->assertSafeHttpsUrl($rawUrl);
        return $rawUrl;
    }

    /**
     * Truy vấn GitHub Releases API để ưu tiên lấy asset `.zip` đầu tiên của bản phát hành mới nhất;
     * nếu kho chưa tạo Release thì tự động lấy gói mã nguồn từ `codeload.github.com`.
     */
    protected function resolveGithubRepoZipUrl(string $owner, string $repo, string $branch = ''): string
    {
        if ($branch !== '') {
            return "https://codeload.github.com/{$owner}/{$repo}/zip/refs/heads/{$branch}";
        }

        $apiUrl = "https://api.github.com/repos/{$owner}/{$repo}/releases/latest";
        try {
            $this->assertSafeHttpsUrl($apiUrl);
            $resp = Http::timeout(12)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/vnd.github+json',
                    'User-Agent' => 'Levals-Theme-Manager/2.0',
                ])
                ->get($apiUrl);

            if ($resp->successful()) {
                $rel = $resp->json();
                if (is_array($rel)) {
                    foreach (($rel['assets'] ?? []) as $asset) {
                        $dl = (string)($asset['browser_download_url'] ?? '');
                        $aName = strtolower((string)($asset['name'] ?? ''));
                        if ($dl !== '' && (str_ends_with($aName, '.zip') || str_ends_with(strtolower($dl), '.zip'))) {
                            $this->assertSafeHttpsUrl($dl);
                            return $dl;
                        }
                    }
                    if (!empty($rel['zipball_url']) && is_string($rel['zipball_url'])) {
                        $this->assertSafeHttpsUrl($rel['zipball_url']);
                        return $rel['zipball_url'];
                    }
                }
            }
        } catch (InvalidArgumentException $e) {
            throw $e;
        } catch (Throwable) {
            // Tiếp tục fallback sang nhánh mặc định của kho GitHub
        }

        // Kiểm tra thông tin kho để biết default_branch (main / master)
        $defaultBranch = 'main';
        try {
            $repoApi = "https://api.github.com/repos/{$owner}/{$repo}";
            $this->assertSafeHttpsUrl($repoApi);
            $repoResp = Http::timeout(10)
                ->withoutRedirecting()
                ->withHeaders([
                    'Accept' => 'application/vnd.github+json',
                    'User-Agent' => 'Levals-Theme-Manager/2.0',
                ])
                ->get($repoApi);
            if ($repoResp->successful()) {
                $rj = $repoResp->json();
                if (is_array($rj) && !empty($rj['default_branch']) && is_string($rj['default_branch'])) {
                    $defaultBranch = $rj['default_branch'];
                }
            }
        } catch (Throwable) {
        }

        return "https://codeload.github.com/{$owner}/{$repo}/zip/refs/heads/{$defaultBranch}";
    }

    /**
     * Tải dữ liệu nhị phân qua HTTPS có kiểm tra chống SSRF trên từng bước chuyển hướng (tối đa 3 lần redirect)
     * và giới hạn chặt dung lượng tối đa 25 MB.
     */
    protected function downloadSafeHttpsBytes(string $url, int $maxBytes): string
    {
        $currentUrl = $url;
        $maxRedirects = 3;

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $this->assertSafeHttpsUrl($currentUrl);

            $response = Http::timeout(25)
                ->withoutRedirecting()
                ->withHeaders([
                    'User-Agent' => 'Levals-Theme-Manager/2.0',
                    'Accept' => 'application/zip, application/octet-stream, */*',
                ])
                ->get($currentUrl);

            $status = $response->status();
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($hop === $maxRedirects) {
                    throw new InvalidArgumentException('Đường dẫn tải giao diện chuyển hướng quá nhiều lần (tối đa 3 lần).');
                }
                $location = trim((string)$response->header('Location'));
                if ($location === '') {
                    throw new InvalidArgumentException('Phản hồi chuyển hướng thiếu tiêu đề Location.');
                }
                if (str_starts_with($location, '/')) {
                    $p = parse_url($currentUrl);
                    $location = 'https://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '') . $location;
                }
                $currentUrl = $location;
                continue;
            }

            if (!$response->successful()) {
                throw new RuntimeException("Không thể tải gói giao diện từ máy chủ từ xa (mã HTTP {$status}).");
            }

            $contentLength = (int)$response->header('Content-Length');
            if ($contentLength > $maxBytes) {
                throw new InvalidArgumentException('Kích thước gói giao diện từ xa vượt quá giới hạn tối đa 25 MB.');
            }

            $body = $response->body();
            if (strlen($body) > $maxBytes) {
                throw new InvalidArgumentException('Dữ liệu gói giao diện tải về vượt quá giới hạn tối đa 25 MB.');
            }

            return $body;
        }

        throw new RuntimeException('Không thể hoàn tất tải gói giao diện.');
    }

    /**
     * Kiểm tra chống SSRF nghiêm ngặt: bắt buộc `https://`, phân giải toàn bộ bản ghi DNS A/AAAA
     * và chặn mọi dải IP nội bộ / loopback / link-local / dự trữ.
     */
    public function assertSafeHttpsUrl(string $url): void
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Đường dẫn URL không hợp lệ.');
        }

        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            throw new InvalidArgumentException('Chỉ chấp nhận đường dẫn giao thức bảo mật https://.');
        }

        if (!empty($parts['user']) || !empty($parts['pass'])) {
            throw new InvalidArgumentException('Đường dẫn URL không được chứa thông tin xác thực nhúng.');
        }

        $host = strtolower(trim((string)($parts['host'] ?? ''), '[]'));
        if (
            $host === '' ||
            $host === 'localhost' ||
            str_ends_with($host, '.localhost') ||
            str_ends_with($host, '.local') ||
            str_ends_with($host, '.internal') ||
            str_ends_with($host, '.arpa')
        ) {
            throw new InvalidArgumentException('Tên miền máy chủ đích không được phép truy cập.');
        }

        // Trường hợp host là địa chỉ IP trực tiếp
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!$this->isPublicIp($host)) {
                throw new InvalidArgumentException('Từ chối kết nối tới địa chỉ IP nội bộ hoặc dải dự trữ (SSRF).');
            }
            return;
        }

        $ips = [];
        $ipv4List = @gethostbynamel($host);
        if (is_array($ipv4List)) {
            foreach ($ipv4List as $ip) {
                if (is_string($ip) && $ip !== '') {
                    $ips[] = $ip;
                }
            }
        }

        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $rec) {
                    if (!empty($rec['ip']) && is_string($rec['ip'])) {
                        $ips[] = $rec['ip'];
                    }
                    if (!empty($rec['ipv6']) && is_string($rec['ipv6'])) {
                        $ips[] = $rec['ipv6'];
                    }
                }
            }
        }

        $ips = array_values(array_unique($ips));
        if (empty($ips)) {
            throw new RuntimeException("Không thể phân giải DNS cho tên miền '{$host}'.");
        }

        foreach ($ips as $ip) {
            if (!$this->isPublicIp($ip)) {
                throw new InvalidArgumentException("Tên miền '{$host}' trỏ về dải IP nội bộ hoặc dự trữ bị cấm (SSRF).");
            }
        }
    }

    /**
     * Xác nhận một địa chỉ IPv4/IPv6 hoàn toàn là IP công cộng (không thuộc private, loopback, link-local hay reserved).
     */
    protected function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;
    }

    /**
     * Suy ra và chuẩn hoá mã định danh `code` của theme từ `config.json` hoặc tên thư mục.
     *
     * @param array<string, mixed> $manifest
     */
    protected function deriveThemeCode(array $manifest, string $folderHint = ''): string
    {
        $raw = trim((string)($manifest['code'] ?? ''));
        if ($raw === '') {
            $raw = trim((string)($manifest['name'] ?? ''));
        }
        if ($raw === '') {
            $raw = $folderHint;
        }
        return $this->sanitizeSlugCode($raw);
    }

    /**
     * Chuẩn hoá chuỗi bất kỳ sang mã định danh hợp lệ `[a-z][a-z0-9_]{1,48}` (đổi `-` thành `_`).
     */
    protected function sanitizeSlugCode(string $raw): string
    {
        $slug = Str::slug($raw, '_');
        $slug = strtolower(str_replace('-', '_', $slug));
        $slug = preg_replace('/[^a-z0-9_]/', '', $slug) ?? '';
        $slug = trim($slug, '_');

        if ($slug === '') {
            $slug = 'custom_theme';
        }
        if (!preg_match('/^[a-z]/', $slug)) {
            $slug = 'theme_' . $slug;
        }
        if (strlen($slug) === 1) {
            $slug .= '_theme';
        }

        return substr($slug, 0, 48);
    }

    /**
     * Nhận diện chế độ gói giao diện (`preset` hay `standalone` kiểu Xboard).
     *
     * @param array<string, mixed> $manifest
     */
    protected function detectThemeMode(array $manifest, string $themeDir): string
    {
        $declared = strtolower(trim((string)($manifest['mode'] ?? '')));
        if ($declared === 'standalone') {
            return 'standalone';
        }
        if ($declared === 'preset') {
            return 'preset';
        }
        if (
            is_file($themeDir . '/index.html') &&
            empty($manifest['portal_ui']) &&
            empty($manifest['landing_cfg'])
        ) {
            return 'standalone';
        }
        return 'preset';
    }

    /**
     * Xác định phạm vi áp dụng (`portal`, `landing`) của gói giao diện.
     *
     * @param array<string, mixed> $manifest
     * @return array<int, string>
     */
    protected function resolveTargets(array $manifest, string $mode): array
    {
        if ($mode === 'standalone') {
            return ['portal'];
        }
        if (!empty($manifest['targets']) && is_array($manifest['targets'])) {
            $valid = [];
            foreach ($manifest['targets'] as $t) {
                $ts = strtolower(trim((string)$t));
                if (in_array($ts, ['portal', 'landing'], true) && !in_array($ts, $valid, true)) {
                    $valid[] = $ts;
                }
            }
            if (!empty($valid)) {
                return $valid;
            }
        }
        return ['portal', 'landing'];
    }

    /**
     * Chuẩn hoá mảng 3 mã màu xem trước của theme.
     *
     * @param array<string, mixed> $manifest
     * @return array<int, string>
     */
    protected function normalizePreviewColors(array $manifest): array
    {
        $defaults = ['#4f46e5', '#7c3aed', '#0f172a'];
        $raw = $manifest['preview_colors'] ?? [];
        if (!is_array($raw)) {
            return $defaults;
        }
        $colors = [];
        foreach (array_slice(array_values($raw), 0, 3) as $idx => $c) {
            $cs = trim((string)$c);
            $colors[] = preg_match('/^#[0-9a-fA-F]{6}$/D', $cs) ? $cs : $defaults[$idx];
        }
        while (count($colors) < 3) {
            $colors[] = $defaults[count($colors)];
        }
        return $colors;
    }

    /**
     * Tìm ảnh chụp xem trước hợp lệ trong thư mục của gói giao diện để phục vụ qua `/theme/{code}/{path}`.
     *
     * @param array<string, mixed> $manifest
     */
    protected function detectScreenshotUrl(string $code, string $themeDir, array $manifest): string
    {
        $explicit = trim((string)($manifest['screenshot'] ?? $manifest['preview'] ?? ''));
        if ($explicit !== '') {
            if (str_starts_with(strtolower($explicit), 'https://')) {
                return LandingService::sanitizeUrl($explicit);
            }
            $rel = ltrim($explicit, '/');
            if (
                !str_contains($rel, '..') &&
                preg_match('/^[A-Za-z0-9._\/-]+\.(png|webp|jpg|jpeg|svg|gif)$/iD', $rel) &&
                is_file($themeDir . '/' . $rel)
            ) {
                return '/theme/' . $code . '/' . $rel;
            }
        }

        foreach (self::SCREENSHOT_CANDIDATES as $file) {
            if (is_file($themeDir . '/' . $file)) {
                return '/theme/' . $code . '/' . $file;
            }
        }

        return '';
    }

    /**
     * Tạo bộ trường cấu hình nhanh kiểu Xboard dùng chung cho các gói giao diện tích hợp & gói xuất.
     *
     * @return array<int, array<string, mixed>>
     */
    protected function buildStandardThemeConfigs(
        string $primaryColor,
        string $secondaryColor,
        string $defaultMode,
        string $navLayout,
        string $heroAccent,
        string $bgUrl = ''
    ): array {
        return [
            [
                'name' => 'primary_color',
                'field_name' => 'primary_color',
                'label' => 'Màu nhấn chính (#RRGGBB)',
                'type' => 'color',
                'field_type' => 'input',
                'placeholder' => $primaryColor,
                'default' => $primaryColor,
                'default_value' => $primaryColor,
            ],
            [
                'name' => 'secondary_color',
                'field_name' => 'secondary_color',
                'label' => 'Màu nhấn phụ (#RRGGBB)',
                'type' => 'color',
                'field_type' => 'input',
                'placeholder' => $secondaryColor !== '' ? $secondaryColor : '#7c3aed',
                'default' => $secondaryColor,
                'default_value' => $secondaryColor,
            ],
            [
                'name' => 'default_mode',
                'field_name' => 'default_mode',
                'label' => 'Chế độ sáng / tối mặc định',
                'type' => 'select',
                'field_type' => 'select',
                'default' => $defaultMode,
                'default_value' => $defaultMode,
                'select_options' => [
                    'auto' => 'Tự động theo thiết bị',
                    'light' => 'Giao diện Sáng (Light)',
                    'dark' => 'Giao diện Tối (Dark)',
                ],
            ],
            [
                'name' => 'nav_layout',
                'field_name' => 'nav_layout',
                'label' => 'Bố cục thanh điều hướng',
                'type' => 'select',
                'field_type' => 'select',
                'default' => $navLayout,
                'default_value' => $navLayout,
                'select_options' => [
                    'sidebar' => 'Thanh bên trái (Sidebar)',
                    'topnav' => 'Thanh ngang trên cùng (Topnav)',
                    'floating_dock' => 'Thanh neo nổi (Floating Dock)',
                    'compact' => 'Thu gọn (Compact)',
                ],
            ],
            [
                'name' => 'hero_accent',
                'field_name' => 'hero_accent',
                'label' => 'Màu nhấn Hero trang giới thiệu',
                'type' => 'color',
                'field_type' => 'input',
                'placeholder' => $heroAccent,
                'default' => $heroAccent,
                'default_value' => $heroAccent,
            ],
            [
                'name' => 'background_url',
                'field_name' => 'background_url',
                'label' => 'Ảnh nền tuỳ chỉnh (HTTPS hoặc /theme/...)',
                'type' => 'string',
                'field_type' => 'input',
                'placeholder' => 'https://...',
                'default' => $bgUrl,
                'default_value' => $bgUrl,
            ],
            [
                'name' => 'custom_footer_note',
                'field_name' => 'custom_footer_note',
                'label' => 'Ghi chú chân trang tuỳ chỉnh',
                'type' => 'string',
                'field_type' => 'input',
                'placeholder' => 'Kết nối an toàn · Hỗ trợ 24/7',
                'default' => '',
                'default_value' => '',
            ],
            [
                'name' => 'custom_css',
                'field_name' => 'custom_css',
                'label' => 'CSS tuỳ chỉnh bổ sung',
                'type' => 'textarea',
                'field_type' => 'textarea',
                'placeholder' => '/* Tuỳ biến biến màu hoặc bo góc */',
                'default' => '',
                'default_value' => '',
            ],
        ];
    }

    /**
     * Khai báo đầy đủ 5 gói giao diện tích hợp sẵn (`source: 'builtin'`).
     *
     * @return array<string, array<string, mixed>>
     */
    protected function builtinDefinitions(): array
    {
        $enterpriseLandingDefaults = $this->landingService->defaults();
        $enterpriseBlocks = [
            [
                'id' => 'ent_hero',
                'type' => 'hero',
                'enabled' => true,
                'title' => '',
                'subtitle' => '',
                'badge' => 'Hạ tầng Mạng Riêng Đám Mây Chuẩn Doanh Nghiệp',
                'bg_style' => 'transparent',
                'padding' => 'lg',
                'align' => 'left',
                'cols' => 2,
                'data' => [
                    'layout' => 'split',
                    'hero_image' => '',
                    'cta_primary' => 'Khởi tạo kết nối ngay',
                    'cta_secondary' => 'Xem bảng giá gói cước',
                    'cta_primary_url' => '',
                    'cta_secondary_url' => '#pricing',
                    'float_badge_1' => 'SLA 99.95% Uptime',
                    'float_badge_2' => 'Băng thông 10 Gbps',
                ],
            ],
            [
                'id' => 'ent_stats',
                'type' => 'stats',
                'enabled' => true,
                'title' => 'Năng lực vận hành thực tế',
                'subtitle' => 'Định tuyến trực tiếp qua các trung tâm dữ liệu Tier-3 tại Singapore, Tokyo, Hồng Kông, Frankfurt và Hoa Kỳ.',
                'badge' => 'Hiệu năng',
                'bg_style' => 'card',
                'padding' => 'md',
                'align' => 'center',
                'cols' => 4,
                'data' => [
                    'items' => [
                        ['value' => '99.95%', 'label' => 'Cam kết Uptime', 'desc' => 'Tự động chuyển luồng dự phòng'],
                        ['value' => '10 Gbps', 'label' => 'Cổng kết nối mỗi cụm', 'desc' => 'Không bóp băng thông giờ cao điểm'],
                        ['value' => '< 18 ms', 'label' => 'Độ trễ tuyến Á - Thái Bình Dương', 'desc' => 'Tối ưu họp trực tuyến & truyền tải lớn'],
                        ['value' => 'AES-256 / Reality', 'label' => 'Chuẩn mã hoá thế hệ mới', 'desc' => 'Bảo vệ dữ liệu đầu-cuối tuyệt đối'],
                    ],
                ],
            ],
            [
                'id' => 'ent_features',
                'type' => 'features',
                'enabled' => true,
                'title' => 'Giải pháp kết nối toàn diện cho cá nhân & đội ngũ',
                'subtitle' => 'Kiến trúc proxy hiện đại giúp duy trì tốc độ tối đa ngay cả khi tuyến cáp biển gặp sự cố.',
                'badge' => 'Tính năng cốt lõi',
                'bg_style' => 'transparent',
                'padding' => 'lg',
                'align' => 'center',
                'cols' => 3,
                'data' => [
                    'items' => $enterpriseLandingDefaults['features'],
                ],
            ],
            [
                'id' => 'ent_comparison',
                'type' => 'comparison',
                'enabled' => true,
                'title' => 'Sự khác biệt về chất lượng đường truyền',
                'subtitle' => 'So sánh hạ tầng tuyến ưu tiên của hệ thống với các dịch vụ VPN đại trà thông thường.',
                'badge' => 'Đối chiếu trực quan',
                'bg_style' => 'subtle',
                'padding' => 'lg',
                'align' => 'center',
                'cols' => 3,
                'data' => [
                    'our_name' => 'Hạ tầng Cloud Ocean',
                    'other_name' => 'VPN phổ thông',
                    'rows' => [
                        ['feature' => 'Giao thức chống chặn thông minh', 'us' => 'VLESS Reality, Hysteria2, TUIC v5', 'them' => 'OpenVPN / IPSec cũ dễ bị bóp băng thông'],
                        ['feature' => 'Tốc độ giờ cao điểm buổi tối', 'us' => 'Ổn định 4K/8K nhờ tuyến CN2 / BGP riêng', 'them' => 'Nghẽn mạng, giật lag từ 19h–23h'],
                        ['feature' => 'Đồng bộ cấu hình thiết bị', 'us' => 'Nhập 1 chạm cho mọi ứng dụng phổ biến', 'them' => 'Cài đặt thủ công phức tạp'],
                        ['feature' => 'Thanh toán & kích hoạt', 'us' => 'VietQR tự động 24/7 trong 30 giây', 'them' => 'Chỉ nhận thẻ quốc tế, chờ duyệt lâu'],
                        ['feature' => 'Chính sách quyền riêng tư', 'us' => 'Không lưu nhật ký truy cập nội dung', 'them' => 'Thu thập dữ liệu quảng cáo'],
                    ],
                ],
            ],
            [
                'id' => 'ent_steps',
                'type' => 'steps',
                'enabled' => true,
                'title' => 'Bắt đầu chỉ với 3 bước đơn giản',
                'subtitle' => '',
                'badge' => 'Quy trình nhanh',
                'bg_style' => 'transparent',
                'padding' => 'md',
                'align' => 'center',
                'cols' => 3,
                'data' => [
                    'cta' => 'Tạo tài khoản miễn phí',
                    'items' => $enterpriseLandingDefaults['steps'],
                ],
            ],
            [
                'id' => 'ent_pricing',
                'type' => 'pricing',
                'enabled' => true,
                'title' => 'Bảng giá minh bạch, linh hoạt theo nhu cầu',
                'subtitle' => 'Kích hoạt tức thì ngay sau khi thanh toán, hỗ trợ nâng cấp bất kỳ lúc nào.',
                'badge' => 'Gói dịch vụ',
                'bg_style' => 'subtle',
                'padding' => 'lg',
                'align' => 'center',
                'cols' => 3,
                'data' => [
                    'best_badge' => 'Được chọn nhiều nhất',
                    'best_plan_id' => 0,
                    'show_currency_switch' => true,
                ],
            ],
            [
                'id' => 'ent_apps',
                'type' => 'apps',
                'enabled' => true,
                'title' => 'Tương thích hoàn hảo trên mọi nền tảng',
                'subtitle' => 'Hỗ trợ đầy đủ iOS, Android, Windows, macOS và Linux.',
                'badge' => 'Ứng dụng',
                'bg_style' => 'transparent',
                'padding' => 'md',
                'align' => 'center',
                'cols' => 4,
                'data' => ['show_downloads' => true],
            ],
            [
                'id' => 'ent_faq',
                'type' => 'faq',
                'enabled' => true,
                'title' => 'Câu hỏi thường gặp',
                'subtitle' => '',
                'badge' => 'Giải đáp',
                'bg_style' => 'transparent',
                'padding' => 'md',
                'align' => 'center',
                'cols' => 2,
                'data' => ['items' => []],
            ],
            [
                'id' => 'ent_cta',
                'type' => 'cta',
                'enabled' => true,
                'title' => 'Sẵn sàng nâng cấp trải nghiệm kết nối của bạn?',
                'subtitle' => 'Đăng ký tài khoản trong 30 giây và trải nghiệm đường truyền tốc độ cao ngay hôm nay.',
                'badge' => '',
                'bg_style' => 'accent',
                'padding' => 'lg',
                'align' => 'center',
                'cols' => 2,
                'data' => [
                    'btn_label' => 'Mở bảng điều khiển ngay',
                    'btn_url' => '',
                    'secondary_label' => '',
                    'secondary_url' => '',
                ],
            ],
        ];

        return [
            'levals_default' => [
                'code' => 'levals_default',
                'name' => 'Levals Indigo Studio',
                'version' => '2.0.0',
                'author' => 'Levals Studio',
                'description' => 'Giao diện tiêu chuẩn của Levals với tông tím Indigo hiện đại, thanh điều hướng bên trực quan và hiệu ứng cực quang hài hoà.',
                'source' => 'builtin',
                'mode' => 'preset',
                'targets' => ['portal', 'landing'],
                'preview_colors' => ['#4f46e5', '#7c3aed', '#0f172a'],
                'screenshot' => '',
                'update_url' => '',
                'configs' => $this->buildStandardThemeConfigs('#4f46e5', '#7c3aed', 'auto', 'sidebar', '#6366f1'),
                'portal_ui' => [
                    'preset' => 'indigo',
                    'theme' => 'indigo',
                    'accent' => '#4f46e5',
                    'accent_secondary' => '#7c3aed',
                    'default_mode' => 'auto',
                    'font_family' => 'inter',
                    'card_style' => 'solid',
                    'bg_pattern' => 'none',
                    'bg_wallpaper_url' => '',
                    'nav_layout' => 'sidebar',
                    'content_width' => 'standard',
                    'radius' => 'default',
                    'hero_style' => 'gradient',
                    'auth_layout' => 'split',
                ],
                'landing_cfg' => [
                    'theme' => 'aurora',
                    'hero_layout' => 'globe',
                    'hero_accent' => '#6366f1',
                    'font_family' => 'inter',
                    'radius' => 'default',
                    'card_style' => 'glass',
                    'bg_pattern' => 'default',
                    'section_spacing' => 'normal',
                ],
            ],

            'cyber_neon' => [
                'code' => 'cyber_neon',
                'name' => 'Cyberpunk Matrix',
                'version' => '2.0.0',
                'author' => 'Levals Studio',
                'description' => 'Phong cách Cyberpunk tương lai trên nền tối sâu kết hợp ánh sáng Neon Emerald & Cyan, lưới kỹ thuật số và thanh điều hướng nổi Floating Dock.',
                'source' => 'builtin',
                'mode' => 'preset',
                'targets' => ['portal', 'landing'],
                'preview_colors' => ['#10b981', '#06b6d4', '#09090b'],
                'screenshot' => '',
                'update_url' => '',
                'configs' => $this->buildStandardThemeConfigs('#10b981', '#06b6d4', 'dark', 'floating_dock', '#10b981'),
                'portal_ui' => [
                    'preset' => 'emerald',
                    'theme' => 'emerald',
                    'accent' => '#10b981',
                    'accent_secondary' => '#06b6d4',
                    'default_mode' => 'dark',
                    'font_family' => 'space',
                    'card_style' => 'glass',
                    'bg_pattern' => 'grid',
                    'bg_wallpaper_url' => '',
                    'nav_layout' => 'floating_dock',
                    'content_width' => 'standard',
                    'radius' => 'sm',
                    'hero_style' => 'glass',
                    'auth_layout' => 'centered_glass',
                ],
                'landing_cfg' => [
                    'theme' => 'emerald',
                    'hero_layout' => 'globe',
                    'hero_accent' => '#10b981',
                    'font_family' => 'space',
                    'radius' => 'sm',
                    'card_style' => 'glass',
                    'bg_pattern' => 'grid',
                    'section_spacing' => 'normal',
                ],
            ],

            'minimal_swiss' => [
                'code' => 'minimal_swiss',
                'name' => 'Swiss Minimal Light',
                'version' => '2.0.0',
                'author' => 'Levals Studio',
                'description' => 'Ngôn ngữ thiết kế tối giản chuẩn Thuỵ Sĩ trên nền sáng tinh khiết, đường viền sắc nét, độ tương phản cao và thanh điều hướng ngang gọn gàng.',
                'source' => 'builtin',
                'mode' => 'preset',
                'targets' => ['portal', 'landing'],
                'preview_colors' => ['#18181b', '#71717a', '#fafafa'],
                'screenshot' => '',
                'update_url' => '',
                'configs' => $this->buildStandardThemeConfigs('#18181b', '#71717a', 'light', 'topnav', '#18181b'),
                'portal_ui' => [
                    'preset' => 'mono',
                    'theme' => 'mono',
                    'accent' => '#18181b',
                    'accent_secondary' => '#71717a',
                    'default_mode' => 'light',
                    'font_family' => 'inter',
                    'card_style' => 'bordered',
                    'bg_pattern' => 'none',
                    'bg_wallpaper_url' => '',
                    'nav_layout' => 'topnav',
                    'content_width' => 'standard',
                    'radius' => 'sharp',
                    'hero_style' => 'minimal',
                    'auth_layout' => 'card_right',
                ],
                'landing_cfg' => [
                    'theme' => 'light',
                    'hero_layout' => 'centered',
                    'hero_accent' => '#18181b',
                    'font_family' => 'inter',
                    'radius' => 'sharp',
                    'card_style' => 'bordered',
                    'bg_pattern' => 'none',
                    'section_spacing' => 'spacious',
                ],
            ],

            'aurora_bento' => [
                'code' => 'aurora_bento',
                'name' => 'Aurora Bento Glass',
                'version' => '2.0.0',
                'author' => 'Levals Studio',
                'description' => 'Thẻ kính mờ Bento bo tròn mềm mại hoà quyện cùng dải cực quang Violet & Pink sống động, tối ưu trải nghiệm thị giác cao cấp.',
                'source' => 'builtin',
                'mode' => 'preset',
                'targets' => ['portal', 'landing'],
                'preview_colors' => ['#7c3aed', '#ec4899', '#1e1b4b'],
                'screenshot' => '',
                'update_url' => '',
                'configs' => $this->buildStandardThemeConfigs('#7c3aed', '#ec4899', 'dark', 'sidebar', '#7c3aed'),
                'portal_ui' => [
                    'preset' => 'violet',
                    'theme' => 'violet',
                    'accent' => '#7c3aed',
                    'accent_secondary' => '#ec4899',
                    'default_mode' => 'dark',
                    'font_family' => 'jakarta',
                    'card_style' => 'glass',
                    'bg_pattern' => 'aurora',
                    'bg_wallpaper_url' => '',
                    'nav_layout' => 'sidebar',
                    'content_width' => 'standard',
                    'radius' => 'round',
                    'hero_style' => 'glass',
                    'auth_layout' => 'centered_glass',
                ],
                'landing_cfg' => [
                    'theme' => 'violet',
                    'hero_layout' => 'globe',
                    'hero_accent' => '#7c3aed',
                    'font_family' => 'jakarta',
                    'radius' => 'round',
                    'card_style' => 'glass',
                    'bg_pattern' => 'aurora',
                    'section_spacing' => 'normal',
                ],
            ],

            'enterprise_ocean' => [
                'code' => 'enterprise_ocean',
                'name' => 'Enterprise Cloud Ocean',
                'version' => '2.0.0',
                'author' => 'Levals Studio',
                'description' => 'Giao diện chuẩn đám mây doanh nghiệp với sắc xanh đại dương tin cậy, phông Be Vietnam Pro rõ nét, khung rộng và khối thống kê + bảng đối chiếu chuyên sâu.',
                'source' => 'builtin',
                'mode' => 'preset',
                'targets' => ['portal', 'landing'],
                'preview_colors' => ['#0284c7', '#2563eb', '#f8fafc'],
                'screenshot' => '',
                'update_url' => '',
                'configs' => $this->buildStandardThemeConfigs('#0284c7', '#2563eb', 'auto', 'topnav', '#0284c7'),
                'portal_ui' => [
                    'preset' => 'ocean',
                    'theme' => 'ocean',
                    'accent' => '#0284c7',
                    'accent_secondary' => '#2563eb',
                    'default_mode' => 'auto',
                    'font_family' => 'be_vietnam',
                    'card_style' => 'elevated',
                    'bg_pattern' => 'dots',
                    'bg_wallpaper_url' => '',
                    'nav_layout' => 'topnav',
                    'content_width' => 'wide',
                    'radius' => 'default',
                    'hero_style' => 'card',
                    'auth_layout' => 'split',
                ],
                'landing_cfg' => [
                    'theme' => 'ocean',
                    'hero_layout' => 'split',
                    'hero_accent' => '#0284c7',
                    'font_family' => 'be_vietnam',
                    'radius' => 'default',
                    'card_style' => 'elevated',
                    'bg_pattern' => 'dots',
                    'section_spacing' => 'spacious',
                    'blocks' => $enterpriseBlocks,
                ],
            ],
        ];
    }

    protected function readRawSetting(string $key): ?string
    {
        try {
            if (function_exists('setting')) {
                $val = setting($key);
                return $val !== null ? (string)$val : null;
            }
            if (Schema::hasTable('settings')) {
                $val = DB::table('settings')->where('k', $key)->value('v');
                return $val !== null ? (string)$val : null;
            }
        } catch (Throwable) {
        }
        return null;
    }

    protected function writeRawSetting(string $key, string $value): void
    {
        if (function_exists('setSetting')) {
            setSetting($key, $value);
            return;
        }
        if (Schema::hasTable('settings')) {
            DB::table('settings')->updateOrInsert(['k' => $key], ['v' => $value]);
        }
    }

    protected function deleteRawSetting(string $key): void
    {
        try {
            if (Schema::hasTable('settings')) {
                DB::table('settings')->where('k', $key)->delete();
            }
            if (function_exists('cacheDel')) {
                cacheDel('set:' . $key);
            }
        } catch (Throwable) {
        }
    }
}
