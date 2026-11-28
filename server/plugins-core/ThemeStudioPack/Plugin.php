<?php

declare(strict_types=1);

namespace Plugin\ThemeStudioPack;

use App\Services\Plugin\AbstractPlugin;
use App\Services\ThemePackageService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Plugin tích hợp sẵn: Bộ Giao Diện Cao Cấp (Theme Studio Pack).
 * Cung cấp hai gói giao diện hạng sang (`midnight_obsidian` & `sakura_glass`) đóng gói trong thư mục `themes/`
 * và tự động đồng bộ cấu hình giao diện khi cài đặt hoặc nâng cấp Plugin.
 */
class Plugin extends AbstractPlugin
{
    /**
     * Khởi chạy plugin: đăng ký bộ lọc bổ sung cờ hiệu ứng cho cấu hình công khai Cổng khách hàng.
     */
    public function boot(): void
    {
        $this->filter('portal.public_config', [$this, 'decoratePublicConfig'], 20);
    }

    /**
     * Gắn siêu dữ liệu hiệu ứng nhẹ vào `plugins.theme_studio_pack` khi bật `seasonal_sparkles`.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function decoratePublicConfig(array $config): array
    {
        if ((bool)$this->getConfig('seasonal_sparkles', false)) {
            if (!isset($config['plugins']) || !is_array($config['plugins'])) {
                $config['plugins'] = [];
            }
            $config['plugins']['theme_studio_pack'] = [
                'seasonal_sparkles' => true,
            ];
        }
        return $config;
    }

    /**
     * Đồng bộ giao diện đang kích hoạt ngay khi cài đặt Plugin (nếu bật `auto_sync_on_upgrade`).
     */
    public function install(): void
    {
        $this->syncBundledActiveThemes();
    }

    /**
     * Tự động áp dụng bản cập nhật giao diện mới khi nâng cấp phiên bản Plugin.
     */
    public function update(string $oldVersion = '', string $newVersion = ''): void
    {
        $this->syncBundledActiveThemes();
    }

    /**
     * Quét thư mục `themes/` của plugin và đồng bộ lại những mã giao diện nào đang được kích hoạt.
     */
    protected function syncBundledActiveThemes(): void
    {
        if (!(bool)$this->getConfig('auto_sync_on_upgrade', true)) {
            return;
        }
        if (!class_exists(ThemePackageService::class)) {
            return;
        }

        try {
            $svc = app(ThemePackageService::class);
            $themesDir = $this->getBasePath() . '/themes';
            if (!is_dir($themesDir)) {
                return;
            }

            $entries = @scandir($themesDir) ?: [];
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
                    continue;
                }
                $manifestFile = $themesDir . '/' . $entry . '/config.json';
                if (!is_file($manifestFile)) {
                    continue;
                }
                $manifest = json_decode((string)@file_get_contents($manifestFile), true);
                $themeCode = is_array($manifest) && !empty($manifest['code'])
                    ? strtolower(trim((string)$manifest['code']))
                    : strtolower($entry);

                if ($themeCode !== '') {
                    $svc->syncActiveFromSource($themeCode);
                }
            }
        } catch (Throwable $e) {
            Log::warning('[Plugin\ThemeStudioPack] Không thể đồng bộ theme khi nâng cấp: ' . $e->getMessage());
        }
    }
}
