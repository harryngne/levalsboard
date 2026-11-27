<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Dịch vụ đọc, kiểm tra hợp lệ, làm sạch bảo mật (URL & CSS) và lưu trữ cấu hình trang giới thiệu (`pt_landing_cfg`).
 */
class LandingService
{
    /** Tên khoá trong bảng `settings` lưu cấu hình JSON của trang Landing */
    public const SETTING_KEY = 'pt_landing_cfg';

    /** Danh sách các biểu tượng tính năng hợp lệ */
    private const ALLOWED_ICONS = [
        'gauge', 'layers', 'smartphone', 'qrcode', 'zap', 'lifebuoy',
        'shield', 'globe', 'lock', 'rocket', 'cpu', 'sparkles',
    ];

    /** Danh sách chủ đề màu hợp lệ cho trang giới thiệu */
    private const ALLOWED_THEMES = [
        'aurora', 'ocean', 'emerald', 'sunset', 'violet', 'light', 'dark', 'glass', 'minimal',
    ];

    /** Danh sách bố cục phần đầu trang (Hero) hợp lệ */
    private const ALLOWED_HERO_LAYOUTS = [
        'globe', 'image', 'centered', 'split', 'center', 'minimal',
    ];

    /**
     * Bộ giá trị mặc định đầy đủ cho toàn bộ cấu hình trang giới thiệu.
     *
     * @return array<string, mixed>
     */
    public function defaults(): array
    {
        return [
            'show_on_main' => false,
            'theme' => 'aurora',
            'hero_layout' => 'globe',
            'hero_image' => '',
            'hero_accent' => '#6366f1',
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
     * Kiểm tra tính hợp lệ, làm sạch URL/CSS và lưu cấu hình `pt_landing_cfg` vào CSDL.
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
     * Chuẩn hoá và làm sạch toàn bộ các trường của `pt_landing_cfg`.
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

        $heroLayout = strtolower(trim((string)($data['hero_layout'] ?? $def['hero_layout'])));
        if (!in_array($heroLayout, self::ALLOWED_HERO_LAYOUTS, true)) {
            $heroLayout = $def['hero_layout'];
        }

        $heroAccent = trim((string)($data['hero_accent'] ?? $def['hero_accent']));
        if ($heroAccent !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $heroAccent)) {
            $heroAccent = $def['hero_accent'];
        }

        // Làm sạch danh sách thẻ tính năng
        $features = [];
        if (isset($data['features']) && is_array($data['features'])) {
            foreach (array_slice($data['features'], 0, 12) as $f) {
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
        } else {
            $features = $def['features'];
        }

        // Làm sạch danh sách các bước hướng dẫn
        $steps = [];
        if (isset($data['steps']) && is_array($data['steps'])) {
            foreach (array_slice($data['steps'], 0, 8) as $s) {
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
        } else {
            $steps = $def['steps'];
        }

        // Làm sạch danh sách hỏi đáp FAQ
        $faqItems = [];
        if (isset($data['faq_items']) && is_array($data['faq_items'])) {
            foreach (array_slice($data['faq_items'], 0, 25) as $fq) {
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
        }

        return [
            'show_on_main' => self::toBool($data['show_on_main'] ?? $def['show_on_main']),
            'theme' => $theme,
            'hero_layout' => $heroLayout,
            'hero_image' => self::sanitizeUrl((string)($data['hero_image'] ?? '')),
            'hero_accent' => $heroAccent,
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

        // Xoá các ký tự thoát ngược CSS trước khi kiểm tra từ khoá nguy hiểm (@import, expression, javascript:)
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
     * Làm sạch chuỗi văn bản thuần và giới hạn độ dài ký tự.
     */
    public static function cleanText(mixed $val, int $maxLen): string
    {
        if (!is_scalar($val)) {
            return '';
        }
        $s = trim(mb_scrub((string)$val, 'UTF-8'));
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
        return mb_substr($s, 0, $maxLen);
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
