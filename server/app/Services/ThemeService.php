<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Dịch vụ đọc, kiểm tra hợp lệ và lưu trữ cấu hình giao diện Cổng khách hàng (`pt_portal_ui`).
 * Làm sạch nghiêm ngặt các liên kết và mã `custom_css` để chống chèn mã độc (XSS / CSS Injection).
 */
class ThemeService
{
    /** Tên khoá trong bảng `settings` lưu cấu hình JSON giao diện cổng khách */
    public const SETTING_KEY = 'pt_portal_ui';

    /** Các bảng màu cài sẵn hợp lệ của Cổng khách hàng */
    private const ALLOWED_PRESETS = [
        'default', 'indigo', 'ocean', 'emerald', 'violet', 'rose', 'amber', 'mono', 'cyber',
    ];

    /** Các chế độ sáng/tối mặc định hợp lệ */
    private const ALLOWED_MODES = ['auto', 'system', 'light', 'dark'];

    /** Các bố cục thanh điều hướng hợp lệ */
    private const ALLOWED_NAV_LAYOUTS = ['sidebar', 'topnav', 'topbar', 'compact'];

    /** Các mức độ bo góc hợp lệ */
    private const ALLOWED_RADII = ['sharp', 'default', 'round', 'none', 'sm', 'md', 'lg', 'xl', 'full'];

    /** Các kiểu thẻ chính đầu trang tổng quan hợp lệ */
    private const ALLOWED_HERO_STYLES = ['gradient', 'glass', 'minimal', 'card', 'banner'];

    /**
     * Bộ giá trị mặc định đầy đủ cho cấu hình giao diện cổng khách `pt_portal_ui`.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            'preset' => 'indigo',
            'theme' => 'indigo',
            'accent' => '#4f46e5',
            'default_mode' => 'auto',
            'nav_layout' => 'sidebar',
            'radius' => 'default',
            'hero_style' => 'gradient',
            'animations' => true,
            'hidden_menus' => [],
            'menu_labels' => [],
            'welcome_on' => false,
            'welcome_title' => '',
            'welcome_body' => '',
            'welcome_btn' => '',
            'welcome_url' => '',
            'show_rewards' => true,
            'show_quick_import' => true,
            'show_notices' => true,
            'support_url' => '',
            'support_label' => '',
            'custom_css' => '',
        ];
    }

    /**
     * Đọc cấu hình `pt_portal_ui` hiện tại từ CSDL và hợp nhất với các giá trị mặc định.
     *
     * @return array<string, mixed>
     */
    public function get(): array
    {
        $raw = $this->readRawSetting(self::SETTING_KEY);
        $decoded = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            return $this->defaults();
        }
        return $this->normalize($decoded);
    }

    /** Bí danh tương thích cho ptPublicCfg() */
    public function getPortalUi(): array
    {
        return $this->get();
    }

    /**
     * Kiểm tra tính hợp lệ, làm sạch dữ liệu và lưu cấu hình `pt_portal_ui` vào CSDL.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function save(array $input): array
    {
        $current = $this->get();
        $merged = array_replace($current, $input);
        $clean = $this->normalize($merged);
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $this->writeRawSetting(self::SETTING_KEY, $json);
        return $clean;
    }

    /**
     * Đặt lại cấu hình `pt_portal_ui` về mặc định gốc.
     *
     * @return array<string, mixed>
     */
    public function reset(): array
    {
        $defaults = $this->defaults();
        $json = json_encode($defaults, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $this->writeRawSetting(self::SETTING_KEY, $json);
        return $defaults;
    }

    /**
     * Chuẩn hoá, kiểm tra kiểu dữ liệu và làm sạch các trường của `pt_portal_ui`.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function normalize(array $data): array
    {
        $def = $this->defaults();

        // Đồng bộ khoá preset và theme để tương thích cả hai phía API và giao diện
        $rawPreset = strtolower(trim((string)($data['preset'] ?? $data['theme'] ?? $def['preset'])));
        if (isset($data['theme']) && !isset($data['preset'])) {
            $rawPreset = strtolower(trim((string)$data['theme']));
        } elseif (isset($data['preset']) && isset($data['theme']) && $data['theme'] !== $def['theme']) {
            $rawPreset = strtolower(trim((string)$data['theme']));
        }
        if (!in_array($rawPreset, self::ALLOWED_PRESETS, true)) {
            $rawPreset = $def['preset'];
        }

        $accent = trim((string)($data['accent'] ?? $def['accent']));
        if ($accent !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $accent)) {
            $accent = $def['accent'];
        }

        $defaultMode = strtolower(trim((string)($data['default_mode'] ?? $def['default_mode'])));
        if (!in_array($defaultMode, self::ALLOWED_MODES, true)) {
            $defaultMode = $def['default_mode'];
        }

        $navLayout = strtolower(trim((string)($data['nav_layout'] ?? $def['nav_layout'])));
        if (!in_array($navLayout, self::ALLOWED_NAV_LAYOUTS, true)) {
            $navLayout = $def['nav_layout'];
        }

        $radius = strtolower(trim((string)($data['radius'] ?? $def['radius'])));
        if (!in_array($radius, self::ALLOWED_RADII, true)) {
            $radius = $def['radius'];
        }

        $heroStyle = strtolower(trim((string)($data['hero_style'] ?? $def['hero_style'])));
        if (!in_array($heroStyle, self::ALLOWED_HERO_STYLES, true)) {
            $heroStyle = $def['hero_style'];
        }

        // Làm sạch danh sách mã mục menu bị ẩn
        $hiddenMenus = [];
        if (isset($data['hidden_menus']) && is_array($data['hidden_menus'])) {
            foreach (array_slice($data['hidden_menus'], 0, 30) as $mKey) {
                if (!is_string($mKey) && !is_numeric($mKey)) {
                    continue;
                }
                $k = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$mKey) ?? '';
                if ($k !== '' && !in_array($k, $hiddenMenus, true)) {
                    $hiddenMenus[] = mb_substr($k, 0, 40);
                }
            }
        }

        // Làm sạch nhãn đổi tên cho các mục menu
        $menuLabels = [];
        if (isset($data['menu_labels']) && is_array($data['menu_labels'])) {
            $count = 0;
            foreach ($data['menu_labels'] as $mKey => $mLabel) {
                if ($count >= 30 || (!is_string($mKey) && !is_numeric($mKey))) {
                    continue;
                }
                $cleanKey = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$mKey) ?? '';
                $cleanLabel = LandingService::cleanText($mLabel, 60);
                if ($cleanKey !== '' && $cleanLabel !== '') {
                    $menuLabels[mb_substr($cleanKey, 0, 40)] = $cleanLabel;
                    $count++;
                }
            }
        }

        return [
            'preset' => $rawPreset,
            'theme' => $rawPreset,
            'accent' => $accent,
            'default_mode' => $defaultMode,
            'nav_layout' => $navLayout,
            'radius' => $radius,
            'hero_style' => $heroStyle,
            'animations' => LandingService::toBool($data['animations'] ?? $def['animations']),
            'hidden_menus' => $hiddenMenus,
            'menu_labels' => $menuLabels,
            'welcome_on' => LandingService::toBool($data['welcome_on'] ?? $def['welcome_on']),
            'welcome_title' => LandingService::cleanText($data['welcome_title'] ?? '', 160),
            'welcome_body' => LandingService::cleanText($data['welcome_body'] ?? '', 1000),
            'welcome_btn' => LandingService::cleanText($data['welcome_btn'] ?? '', 60),
            'welcome_url' => LandingService::sanitizeUrl((string)($data['welcome_url'] ?? '')),
            'show_rewards' => LandingService::toBool($data['show_rewards'] ?? $def['show_rewards']),
            'show_quick_import' => LandingService::toBool($data['show_quick_import'] ?? $def['show_quick_import']),
            'show_notices' => LandingService::toBool($data['show_notices'] ?? $def['show_notices']),
            'support_url' => LandingService::sanitizeUrl((string)($data['support_url'] ?? '')),
            'support_label' => LandingService::cleanText($data['support_label'] ?? '', 80),
            'custom_css' => LandingService::sanitizeCss((string)($data['custom_css'] ?? '')),
        ];
    }

    /**
     * Đọc một khoá từ bảng `settings`.
     */
    protected function readRawSetting(string $key): ?string
    {
        try {
            if (function_exists('setting')) {
                return setting($key);
            }
            if (Schema::hasTable('settings')) {
                $val = DB::table('settings')->where('k', $key)->value('v');
                return $val !== null ? (string)$val : null;
            }
        } catch (Throwable) {
        }
        return null;
    }

    /**
     * Lưu một khoá vào bảng `settings`.
     */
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
}
