<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Dịch vụ đọc, kiểm tra hợp lệ, làm sạch bảo mật (URL, CSS & khối động) và lưu trữ cấu hình trang giới thiệu (`pt_landing_cfg`).
 * Hỗ trợ đồng thời mô hình khối động kiểu WordPress/Elementor (`blocks`) và đồng bộ ngược hai chiều với các trường phẳng cổ điển (phục vụ SEO tĩnh).
 */
class LandingService
{
    /** Tên khoá trong bảng `settings` lưu cấu hình JSON của trang Landing */
    public const SETTING_KEY = 'pt_landing_cfg';

    /** Số lượng khối tối đa cho phép trên trang giới thiệu */
    public const MAX_BLOCKS = 30;

    /** Danh sách 11 loại khối động hợp lệ của Visual Builder */
    public const ALLOWED_BLOCK_TYPES = [
        'hero',
        'stats',
        'features',
        'steps',
        'pricing',
        'comparison',
        'testimonials',
        'apps',
        'faq',
        'rich_content',
        'cta',
    ];

    /** Danh sách các biểu tượng tính năng hợp lệ */
    public const ALLOWED_ICONS = [
        'gauge', 'layers', 'smartphone', 'qrcode', 'zap', 'lifebuoy',
        'shield', 'globe', 'lock', 'rocket', 'cpu', 'sparkles',
    ];

    /** Danh sách chủ đề màu hợp lệ cho trang giới thiệu */
    public const ALLOWED_THEMES = [
        'aurora', 'ocean', 'emerald', 'sunset', 'violet', 'light', 'dark', 'glass', 'minimal',
        'cyber', 'rose', 'amber', 'mono',
    ];

    /** Danh sách bố cục phần đầu trang (Hero) hợp lệ */
    public const ALLOWED_HERO_LAYOUTS = [
        'globe', 'image', 'centered', 'split', 'center', 'minimal',
    ];

    /** Danh sách bố cục chuẩn hoá cho khối Hero trong Visual Builder */
    private const ALLOWED_BLOCK_HERO_LAYOUTS = [
        'globe', 'image', 'centered', 'split',
    ];

    /** Danh sách phông chữ toàn cục hợp lệ */
    public const ALLOWED_FONTS = [
        'system', 'inter', 'jakarta', 'be_vietnam', 'space', 'mono',
    ];

    /** Danh sách độ bo góc toàn cục hợp lệ */
    public const ALLOWED_RADII = [
        'sharp', 'sm', 'default', 'round',
    ];

    /** Danh sách kiểu thẻ (card) hợp lệ */
    public const ALLOWED_CARD_STYLES = [
        'glass', 'solid', 'bordered', 'elevated', 'flat',
    ];

    /** Danh sách hoạ tiết nền hợp lệ */
    public const ALLOWED_BG_PATTERNS = [
        'default', 'none', 'dots', 'grid', 'aurora',
    ];

    /** Danh sách khoảng cách giữa các phân đoạn hợp lệ */
    public const ALLOWED_SPACINGS = [
        'compact', 'normal', 'spacious',
    ];

    /** Danh sách kiểu nền từng khối hợp lệ */
    private const ALLOWED_BLOCK_BG_STYLES = [
        'transparent', 'subtle', 'card', 'gradient', 'accent',
    ];

    /** Danh sách độ đệm dọc từng khối hợp lệ */
    private const ALLOWED_BLOCK_PADDINGS = [
        'sm', 'md', 'lg',
    ];

    /** Danh sách căn lề tiêu đề từng khối hợp lệ */
    private const ALLOWED_BLOCK_ALIGNS = [
        'left', 'center',
    ];

    /** Danh sách số cột lưới từng khối hợp lệ */
    private const ALLOWED_BLOCK_COLS = [2, 3, 4];

    /** Danh sách vị trí ảnh trong khối nội dung phong phú (`rich_content`) */
    private const ALLOWED_IMAGE_POS = ['left', 'right', 'top', 'none'];

    /**
     * Bộ giá trị mặc định đầy đủ cho toàn bộ cấu hình trang giới thiệu (bao gồm cả Design Tokens và danh sách `blocks`).
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        $base = [
            'show_on_main' => false,
            'theme' => 'aurora',
            'font_family' => 'system',
            'radius' => 'default',
            'card_style' => 'glass',
            'bg_pattern' => 'default',
            'section_spacing' => 'normal',
            'hero_layout' => 'globe',
            'hero_image' => '',
            'hero_accent' => '#6366f1',
            'accent_secondary' => '',
            'hero_bg_color' => '',
            'hero_text_color' => '',
            'page_bg_color' => '',
            'page_text_color' => '',
            'card_bg_color' => '',
            'show_grid' => true,
            'enable_tilt' => true,
            'announce_on' => false,
            'announce_text' => '',
            'announce_cta' => '',
            'announce_url' => '',
            'badge' => '',
            'cta_primary' => '',
            'cta_secondary' => '',
            'float_badge_1' => '',
            'float_badge_2' => '',
            'features_on' => true,
            'features_title' => '',
            'features_sub' => '',
            'features' => [
                [
                    'icon' => 'gauge',
                    'title' => 'Nhanh và ổn định',
                    'desc' => 'Node băng thông lớn, tự chọn đường nhanh nhất; xem phim 4K, chơi game, gọi video mượt mà.',
                ],
                [
                    'icon' => 'layers',
                    'title' => 'Giao thức hiện đại',
                    'desc' => 'VLESS Reality, Hysteria2, Trojan, Shadowsocks 2022, TUIC — khó bị chặn, độ trễ thấp.',
                ],
                [
                    'icon' => 'smartphone',
                    'title' => 'Mọi thiết bị',
                    'desc' => 'iPhone, Android, Windows, macOS, Linux — một tài khoản dùng cho cả nhà theo số thiết bị của gói.',
                ],
                [
                    'icon' => 'qrcode',
                    'title' => 'Nạp tiền tự động',
                    'desc' => 'Chuyển khoản VietQR, tiền về là cộng ví trong 1–2 phút, kể cả nửa đêm.',
                ],
                [
                    'icon' => 'zap',
                    'title' => 'Nhập một chạm',
                    'desc' => 'Bấm nút là cấu hình tự vào Shadowrocket, Stash, Clash, sing-box, Hiddify…',
                ],
                [
                    'icon' => 'lifebuoy',
                    'title' => 'Hỗ trợ tận tình',
                    'desc' => 'Gửi yêu cầu hỗ trợ ngay trong bảng điều khiển hoặc nhắn qua Telegram.',
                ],
            ],
            'steps_on' => true,
            'steps_title' => '',
            'steps_cta' => '',
            'steps' => [
                [
                    'title' => 'Tạo tài khoản',
                    'desc' => 'Chỉ cần email — mất chưa tới một phút.',
                ],
                [
                    'title' => 'Nạp tiền & chọn gói',
                    'desc' => 'Quét mã VietQR, ví cộng tự động rồi chọn gói phù hợp.',
                ],
                [
                    'title' => 'Nhập vào ứng dụng',
                    'desc' => 'Bấm “Nhập một chạm” cho app bạn dùng và bắt đầu kết nối.',
                ],
            ],
            'pricing_on' => true,
            'pricing_title' => '',
            'pricing_sub' => '',
            'best_badge' => '',
            'best_plan_id' => 0,
            'apps_on' => true,
            'apps_title' => '',
            'apps_sub' => '',
            'faq_on' => true,
            'faq_title' => '',
            'faq_items' => [],
            'cta_bottom_on' => true,
            'cta_bottom_title' => '',
            'cta_bottom_sub' => '',
            'cta_bottom_btn' => '',
            'nav_links' => [],
            'footer_links' => [],
            'custom_css' => '',
        ];

        $base['blocks'] = $this->buildDefaultBlocksFromLegacy($base);
        return $base;
    }

    /**
     * Đọc cấu hình trang giới thiệu hiện tại và hợp nhất với giá trị mặc định.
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

    /** Bí danh tương thích cho ptPublicCfg() / ptLandingOut() */
    public function getConfig(): array
    {
        return $this->get();
    }

    /**
     * Kiểm tra tính hợp lệ, làm sạch URL/CSS/khối động và lưu cấu hình `pt_landing_cfg` vào CSDL.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function save(array $input): array
    {
        $current = $this->get();
        $merged = array_replace($current, $input);

        // Nếu phía gọi chỉ cập nhật các trường phẳng legacy mà không gửi kèm `blocks`, đồng bộ thay đổi đó vào danh sách khối hiện có
        if (!array_key_exists('blocks', $input) && !empty($current['blocks']) && is_array($current['blocks'])) {
            $merged['blocks'] = $this->patchBlocksFromFlatInput($current['blocks'], $input);
        }

        $clean = $this->normalize($merged);
        $json = json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $this->writeRawSetting(self::SETTING_KEY, $json);
        return $clean;
    }

    /**
     * Khôi phục cấu hình `pt_landing_cfg` về mặc định gốc.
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
     * Chuẩn hoá và làm sạch toàn bộ các trường của `pt_landing_cfg` (Design Tokens, trường legacy và danh sách `blocks`).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function normalize(array $data): array
    {
        $def = $this->defaults();

        $theme = strtolower(trim((string)($data['theme'] ?? $def['theme'])));
        if (!in_array($theme, self::ALLOWED_THEMES, true)) {
            $theme = $def['theme'];
        }

        $fontFamily = strtolower(trim((string)($data['font_family'] ?? $def['font_family'])));
        if (!in_array($fontFamily, self::ALLOWED_FONTS, true)) {
            $fontFamily = $def['font_family'];
        }

        $radius = strtolower(trim((string)($data['radius'] ?? $def['radius'])));
        if (!in_array($radius, self::ALLOWED_RADII, true)) {
            $radius = $def['radius'];
        }

        $cardStyle = strtolower(trim((string)($data['card_style'] ?? $def['card_style'])));
        if (!in_array($cardStyle, self::ALLOWED_CARD_STYLES, true)) {
            $cardStyle = $def['card_style'];
        }

        $bgPattern = strtolower(trim((string)($data['bg_pattern'] ?? $def['bg_pattern'])));
        if (!in_array($bgPattern, self::ALLOWED_BG_PATTERNS, true)) {
            $bgPattern = $def['bg_pattern'];
        }

        $sectionSpacing = strtolower(trim((string)($data['section_spacing'] ?? $def['section_spacing'])));
        if (!in_array($sectionSpacing, self::ALLOWED_SPACINGS, true)) {
            $sectionSpacing = $def['section_spacing'];
        }

        $heroLayout = strtolower(trim((string)($data['hero_layout'] ?? $def['hero_layout'])));
        if (!in_array($heroLayout, self::ALLOWED_HERO_LAYOUTS, true)) {
            $heroLayout = $def['hero_layout'];
        }

        $heroAccent = self::sanitizeHexColor($data['hero_accent'] ?? '');
        if ($heroAccent === '') {
            $heroAccent = (string)$def['hero_accent'];
        }

        // Làm sạch danh sách thẻ tính năng
        $features = [];
        if (isset($data['features']) && is_array($data['features'])) {
            $features = self::sanitizeFeatureItems($data['features']);
        } else {
            $features = $def['features'];
        }

        // Làm sạch danh sách các bước hướng dẫn
        $steps = [];
        if (isset($data['steps']) && is_array($data['steps'])) {
            $steps = self::sanitizeStepItems($data['steps']);
        } else {
            $steps = $def['steps'];
        }

        // Làm sạch danh sách hỏi đáp FAQ
        $faqItems = isset($data['faq_items']) && is_array($data['faq_items'])
            ? self::sanitizeFaqItems($data['faq_items'])
            : [];

        $out = [
            'show_on_main' => self::toBool($data['show_on_main'] ?? $def['show_on_main']),
            'theme' => $theme,
            'font_family' => $fontFamily,
            'radius' => $radius,
            'card_style' => $cardStyle,
            'bg_pattern' => $bgPattern,
            'section_spacing' => $sectionSpacing,
            'hero_layout' => $heroLayout,
            'hero_image' => self::sanitizeUrl((string)($data['hero_image'] ?? '')),
            'hero_accent' => $heroAccent,
            'accent_secondary' => self::sanitizeHexColor($data['accent_secondary'] ?? ''),
            'hero_bg_color' => self::sanitizeHexColor($data['hero_bg_color'] ?? ''),
            'hero_text_color' => self::sanitizeHexColor($data['hero_text_color'] ?? ''),
            'page_bg_color' => self::sanitizeHexColor($data['page_bg_color'] ?? ''),
            'page_text_color' => self::sanitizeHexColor($data['page_text_color'] ?? ''),
            'card_bg_color' => self::sanitizeHexColor($data['card_bg_color'] ?? ''),
            'show_grid' => self::toBool($data['show_grid'] ?? $def['show_grid']),
            'enable_tilt' => self::toBool($data['enable_tilt'] ?? $def['enable_tilt']),
            'announce_on' => self::toBool($data['announce_on'] ?? $def['announce_on']),
            'announce_text' => self::cleanText($data['announce_text'] ?? '', 240),
            'announce_cta' => self::cleanText($data['announce_cta'] ?? '', 60),
            'announce_url' => self::sanitizeUrl((string)($data['announce_url'] ?? '')),
            'badge' => self::cleanText($data['badge'] ?? '', 120),
            'cta_primary' => self::cleanText($data['cta_primary'] ?? '', 80),
            'cta_secondary' => self::cleanText($data['cta_secondary'] ?? '', 80),
            'float_badge_1' => self::cleanText($data['float_badge_1'] ?? '', 80),
            'float_badge_2' => self::cleanText($data['float_badge_2'] ?? '', 80),
            'features_on' => self::toBool($data['features_on'] ?? $def['features_on']),
            'features_title' => self::cleanText($data['features_title'] ?? '', 160),
            'features_sub' => self::cleanText($data['features_sub'] ?? '', 300),
            'features' => $features,
            'steps_on' => self::toBool($data['steps_on'] ?? $def['steps_on']),
            'steps_title' => self::cleanText($data['steps_title'] ?? '', 160),
            'steps_cta' => self::cleanText($data['steps_cta'] ?? '', 80),
            'steps' => $steps,
            'pricing_on' => self::toBool($data['pricing_on'] ?? $def['pricing_on']),
            'pricing_title' => self::cleanText($data['pricing_title'] ?? '', 160),
            'pricing_sub' => self::cleanText($data['pricing_sub'] ?? '', 300),
            'best_badge' => self::cleanText($data['best_badge'] ?? '', 60),
            'best_plan_id' => max(0, (int)($data['best_plan_id'] ?? 0)),
            'apps_on' => self::toBool($data['apps_on'] ?? $def['apps_on']),
            'apps_title' => self::cleanText($data['apps_title'] ?? '', 160),
            'apps_sub' => self::cleanText($data['apps_sub'] ?? '', 300),
            'faq_on' => self::toBool($data['faq_on'] ?? $def['faq_on']),
            'faq_title' => self::cleanText($data['faq_title'] ?? '', 160),
            'faq_items' => $faqItems,
            'cta_bottom_on' => self::toBool($data['cta_bottom_on'] ?? $def['cta_bottom_on']),
            'cta_bottom_title' => self::cleanText($data['cta_bottom_title'] ?? '', 160),
            'cta_bottom_sub' => self::cleanText($data['cta_bottom_sub'] ?? '', 300),
            'cta_bottom_btn' => self::cleanText($data['cta_bottom_btn'] ?? '', 80),
            'nav_links' => self::sanitizeLinkList($data['nav_links'] ?? [], 10),
            'footer_links' => self::sanitizeLinkList($data['footer_links'] ?? [], 16),
            'custom_css' => self::sanitizeCss((string)($data['custom_css'] ?? '')),
        ];

        // Đồng bộ 2 chiều giữa danh sách khối động `blocks` và các trường phẳng legacy
        $rawBlocks = $data['blocks'] ?? null;
        if (is_array($rawBlocks) && !empty($rawBlocks)) {
            $blocks = $this->normalizeBlocks($rawBlocks);
            if (!empty($blocks)) {
                $out = $this->syncBlocksToLegacyFlat($out, $blocks);
                $out['blocks'] = $blocks;
                return $out;
            }
        }

        $out['blocks'] = $this->buildDefaultBlocksFromLegacy($out);
        return $out;
    }

    /**
     * Dựng danh sách các khối mặc định từ cấu hình phẳng cổ điển khi CSDL chưa có `blocks` (hoặc mảng rỗng).
     * Giúp Admin Visual Studio mở lên thấy ngay toàn bộ cây cấu trúc trang giới thiệu để kéo-thả / chỉnh sửa.
     *
     * @param array<string, mixed> $cfg
     * @return array<int, array<string, mixed>>
     */
    public function buildDefaultBlocksFromLegacy(array $cfg): array
    {
        $heroLayout = strtolower(trim((string)($cfg['hero_layout'] ?? 'globe')));
        if ($heroLayout === 'center' || $heroLayout === 'minimal') {
            $heroLayout = 'centered';
        }
        if (!in_array($heroLayout, self::ALLOWED_BLOCK_HERO_LAYOUTS, true)) {
            $heroLayout = 'globe';
        }

        $rawBlocks = [
            [
                'id' => 'blk_hero',
                'type' => 'hero',
                'enabled' => true,
                'title' => '',
                'subtitle' => '',
                'badge' => (string)($cfg['badge'] ?? ''),
                'bg_style' => 'transparent',
                'padding' => 'lg',
                'align' => 'center',
                'cols' => 2,
                'data' => [
                    'layout' => $heroLayout,
                    'hero_image' => (string)($cfg['hero_image'] ?? ''),
                    'cta_primary' => (string)($cfg['cta_primary'] ?? ''),
                    'cta_secondary' => (string)($cfg['cta_secondary'] ?? ''),
                    'cta_primary_url' => '',
                    'cta_secondary_url' => '',
                    'float_badge_1' => (string)($cfg['float_badge_1'] ?? ''),
                    'float_badge_2' => (string)($cfg['float_badge_2'] ?? ''),
                ],
            ],
            [
                'id' => 'blk_stats',
                'type' => 'stats',
                'enabled' => false,
                'title' => 'Hạ tầng mạng lưới hiệu năng cao',
                'subtitle' => 'Vận hành liên tục trên các tuyến cáp quốc tế ưu tiên với độ trễ cực thấp.',
                'badge' => 'Thông số',
                'bg_style' => 'subtle',
                'padding' => 'md',
                'align' => 'center',
                'cols' => 4,
                'data' => [
                    'items' => [
                        ['value' => '99.9%', 'label' => 'Độ ổn định Uptime', 'desc' => 'Giám sát tự động 24/7'],
                        ['value' => '10 Gbps', 'label' => 'Băng thông cụm máy chủ', 'desc' => 'Xem 4K & livestream mượt'],
                        ['value' => '< 25 ms', 'label' => 'Độ trễ khu vực Á - Âu', 'desc' => 'Định tuyến tối ưu cho game'],
                        ['value' => '1 chạm', 'label' => 'Đồng bộ đa thiết bị', 'desc' => 'iOS, Android, PC, macOS'],
                    ],
                ],
            ],
            [
                'id' => 'blk_features',
                'type' => 'features',
                'enabled' => self::toBool($cfg['features_on'] ?? true),
                'title' => (string)($cfg['features_title'] ?? ''),
                'subtitle' => (string)($cfg['features_sub'] ?? ''),
                'badge' => '',
                'bg_style' => 'transparent',
                'padding' => 'lg',
                'align' => 'center',
                'cols' => 3,
                'data' => [
                    'items' => is_array($cfg['features'] ?? null) ? $cfg['features'] : [],
                ],
            ],
            [
                'id' => 'blk_steps',
                'type' => 'steps',
                'enabled' => self::toBool($cfg['steps_on'] ?? true),
                'title' => (string)($cfg['steps_title'] ?? ''),
                'subtitle' => '',
                'badge' => '',
                'bg_style' => 'subtle',
                'padding' => 'md',
                'align' => 'center',
                'cols' => 3,
                'data' => [
                    'cta' => (string)($cfg['steps_cta'] ?? ''),
                    'items' => is_array($cfg['steps'] ?? null) ? $cfg['steps'] : [],
                ],
            ],
            [
                'id' => 'blk_pricing',
                'type' => 'pricing',
                'enabled' => self::toBool($cfg['pricing_on'] ?? true),
                'title' => (string)($cfg['pricing_title'] ?? ''),
                'subtitle' => (string)($cfg['pricing_sub'] ?? ''),
                'badge' => '',
                'bg_style' => 'transparent',
                'padding' => 'lg',
                'align' => 'center',
                'cols' => 3,
                'data' => [
                    'best_badge' => (string)($cfg['best_badge'] ?? ''),
                    'best_plan_id' => max(0, (int)($cfg['best_plan_id'] ?? 0)),
                    'show_currency_switch' => true,
                ],
            ],
            [
                'id' => 'blk_apps',
                'type' => 'apps',
                'enabled' => self::toBool($cfg['apps_on'] ?? true),
                'title' => (string)($cfg['apps_title'] ?? ''),
                'subtitle' => (string)($cfg['apps_sub'] ?? ''),
                'badge' => '',
                'bg_style' => 'subtle',
                'padding' => 'md',
                'align' => 'center',
                'cols' => 4,
                'data' => [
                    'show_downloads' => true,
                ],
            ],
            [
                'id' => 'blk_faq',
                'type' => 'faq',
                'enabled' => self::toBool($cfg['faq_on'] ?? true),
                'title' => (string)($cfg['faq_title'] ?? ''),
                'subtitle' => '',
                'badge' => '',
                'bg_style' => 'transparent',
                'padding' => 'md',
                'align' => 'center',
                'cols' => 2,
                'data' => [
                    'items' => is_array($cfg['faq_items'] ?? null) ? $cfg['faq_items'] : [],
                ],
            ],
            [
                'id' => 'blk_cta',
                'type' => 'cta',
                'enabled' => self::toBool($cfg['cta_bottom_on'] ?? true),
                'title' => (string)($cfg['cta_bottom_title'] ?? ''),
                'subtitle' => (string)($cfg['cta_bottom_sub'] ?? ''),
                'badge' => '',
                'bg_style' => 'gradient',
                'padding' => 'lg',
                'align' => 'center',
                'cols' => 2,
                'data' => [
                    'btn_label' => (string)($cfg['cta_bottom_btn'] ?? ''),
                    'btn_url' => '',
                    'secondary_label' => '',
                    'secondary_url' => '',
                ],
            ],
        ];

        return $this->normalizeBlocks($rawBlocks);
    }

    /**
     * Chuẩn hoá và làm sạch danh sách khối động (tối đa 30 khối).
     *
     * @param array<int, mixed> $rawBlocks
     * @return array<int, array<string, mixed>>
     */
    public function normalizeBlocks(array $rawBlocks): array
    {
        $out = [];
        $usedIds = [];

        foreach ($rawBlocks as $idx => $raw) {
            if (count($out) >= self::MAX_BLOCKS) {
                break;
            }
            if (!is_array($raw)) {
                continue;
            }

            $type = strtolower(trim((string)($raw['type'] ?? '')));
            if (!in_array($type, self::ALLOWED_BLOCK_TYPES, true)) {
                continue;
            }

            $rawId = trim((string)($raw['id'] ?? ''));
            $cleanId = preg_replace('/[^a-zA-Z0-9_-]/', '', $rawId) ?? '';
            if (strlen($cleanId) < 2 || strlen($cleanId) > 40) {
                $cleanId = 'blk_' . $type . '_' . (count($out) + 1);
            }
            if (isset($usedIds[$cleanId])) {
                $cleanId = mb_substr($cleanId, 0, 32) . '_' . (count($out) + 1);
            }
            $usedIds[$cleanId] = true;

            $bgStyle = strtolower(trim((string)($raw['bg_style'] ?? 'transparent')));
            if (!in_array($bgStyle, self::ALLOWED_BLOCK_BG_STYLES, true)) {
                $bgStyle = 'transparent';
            }

            $padding = strtolower(trim((string)($raw['padding'] ?? 'md')));
            if (!in_array($padding, self::ALLOWED_BLOCK_PADDINGS, true)) {
                $padding = 'md';
            }

            $align = strtolower(trim((string)($raw['align'] ?? 'center')));
            if (!in_array($align, self::ALLOWED_BLOCK_ALIGNS, true)) {
                $align = 'center';
            }

            $cols = (int)($raw['cols'] ?? 3);
            if (!in_array($cols, self::ALLOWED_BLOCK_COLS, true)) {
                $cols = 3;
            }

            $blockData = is_array($raw['data'] ?? null) ? $raw['data'] : [];

            $out[] = [
                'id' => $cleanId,
                'type' => $type,
                'enabled' => self::toBool($raw['enabled'] ?? true),
                'title' => self::cleanText($raw['title'] ?? '', 180),
                'subtitle' => self::cleanText($raw['subtitle'] ?? '', 400),
                'badge' => self::cleanText($raw['badge'] ?? '', 100),
                'bg_style' => $bgStyle,
                'bg_color' => self::sanitizeHexColor($raw['bg_color'] ?? ''),
                'text_color' => self::sanitizeHexColor($raw['text_color'] ?? ''),
                'accent_color' => self::sanitizeHexColor($raw['accent_color'] ?? ''),
                'padding' => $padding,
                'align' => $align,
                'cols' => $cols,
                'data' => $this->sanitizeBlockData($type, $blockData),
            ];
        }

        return $out;
    }

    /**
     * Làm sạch sâu dữ liệu riêng (`data`) của từng loại khối, ngăn chặn tuyệt đối mã HTML thô hoặc script.
     *
     * @param array<string, mixed> $d
     * @return array<string, mixed>
     */
    protected function sanitizeBlockData(string $type, array $d): array
    {
        return match ($type) {
            'hero' => (function () use ($d): array {
                $layout = strtolower(trim((string)($d['layout'] ?? 'globe')));
                if ($layout === 'center' || $layout === 'minimal') {
                    $layout = 'centered';
                }
                if (!in_array($layout, self::ALLOWED_BLOCK_HERO_LAYOUTS, true)) {
                    $layout = 'globe';
                }
                return [
                    'layout' => $layout,
                    'hero_image' => self::sanitizeUrl((string)($d['hero_image'] ?? '')),
                    'cta_primary' => self::cleanText($d['cta_primary'] ?? '', 80),
                    'cta_secondary' => self::cleanText($d['cta_secondary'] ?? '', 80),
                    'cta_primary_url' => self::sanitizeUrl((string)($d['cta_primary_url'] ?? '')),
                    'cta_secondary_url' => self::sanitizeUrl((string)($d['cta_secondary_url'] ?? '')),
                    'float_badge_1' => self::cleanText($d['float_badge_1'] ?? '', 80),
                    'float_badge_2' => self::cleanText($d['float_badge_2'] ?? '', 80),
                ];
            })(),

            'stats' => (function () use ($d): array {
                $items = [];
                if (isset($d['items']) && is_array($d['items'])) {
                    foreach (array_slice($d['items'], 0, 8) as $it) {
                        if (!is_array($it)) {
                            continue;
                        }
                        $val = self::cleanText($it['value'] ?? '', 40);
                        $lbl = self::cleanText($it['label'] ?? '', 80);
                        $desc = self::cleanText($it['desc'] ?? '', 160);
                        if ($val === '' && $lbl === '') {
                            continue;
                        }
                        $items[] = [
                            'value' => $val,
                            'label' => $lbl,
                            'desc' => $desc,
                        ];
                    }
                }
                return ['items' => $items];
            })(),

            'features' => [
                'items' => isset($d['items']) && is_array($d['items']) ? self::sanitizeFeatureItems($d['items']) : [],
            ],

            'steps' => [
                'cta' => self::cleanText($d['cta'] ?? '', 80),
                'items' => isset($d['items']) && is_array($d['items']) ? self::sanitizeStepItems($d['items']) : [],
            ],

            'pricing' => [
                'best_badge' => self::cleanText($d['best_badge'] ?? '', 60),
                'best_plan_id' => max(0, (int)($d['best_plan_id'] ?? 0)),
                'show_currency_switch' => self::toBool($d['show_currency_switch'] ?? true),
            ],

            'comparison' => (function () use ($d): array {
                $rows = [];
                if (isset($d['rows']) && is_array($d['rows'])) {
                    foreach (array_slice($d['rows'], 0, 15) as $r) {
                        if (!is_array($r)) {
                            continue;
                        }
                        $feature = self::cleanText($r['feature'] ?? '', 140);
                        $us = self::cleanText($r['us'] ?? '', 120);
                        $them = self::cleanText($r['them'] ?? '', 120);
                        if ($feature === '' && $us === '' && $them === '') {
                            continue;
                        }
                        $rows[] = [
                            'feature' => $feature,
                            'us' => $us,
                            'them' => $them,
                        ];
                    }
                }
                return [
                    'our_name' => self::cleanText($d['our_name'] ?? '', 80),
                    'other_name' => self::cleanText($d['other_name'] ?? '', 80),
                    'rows' => $rows,
                ];
            })(),

            'testimonials' => (function () use ($d): array {
                $items = [];
                if (isset($d['items']) && is_array($d['items'])) {
                    foreach (array_slice($d['items'], 0, 12) as $it) {
                        if (!is_array($it)) {
                            continue;
                        }
                        $name = self::cleanText($it['name'] ?? '', 80);
                        $role = self::cleanText($it['role'] ?? '', 80);
                        $quote = self::cleanText($it['quote'] ?? '', 500);
                        if ($name === '' && $quote === '') {
                            continue;
                        }
                        $rating = is_numeric($it['rating'] ?? null) ? (int)$it['rating'] : 5;
                        $rating = max(1, min(5, $rating));
                        $items[] = [
                            'name' => $name,
                            'role' => $role,
                            'quote' => $quote,
                            'rating' => $rating,
                            'avatar' => self::sanitizeUrl((string)($it['avatar'] ?? '')),
                        ];
                    }
                }
                return ['items' => $items];
            })(),

            'apps' => [
                'show_downloads' => self::toBool($d['show_downloads'] ?? true),
            ],

            'faq' => [
                'items' => isset($d['items']) && is_array($d['items']) ? self::sanitizeFaqItems($d['items']) : [],
            ],

            'rich_content' => (function () use ($d): array {
                $imgPos = strtolower(trim((string)($d['image_pos'] ?? 'right')));
                if (!in_array($imgPos, self::ALLOWED_IMAGE_POS, true)) {
                    $imgPos = 'right';
                }
                $bullets = [];
                if (isset($d['bullets']) && is_array($d['bullets'])) {
                    foreach (array_slice($d['bullets'], 0, 10) as $b) {
                        $line = self::cleanText($b, 180);
                        if ($line !== '') {
                            $bullets[] = $line;
                        }
                    }
                }
                return [
                    'eyebrow' => self::cleanText($d['eyebrow'] ?? '', 80),
                    'body' => self::cleanMultilineText($d['body'] ?? '', 4000),
                    'image' => self::sanitizeUrl((string)($d['image'] ?? '')),
                    'image_pos' => $imgPos,
                    'bullets' => $bullets,
                    'btn_label' => self::cleanText($d['btn_label'] ?? '', 80),
                    'btn_url' => self::sanitizeUrl((string)($d['btn_url'] ?? '')),
                ];
            })(),

            'cta' => [
                'btn_label' => self::cleanText($d['btn_label'] ?? '', 80),
                'btn_url' => self::sanitizeUrl((string)($d['btn_url'] ?? '')),
                'secondary_label' => self::cleanText($d['secondary_label'] ?? '', 80),
                'secondary_url' => self::sanitizeUrl((string)($d['secondary_url'] ?? '')),
            ],

            default => [],
        };
    }

    /**
     * Đồng bộ ngược các khối `hero`, `features`, `steps`, `pricing`, `apps`, `faq`, `cta` đầu tiên
     * về các trường phẳng legacy để SEO tĩnh `ptPortalHtml()` và giao diện cũ luôn khớp nội dung mới nhất.
     *
     * @param array<string, mixed> $flat
     * @param array<int, array<string, mixed>> $blocks
     * @return array<string, mixed>
     */
    protected function syncBlocksToLegacyFlat(array $flat, array $blocks): array
    {
        $firstByType = [];
        foreach ($blocks as $b) {
            $t = $b['type'] ?? '';
            if ($t !== '' && !isset($firstByType[$t])) {
                $firstByType[$t] = $b;
            }
        }

        if (isset($firstByType['hero'])) {
            $hb = $firstByType['hero'];
            $hd = $hb['data'] ?? [];
            $flat['hero_layout'] = (string)($hd['layout'] ?? $flat['hero_layout']);
            $flat['hero_image'] = (string)($hd['hero_image'] ?? '');
            $flat['badge'] = (string)($hb['badge'] ?? '');
            $flat['cta_primary'] = (string)($hd['cta_primary'] ?? '');
            $flat['cta_secondary'] = (string)($hd['cta_secondary'] ?? '');
            $flat['float_badge_1'] = (string)($hd['float_badge_1'] ?? '');
            $flat['float_badge_2'] = (string)($hd['float_badge_2'] ?? '');
        }

        if (isset($firstByType['features'])) {
            $fb = $firstByType['features'];
            $flat['features_on'] = (bool)$fb['enabled'];
            $flat['features_title'] = self::cleanText($fb['title'] ?? '', 160);
            $flat['features_sub'] = self::cleanText($fb['subtitle'] ?? '', 300);
            $flat['features'] = $fb['data']['items'] ?? [];
        } else {
            $flat['features_on'] = false;
        }

        if (isset($firstByType['steps'])) {
            $sb = $firstByType['steps'];
            $flat['steps_on'] = (bool)$sb['enabled'];
            $flat['steps_title'] = self::cleanText($sb['title'] ?? '', 160);
            $flat['steps_cta'] = (string)($sb['data']['cta'] ?? '');
            $flat['steps'] = $sb['data']['items'] ?? [];
        } else {
            $flat['steps_on'] = false;
        }

        if (isset($firstByType['pricing'])) {
            $pb = $firstByType['pricing'];
            $flat['pricing_on'] = (bool)$pb['enabled'];
            $flat['pricing_title'] = self::cleanText($pb['title'] ?? '', 160);
            $flat['pricing_sub'] = self::cleanText($pb['subtitle'] ?? '', 300);
            $flat['best_badge'] = (string)($pb['data']['best_badge'] ?? '');
            $flat['best_plan_id'] = (int)($pb['data']['best_plan_id'] ?? 0);
        } else {
            $flat['pricing_on'] = false;
        }

        if (isset($firstByType['apps'])) {
            $ab = $firstByType['apps'];
            $flat['apps_on'] = (bool)$ab['enabled'];
            $flat['apps_title'] = self::cleanText($ab['title'] ?? '', 160);
            $flat['apps_sub'] = self::cleanText($ab['subtitle'] ?? '', 300);
        } else {
            $flat['apps_on'] = false;
        }

        if (isset($firstByType['faq'])) {
            $qb = $firstByType['faq'];
            $flat['faq_on'] = (bool)$qb['enabled'];
            $flat['faq_title'] = self::cleanText($qb['title'] ?? '', 160);
            $flat['faq_items'] = $qb['data']['items'] ?? [];
        } else {
            $flat['faq_on'] = false;
        }

        if (isset($firstByType['cta'])) {
            $cb = $firstByType['cta'];
            $flat['cta_bottom_on'] = (bool)$cb['enabled'];
            $flat['cta_bottom_title'] = self::cleanText($cb['title'] ?? '', 160);
            $flat['cta_bottom_sub'] = self::cleanText($cb['subtitle'] ?? '', 300);
            $flat['cta_bottom_btn'] = (string)($cb['data']['btn_label'] ?? '');
        } else {
            $flat['cta_bottom_on'] = false;
        }

        return $flat;
    }

    /**
     * Áp các trường phẳng được gửi riêng lẻ (khi caller không truyền `blocks`) vào danh sách khối hiện có.
     *
     * @param array<int, array<string, mixed>> $blocks
     * @param array<string, mixed> $input
     * @return array<int, array<string, mixed>>
     */
    protected function patchBlocksFromFlatInput(array $blocks, array $input): array
    {
        $seen = [];
        foreach ($blocks as &$b) {
            $type = $b['type'] ?? '';
            if ($type === '' || isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;
            $b['data'] = is_array($b['data'] ?? null) ? $b['data'] : [];

            if ($type === 'hero') {
                if (array_key_exists('hero_layout', $input)) {
                    $b['data']['layout'] = $input['hero_layout'];
                }
                if (array_key_exists('hero_image', $input)) {
                    $b['data']['hero_image'] = $input['hero_image'];
                }
                if (array_key_exists('badge', $input)) {
                    $b['badge'] = $input['badge'];
                }
                if (array_key_exists('cta_primary', $input)) {
                    $b['data']['cta_primary'] = $input['cta_primary'];
                }
                if (array_key_exists('cta_secondary', $input)) {
                    $b['data']['cta_secondary'] = $input['cta_secondary'];
                }
                if (array_key_exists('float_badge_1', $input)) {
                    $b['data']['float_badge_1'] = $input['float_badge_1'];
                }
                if (array_key_exists('float_badge_2', $input)) {
                    $b['data']['float_badge_2'] = $input['float_badge_2'];
                }
            } elseif ($type === 'features') {
                if (array_key_exists('features_on', $input)) {
                    $b['enabled'] = $input['features_on'];
                }
                if (array_key_exists('features_title', $input)) {
                    $b['title'] = $input['features_title'];
                }
                if (array_key_exists('features_sub', $input)) {
                    $b['subtitle'] = $input['features_sub'];
                }
                if (array_key_exists('features', $input)) {
                    $b['data']['items'] = $input['features'];
                }
            } elseif ($type === 'steps') {
                if (array_key_exists('steps_on', $input)) {
                    $b['enabled'] = $input['steps_on'];
                }
                if (array_key_exists('steps_title', $input)) {
                    $b['title'] = $input['steps_title'];
                }
                if (array_key_exists('steps_cta', $input)) {
                    $b['data']['cta'] = $input['steps_cta'];
                }
                if (array_key_exists('steps', $input)) {
                    $b['data']['items'] = $input['steps'];
                }
            } elseif ($type === 'pricing') {
                if (array_key_exists('pricing_on', $input)) {
                    $b['enabled'] = $input['pricing_on'];
                }
                if (array_key_exists('pricing_title', $input)) {
                    $b['title'] = $input['pricing_title'];
                }
                if (array_key_exists('pricing_sub', $input)) {
                    $b['subtitle'] = $input['pricing_sub'];
                }
                if (array_key_exists('best_badge', $input)) {
                    $b['data']['best_badge'] = $input['best_badge'];
                }
                if (array_key_exists('best_plan_id', $input)) {
                    $b['data']['best_plan_id'] = $input['best_plan_id'];
                }
            } elseif ($type === 'apps') {
                if (array_key_exists('apps_on', $input)) {
                    $b['enabled'] = $input['apps_on'];
                }
                if (array_key_exists('apps_title', $input)) {
                    $b['title'] = $input['apps_title'];
                }
                if (array_key_exists('apps_sub', $input)) {
                    $b['subtitle'] = $input['apps_sub'];
                }
            } elseif ($type === 'faq') {
                if (array_key_exists('faq_on', $input)) {
                    $b['enabled'] = $input['faq_on'];
                }
                if (array_key_exists('faq_title', $input)) {
                    $b['title'] = $input['faq_title'];
                }
                if (array_key_exists('faq_items', $input)) {
                    $b['data']['items'] = $input['faq_items'];
                }
            } elseif ($type === 'cta') {
                if (array_key_exists('cta_bottom_on', $input)) {
                    $b['enabled'] = $input['cta_bottom_on'];
                }
                if (array_key_exists('cta_bottom_title', $input)) {
                    $b['title'] = $input['cta_bottom_title'];
                }
                if (array_key_exists('cta_bottom_sub', $input)) {
                    $b['subtitle'] = $input['cta_bottom_sub'];
                }
                if (array_key_exists('cta_bottom_btn', $input)) {
                    $b['data']['btn_label'] = $input['cta_bottom_btn'];
                }
            }
        }
        unset($b);

        return $blocks;
    }

    /**
     * Làm sạch danh sách thẻ tính năng `{ icon, title, desc }`.
     *
     * @param array<int, mixed> $rawItems
     * @return array<int, array{icon: string, title: string, desc: string}>
     */
    protected static function sanitizeFeatureItems(array $rawItems): array
    {
        $features = [];
        foreach (array_slice($rawItems, 0, 12) as $f) {
            if (!is_array($f)) {
                continue;
            }
            $title = self::cleanText($f['title'] ?? '', 120);
            $desc = self::cleanText($f['desc'] ?? '', 360);
            if ($title === '' && $desc === '') {
                continue;
            }
            $ico = strtolower(trim((string)($f['icon'] ?? 'sparkles')));
            if (!in_array($ico, self::ALLOWED_ICONS, true)) {
                $ico = 'sparkles';
            }
            $features[] = [
                'icon' => $ico,
                'title' => $title,
                'desc' => $desc,
            ];
        }
        return $features;
    }

    /**
     * Làm sạch danh sách các bước hướng dẫn `{ title, desc }`.
     *
     * @param array<int, mixed> $rawSteps
     * @return array<int, array{title: string, desc: string}>
     */
    protected static function sanitizeStepItems(array $rawSteps): array
    {
        $steps = [];
        foreach (array_slice($rawSteps, 0, 8) as $s) {
            if (!is_array($s)) {
                continue;
            }
            $title = self::cleanText($s['title'] ?? '', 120);
            $desc = self::cleanText($s['desc'] ?? '', 300);
            if ($title === '' && $desc === '') {
                continue;
            }
            $steps[] = [
                'title' => $title,
                'desc' => $desc,
            ];
        }
        return $steps;
    }

    /**
     * Làm sạch danh sách câu hỏi thường gặp `{ q, a }`.
     *
     * @param array<int, mixed> $rawFaq
     * @return array<int, array{q: string, a: string}>
     */
    protected static function sanitizeFaqItems(array $rawFaq): array
    {
        $faqItems = [];
        foreach (array_slice($rawFaq, 0, 25) as $fq) {
            if (!is_array($fq)) {
                continue;
            }
            $q = self::cleanText($fq['q'] ?? '', 200);
            $a = self::cleanText($fq['a'] ?? '', 1000);
            if ($q === '' || $a === '') {
                continue;
            }
            $faqItems[] = ['q' => $q, 'a' => $a];
        }
        return $faqItems;
    }

    /**
     * Chỉ cho phép các liên kết an toàn bắt đầu bằng `https://`, `/` (đường dẫn nội bộ, không phải `//`) hoặc `#` (neo nội trang).
     * Chặn hoàn toàn `javascript:`, `data:`, `vbscript:` và chuyển hướng giao thức tương đối `//`.
     */
    public static function sanitizeUrl(string $url): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', '', trim($url)) ?? '';
        if ($clean === '') {
            return '';
        }

        if (
            str_starts_with(strtolower($clean), 'https://') ||
            (str_starts_with($clean, '/') && !str_starts_with($clean, '//')) ||
            str_starts_with($clean, '#')
        ) {
            return mb_substr($clean, 0, 500);
        }

        return '';
    }

    /**
     * Làm sạch mã CSS tuỳ chỉnh: loại bỏ hoàn toàn `<script>`, `</style>`, thẻ HTML, `@import`, `expression(`, `javascript:` và `-moz-binding`.
     */
    public static function sanitizeCss(string $css): string
    {
        $clean = mb_scrub($css, 'UTF-8');
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $clean) ?? '';

        // Bỏ mọi thẻ đóng/mở <script>, </style> và dấu ngoặc nhọn HTML có thể thoát khỏi thẻ <style>
        $clean = preg_replace('#<\s*/?\s*(script|style)[^>]*>#i', '', $clean) ?? '';
        $clean = str_replace(['<', '>'], '', $clean);

        // Xoá các từ khoá nguy hiểm (@import, expression, javascript:)
        $patterns = [
            '/@\s*i\s*m\s*p\s*o\s*r\s*t\b[^;{}]*;?/i',
            '/e\s*x\s*p\s*r\s*e\s*s\s*s\s*i\s*o\s*n\s*\(/i',
            '/j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t\s*:/i',
            '/v\s*b\s*s\s*c\s*r\s*i\s*p\s*t\s*:/i',
            '/-moz-binding\s*:/i',
            '/behavior\s*:/i',
        ];
        $clean = preg_replace($patterns, '/* blocked */', $clean) ?? '';

        return mb_substr(trim($clean), 0, 16000);
    }

    /**
     * Làm sạch danh sách các liên kết điều hướng `{ label, url }`.
     *
     * @return array<int, array{label: string, url: string}>
     */
    public static function sanitizeLinkList(mixed $rawLinks, int $maxItems = 12): array
    {
        if (!is_array($rawLinks)) {
            return [];
        }
        $out = [];
        foreach (array_slice($rawLinks, 0, $maxItems) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $label = self::cleanText($item['label'] ?? '', 80);
            $url = self::sanitizeUrl((string)($item['url'] ?? ''));
            if ($label === '' || $url === '') {
                continue;
            }
            $out[] = ['label' => $label, 'url' => $url];
        }
        return $out;
    }

    /**
     * Làm sạch chuỗi văn bản thuần (một dòng), loại bỏ thẻ HTML/script thô và giới hạn độ dài ký tự.
     */
    public static function cleanText(mixed $val, int $maxLen): string
    {
        if (!is_scalar($val)) {
            return '';
        }
        $s = trim(mb_scrub((string)$val, 'UTF-8'));
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        // Loại bỏ thẻ HTML/script nhưng vẫn bảo toàn biểu thức so sánh như "< 15 ms"
        $s = preg_replace('#</?[a-zA-Z!][^>]*>#u', '', $s) ?? '';
        $s = preg_replace('/<\s*\/?\s*script\b/i', '', $s) ?? '';
        return mb_substr(trim($s), 0, $maxLen);
    }

    /**
     * Làm sạch văn bản nhiều dòng (giữ nguyên ký tự xuống dòng `\n`), loại bỏ thẻ HTML/script thô và giới hạn độ dài.
     */
    public static function cleanMultilineText(mixed $val, int $maxLen): string
    {
        if (!is_scalar($val)) {
            return '';
        }
        $s = mb_scrub((string)$val, 'UTF-8');
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        $s = preg_replace('#</?[a-zA-Z!][^>]*>#u', '', $s) ?? '';
        $s = preg_replace('/<\s*\/?\s*script\b/i', '', $s) ?? '';
        return mb_substr(trim($s), 0, $maxLen);
    }

    /**
     * Chuyển đổi giá trị sang kiểu boolean chuẩn.
     */
    public static function toBool(mixed $val): bool
    {
        if (is_bool($val)) {
            return $val;
        }
        return filter_var($val, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * Làm sạch mã màu HEX `#RRGGBB` (hỗ trợ mở rộng `#RGB` -> `#RRGGBB`, không hợp lệ hoặc rỗng thì trả về `''`).
     */
    public static function sanitizeHexColor(mixed $val): string
    {
        if (!is_scalar($val)) {
            return '';
        }
        $s = strtolower(trim((string)$val));
        if ($s === '') {
            return '';
        }
        if (preg_match('/^#([0-9a-f]{3})$/D', $s, $m)) {
            $c = $m[1];
            return '#' . $c[0] . $c[0] . $c[1] . $c[1] . $c[2] . $c[2];
        }
        if (preg_match('/^#[0-9a-f]{6}$/D', $s)) {
            return $s;
        }
        return '';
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
