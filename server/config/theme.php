<?php

declare(strict_types=1);

/**
 * Cấu hình giao diện mặc định và bộ chủ đề mẫu (presets) cho Cổng khách hàng (Customer Portal) — đồng bộ ThemeService.
 */
return [
    // Khoá cài đặt trong bảng `settings`
    'setting_key' => 'pt_portal_ui',

    // Thư mục lưu trữ tài nguyên giao diện tuỳ chỉnh
    'storage_path' => storage_path('theme'),

    // Các chế độ sáng / tối hợp lệ
    'modes' => ['auto', 'system', 'light', 'dark'],

    // Các bố cục thanh điều hướng hợp lệ
    'nav_layouts' => ['sidebar', 'topnav', 'topbar', 'compact'],

    // Các mức độ bo góc hợp lệ
    'radii' => ['sharp', 'default', 'round', 'none', 'sm', 'md', 'lg', 'xl', 'full'],

    // Các kiểu khối tiêu điểm đầu trang tổng quan
    'hero_styles' => ['gradient', 'glass', 'minimal', 'card', 'banner'],

    // Giá trị mặc định cho Cổng khách hàng
    'defaults' => [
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
    ],

    // Danh sách nền chuyển động trang đăng nhập đồng bộ với AuthBg.vue
    'bg_presets' => [
        'soft' => [
            'label' => 'Sáng dịu (Soft Xboard)',
            'light' => ['#eef2fb', '#c7d2fe', '#fbcfe8', '#bae6fd'],
            'dark' => ['#0b0d14', '#312e81', '#4c1d95', '#1e3a8a'],
        ],
        'aurora' => [
            'label' => 'Cực quang (Aurora)',
            'colors' => ['#0b1020', '#6d5dfc', '#22d3ee', '#f472b6'],
        ],
        'ocean' => [
            'label' => 'Đại dương (Ocean)',
            'colors' => ['#04131f', '#0ea5e9', '#14b8a6', '#6366f1'],
        ],
        'sunset' => [
            'label' => 'Hoàng hôn (Sunset)',
            'colors' => ['#1a0b14', '#f97316', '#ec4899', '#facc15'],
        ],
        'forest' => [
            'label' => 'Rừng ngọc (Forest)',
            'colors' => ['#06140d', '#22c55e', '#14b8a6', '#a3e635'],
        ],
        'midnight' => [
            'label' => 'Đêm sao (Midnight)',
            'colors' => ['#05050a', '#3b82f6', '#8b5cf6', '#0ea5e9'],
        ],
        'mono' => [
            'label' => 'Đơn sắc tối giản (Mono)',
            'colors' => ['#0a0a0a', '#525252', '#a3a3a3', '#404040'],
        ],
    ],

    // Bộ chủ đề giao diện cài sẵn cho Cổng khách hàng
    'presets' => [
        'default' => ['name' => 'Mặc định', 'accent' => '#4f46e5', 'auth_bg' => 'aurora'],
        'indigo' => ['name' => 'Indigo tiêu chuẩn', 'accent' => '#4f46e5', 'auth_bg' => 'aurora'],
        'ocean' => ['name' => 'Xanh đại dương', 'accent' => '#0ea5e9', 'auth_bg' => 'ocean'],
        'emerald' => ['name' => 'Xanh ngọc lục bảo', 'accent' => '#10b981', 'auth_bg' => 'forest'],
        'violet' => ['name' => 'Tím cực quang', 'accent' => '#7c3aed', 'auth_bg' => 'aurora'],
        'rose' => ['name' => 'Hồng san hô', 'accent' => '#f43f5e', 'auth_bg' => 'sunset'],
        'amber' => ['name' => 'Vàng hổ phách', 'accent' => '#f59e0b', 'auth_bg' => 'sunset'],
        'mono' => ['name' => 'Đơn sắc tối giản', 'accent' => '#171717', 'auth_bg' => 'mono'],
        'cyber' => ['name' => 'Cyber Neon', 'accent' => '#06b6d4', 'auth_bg' => 'midnight'],
    ],
];
