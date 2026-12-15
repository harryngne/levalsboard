<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Dịch vụ đọc, kiểm tra hợp lệ và lưu trữ cấu hình giao diện Cổng khách hàng (`pt_portal_ui`).
 * Hỗ trợ hệ thống Design Tokens toàn diện, sắp xếp bố cục Menu/Dashboard, khối tuỳ chỉnh (`custom_blocks`)
 * và làm sạch nghiêm ngặt liên kết + `custom_css` để chống chèn mã độc (XSS / CSS Injection).
 */
class ThemeService
{
    /** Tên khoá trong bảng `settings` lưu cấu hình JSON giao diện cổng khách */
    public const SETTING_KEY = 'pt_portal_ui';

    /** Các bảng màu cài sẵn hợp lệ của Cổng khách hàng */
    public const ALLOWED_PRESETS = [
        'default', 'indigo', 'ocean', 'emerald', 'violet', 'rose', 'amber', 'mono', 'cyber',
    ];

    /** Các phông chữ hợp lệ */
    public const ALLOWED_FONTS = [
        'system', 'inter', 'jakarta', 'be_vietnam', 'space', 'mono',
    ];

    /** Các chế độ sáng/tối mặc định hợp lệ */
    public const ALLOWED_MODES = ['auto', 'system', 'light', 'dark'];

    /** Các bố cục thanh điều hướng hợp lệ (bao gồm cả thanh neo nổi `floating_dock`) */
    public const ALLOWED_NAV_LAYOUTS = ['sidebar', 'topnav', 'floating_dock', 'topbar', 'compact'];

    /** Các kiểu thẻ giao diện hợp lệ */
    public const ALLOWED_CARD_STYLES = ['solid', 'glass', 'bordered', 'elevated', 'flat'];

    /** Các kiểu hoạ tiết nền hoặc hình nền hợp lệ */
    public const ALLOWED_BG_PATTERNS = ['none', 'dots', 'grid', 'aurora', 'wallpaper'];

    /** Các độ rộng khung nội dung chính hợp lệ */
    public const ALLOWED_CONTENT_WIDTHS = ['compact', 'standard', 'wide'];

    /** Các bố cục màn hình Đăng nhập / Đăng ký hợp lệ */
    public const ALLOWED_AUTH_LAYOUTS = ['split', 'centered_glass', 'card_right'];

    /** Các mức độ bo góc hợp lệ */
    public const ALLOWED_RADII = ['sharp', 'default', 'round', 'none', 'sm', 'md', 'lg', 'xl', 'full'];

    /** Các kiểu thẻ chính đầu trang tổng quan hợp lệ */
    public const ALLOWED_HERO_STYLES = ['gradient', 'glass', 'minimal', 'card', 'banner'];

    /** Thứ tự chuẩn mặc định của 6 khu vực trên trang Tổng quan khách hàng (ưu tiên Thông báo trên đầu) */
    public const DEFAULT_DASHBOARD_ORDER = [
        'notices',
        'welcome',
        'custom_blocks',
        'hero_status',
        'quick_import',
        'rewards',
    ];

    /** Thứ tự mặc định cũ trước v2.18.5 — tự động nâng cấp đưa notices lên đầu nếu chưa bị tuỳ chỉnh riêng */
    private const LEGACY_DEFAULT_ORDERS = [
        ['welcome', 'custom_blocks', 'hero_status', 'quick_import', 'rewards', 'notices'],
        ['welcome', 'hero_status', 'custom_blocks', 'rewards', 'quick_import', 'notices'],
    ];

    /** Vị trí hiển thị hợp lệ của khối tuỳ chỉnh trên Dashboard */
    private const ALLOWED_BLOCK_POSITIONS = ['top', 'after_hero', 'bottom'];

    /** Kiểu trang trí hợp lệ của khối tuỳ chỉnh trên Dashboard */
    private const ALLOWED_BLOCK_STYLES = ['gradient', 'glass', 'card', 'outline', 'warning'];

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
            'accent_secondary' => '',
            'font_family' => 'system',
            'default_mode' => 'auto',
            'card_style' => 'solid',
            'bg_pattern' => 'none',
            'bg_wallpaper_url' => '',
            'bg_blur' => 12,
            'nav_layout' => 'sidebar',
            'content_width' => 'standard',
            'radius' => 'default',
            'hero_style' => 'gradient',
            'animations' => true,
            'auth_layout' => 'split',
            'auth_title' => '',
            'auth_subtitle' => '',
            'menu_order' => [],
            'hidden_menus' => [],
            'menu_labels' => [],
            'dashboard_order' => self::DEFAULT_DASHBOARD_ORDER,
            'custom_blocks' => [],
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
        } elseif (isset($data['preset']) && isset($data['theme']) && $data['theme'] !== $def['theme'] && $data['preset'] === $def['preset']) {
            $rawPreset = strtolower(trim((string)$data['theme']));
        }
        if (!in_array($rawPreset, self::ALLOWED_PRESETS, true)) {
            $rawPreset = $def['preset'];
        }

        $accent = trim((string)($data['accent'] ?? $def['accent']));
        if ($accent !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/D', $accent)) {
            $accent = $def['accent'];
        }

        $accentSecondary = trim((string)($data['accent_secondary'] ?? $def['accent_secondary']));
        if ($accentSecondary !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/D', $accentSecondary)) {
            $accentSecondary = '';
        }

        $fontFamily = strtolower(trim((string)($data['font_family'] ?? $def['font_family'])));
        if (!in_array($fontFamily, self::ALLOWED_FONTS, true)) {
            $fontFamily = $def['font_family'];
        }

        $defaultMode = strtolower(trim((string)($data['default_mode'] ?? $def['default_mode'])));
        if (!in_array($defaultMode, self::ALLOWED_MODES, true)) {
            $defaultMode = $def['default_mode'];
        }

        $cardStyle = strtolower(trim((string)($data['card_style'] ?? $def['card_style'])));
        if (!in_array($cardStyle, self::ALLOWED_CARD_STYLES, true)) {
            $cardStyle = $def['card_style'];
        }

        $bgPattern = strtolower(trim((string)($data['bg_pattern'] ?? $def['bg_pattern'])));
        if (!in_array($bgPattern, self::ALLOWED_BG_PATTERNS, true)) {
            $bgPattern = $def['bg_pattern'];
        }

        $bgWallpaperUrl = LandingService::sanitizeUrl((string)($data['bg_wallpaper_url'] ?? ''));

        $rawBlur = $data['bg_blur'] ?? $def['bg_blur'];
        $bgBlur = is_numeric($rawBlur) ? (int)$rawBlur : (int)$def['bg_blur'];
        $bgBlur = max(0, min(24, $bgBlur));

        $navLayout = strtolower(trim((string)($data['nav_layout'] ?? $def['nav_layout'])));
        if (!in_array($navLayout, self::ALLOWED_NAV_LAYOUTS, true)) {
            $navLayout = $def['nav_layout'];
        }

        $contentWidth = strtolower(trim((string)($data['content_width'] ?? $def['content_width'])));
        if (!in_array($contentWidth, self::ALLOWED_CONTENT_WIDTHS, true)) {
            $contentWidth = $def['content_width'];
        }

        $radius = strtolower(trim((string)($data['radius'] ?? $def['radius'])));
        if (!in_array($radius, self::ALLOWED_RADII, true)) {
            $radius = $def['radius'];
        }

        $heroStyle = strtolower(trim((string)($data['hero_style'] ?? $def['hero_style'])));
        if (!in_array($heroStyle, self::ALLOWED_HERO_STYLES, true)) {
            $heroStyle = $def['hero_style'];
        }

        $authLayout = strtolower(trim((string)($data['auth_layout'] ?? $def['auth_layout'])));
        if (!in_array($authLayout, self::ALLOWED_AUTH_LAYOUTS, true)) {
            $authLayout = $def['auth_layout'];
        }

        // Làm sạch thứ tự menu tuỳ chỉnh (tối đa 25 mục, không trùng lặp)
        $menuOrder = [];
        if (isset($data['menu_order']) && is_array($data['menu_order'])) {
            foreach ($data['menu_order'] as $mKey) {
                if (count($menuOrder) >= 25) {
                    break;
                }
                if (!is_string($mKey) && !is_numeric($mKey)) {
                    continue;
                }
                $k = trim((string)$mKey);
                if (preg_match('/^[a-zA-Z0-9_-]{1,40}$/D', $k) && !in_array($k, $menuOrder, true)) {
                    $menuOrder[] = $k;
                }
            }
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

        // Chuẩn hoá thứ tự các khu vực trên Dashboard (tự động bù các mục còn thiếu vào cuối)
        $dashboardOrder = [];
        if (isset($data['dashboard_order']) && is_array($data['dashboard_order'])) {
            foreach ($data['dashboard_order'] as $sec) {
                if (!is_string($sec)) {
                    continue;
                }
                $secKey = strtolower(trim($sec));
                if (in_array($secKey, self::DEFAULT_DASHBOARD_ORDER, true) && !in_array($secKey, $dashboardOrder, true)) {
                    $dashboardOrder[] = $secKey;
                }
            }
        }
        foreach (self::DEFAULT_DASHBOARD_ORDER as $reqSec) {
            if (!in_array($reqSec, $dashboardOrder, true)) {
                $dashboardOrder[] = $reqSec;
            }
        }
        if (in_array($dashboardOrder, self::LEGACY_DEFAULT_ORDERS, true)) {
            $dashboardOrder = self::DEFAULT_DASHBOARD_ORDER;
        }

        // Chuẩn hoá danh sách khối tuỳ chỉnh cho Dashboard khách hàng (tối đa 12 khối)
        $customBlocks = $this->normalizeCustomBlocks($data['custom_blocks'] ?? []);

        return [
            'preset' => $rawPreset,
            'theme' => $rawPreset,
            'accent' => $accent,
            'accent_secondary' => $accentSecondary,
            'font_family' => $fontFamily,
            'default_mode' => $defaultMode,
            'card_style' => $cardStyle,
            'bg_pattern' => $bgPattern,
            'bg_wallpaper_url' => $bgWallpaperUrl,
            'bg_blur' => $bgBlur,
            'nav_layout' => $navLayout,
            'content_width' => $contentWidth,
            'radius' => $radius,
            'hero_style' => $heroStyle,
            'animations' => LandingService::toBool($data['animations'] ?? $def['animations']),
            'auth_layout' => $authLayout,
            'auth_title' => LandingService::cleanText($data['auth_title'] ?? '', 140),
            'auth_subtitle' => LandingService::cleanText($data['auth_subtitle'] ?? '', 300),
            'menu_order' => $menuOrder,
            'hidden_menus' => $hiddenMenus,
            'menu_labels' => $menuLabels,
            'dashboard_order' => $dashboardOrder,
            'custom_blocks' => $customBlocks,
            'welcome_on' => LandingService::toBool($data['welcome_on'] ?? $def['welcome_on']),
            'welcome_title' => LandingService::cleanText($data['welcome_title'] ?? '', 160),
            'welcome_body' => LandingService::cleanMultilineText($data['welcome_body'] ?? '', 1000),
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
     * Làm sạch mảng các khối tuỳ chỉnh hiển thị trên trang Tổng quan của khách hàng (tối đa 12 khối).
     *
     * @return array<int, array<string, mixed>>
     */
    protected function normalizeCustomBlocks(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        $usedIds = [];

        foreach ($raw as $item) {
            if (count($out) >= 12) {
                break;
            }
            if (!is_array($item)) {
                continue;
            }

            $rawId = trim((string)($item['id'] ?? ''));
            $cleanId = preg_replace('/[^a-zA-Z0-9_-]/', '', $rawId) ?? '';
            if (strlen($cleanId) < 2 || strlen($cleanId) > 40) {
                $cleanId = 'cblk_' . (count($out) + 1);
            }
            if (isset($usedIds[$cleanId])) {
                $cleanId = mb_substr($cleanId, 0, 32) . '_' . (count($out) + 1);
            }
            $usedIds[$cleanId] = true;

            $pos = strtolower(trim((string)($item['position'] ?? 'after_hero')));
            if (!in_array($pos, self::ALLOWED_BLOCK_POSITIONS, true)) {
                $pos = 'after_hero';
            }

            $style = strtolower(trim((string)($item['style'] ?? 'card')));
            if (!in_array($style, self::ALLOWED_BLOCK_STYLES, true)) {
                $style = 'card';
            }

            $out[] = [
                'id' => $cleanId,
                'enabled' => LandingService::toBool($item['enabled'] ?? true),
                'position' => $pos,
                'style' => $style,
                'badge' => LandingService::cleanText($item['badge'] ?? '', 60),
                'title' => LandingService::cleanText($item['title'] ?? '', 140),
                'body' => LandingService::cleanMultilineText($item['body'] ?? '', 1000),
                'btn_label' => LandingService::cleanText($item['btn_label'] ?? '', 60),
                'btn_url' => LandingService::sanitizeUrl((string)($item['btn_url'] ?? '')),
                'image_url' => LandingService::sanitizeUrl((string)($item['image_url'] ?? '')),
            ];
        }

        return $out;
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
