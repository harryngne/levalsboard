<?php

declare(strict_types=1);

/**
 * Cấu hình nội dung mặc định, bộ chủ đề mẫu (presets) và danh sách biểu tượng cho Trang giới thiệu (Landing Page) — đồng bộ LandingService.
 */
return [
    // Khoá cài đặt lưu cấu hình JSON trong bảng `settings`
    'setting_key' => 'pt_landing_cfg',

    // Giá trị mặc định cho Trang giới thiệu
    'defaults' => [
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
            ['title' => 'Tạo tài khoản', 'desc' => 'Chỉ cần email — mất chưa tới một phút.'],
            ['title' => 'Nạp tiền & chọn gói', 'desc' => 'Quét mã VietQR, ví cộng tự động rồi chọn gói phù hợp.'],
            ['title' => 'Nhập vào ứng dụng', 'desc' => 'Bấm “Nhập một chạm” cho app bạn dùng và bắt đầu kết nối.'],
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
    ],

    // Các mẫu chủ đề & bố cục cài sẵn cho trang giới thiệu
    'presets' => [
        'aurora' => ['name' => 'Aurora 3D Globe', 'theme' => 'aurora', 'hero_layout' => 'globe', 'hero_accent' => '#6366f1'],
        'ocean' => ['name' => 'Đại dương tốc độ', 'theme' => 'ocean', 'hero_layout' => 'globe', 'hero_accent' => '#0ea5e9'],
        'emerald' => ['name' => 'Khiên bảo mật xanh', 'theme' => 'emerald', 'hero_layout' => 'split', 'hero_accent' => '#10b981'],
        'sunset' => ['name' => 'Hoàng hôn rực rỡ', 'theme' => 'sunset', 'hero_layout' => 'centered', 'hero_accent' => '#f97316'],
        'violet' => ['name' => 'Tím không gian', 'theme' => 'violet', 'hero_layout' => 'globe', 'hero_accent' => '#8b5cf6'],
        'glass' => ['name' => 'Kính mờ hiện đại', 'theme' => 'glass', 'hero_layout' => 'split', 'hero_accent' => '#6366f1'],
        'minimal' => ['name' => 'Tối giản thanh lịch', 'theme' => 'minimal', 'hero_layout' => 'minimal', 'hero_accent' => '#171717'],
    ],

    // Danh sách mã biểu tượng tính năng hợp lệ
    'icons' => [
        'gauge',
        'layers',
        'smartphone',
        'qrcode',
        'zap',
        'lifebuoy',
        'shield',
        'globe',
        'lock',
        'rocket',
        'cpu',
        'sparkles',
    ],
];
