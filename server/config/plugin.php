<?php

declare(strict_types=1);

use App\Models\Plugin;

/**
 * Cấu hình hệ thống Plugin mở rộng của Levals VPN (tương thích kiến trúc Plugin Xboard & PluginManager).
 */
return [
    // Danh sách thư mục quét tìm plugin theo thứ tự ưu tiên: plugin lõi tích hợp trước, plugin cài đặt thêm sau
    'paths' => [
        base_path('plugins-core'),
        base_path('plugins'),
        storage_path('plugins'),
    ],

    // Thư mục chứa các plugin lõi tích hợp sẵn theo mã nguồn
    'core_path' => base_path('plugins-core'),

    // Thư mục chứa các gói plugin do quản trị viên cài đặt thêm
    'user_path' => base_path('plugins'),

    // Thư mục lưu trữ gói / dữ liệu phụ trợ của plugin trong storage
    'storage_path' => storage_path('plugins'),

    // Dung lượng tối đa của gói nén plugin (.zip) được phép tải lên (tính bằng KB, mặc định 10 MB)
    'max_upload_kb' => (int) env('PLUGIN_MAX_UPLOAD_KB', 10240),

    // Danh sách mã plugin lõi được bảo vệ, không cho phép xoá khỏi hệ thống
    'protected' => Plugin::PROTECTED_PLUGINS,

    // Tên bảng lưu trạng thái & cấu hình plugin trong cơ sở dữ liệu
    'table' => 'v2_plugins',

    // Các phân loại plugin hợp lệ
    'types' => [
        Plugin::TYPE_FEATURE,
        Plugin::TYPE_PAYMENT,
        Plugin::TYPE_AUTH,
        Plugin::TYPE_NOTIFY,
    ],
];
