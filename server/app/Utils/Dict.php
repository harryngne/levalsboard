<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Từ điển hằng số chuẩn của hệ thống: giao thức node, chu kỳ gói, đơn vị tiền tệ và danh sách hàng đợi.
 */
final class Dict
{
    /**
     * Danh sách tên các hàng đợi nền (Horizon / Redis Queue) của hệ thống.
     *
     * @var array<int, string>
     */
    public const QUEUES = [
        'traffic_fetch',
        'stat',
        'user_alive_sync',
        'default',
        'order_handle',
        'send_email',
        'send_telegram',
        'send_email_mass',
        'node_sync',
    ];

    /**
     * Danh sách loại giao thức máy chủ proxy được hỗ trợ trên Xboard-Node / levals-node.
     *
     * @var array<int, string>
     */
    public const PROTOCOLS = [
        'hysteria',
        'vless',
        'trojan',
        'vmess',
        'tuic',
        'shadowsocks',
        'anytls',
        'socks',
        'naive',
        'http',
        'mieru',
        'snell',
    ];

    /**
     * Danh sách định dạng cấu hình đăng ký (subscription) cho các ứng dụng khách.
     *
     * @var array<int, string>
     */
    public const SUBSCRIPTION_FORMATS = [
        'clash',
        'clashmeta',
        'sing-box',
        'surge',
        'stash',
        'shadowrocket',
        'surfboard',
        'quantumultx',
        'loon',
        'shadowsocks',
        'general',
    ];

    /**
     * Chu kỳ thanh toán gói cước và số tháng tương ứng (0 = trọn đời / một lần).
     *
     * @var array<string, int>
     */
    public const PERIODS = [
        'month' => 1,
        'quarter' => 3,
        'half_year' => 6,
        'year' => 12,
        'two_year' => 24,
        'three_year' => 36,
        'onetime' => 0,
    ];

    /**
     * Số chữ số thập phân của từng đơn vị tiền tệ được hỗ trợ.
     *
     * @var array<string, int>
     */
    public const CURRENCY_DECIMALS = [
        'VND' => 0,
        'JPY' => 0,
        'KRW' => 0,
        'IDR' => 0,
        'USD' => 2,
        'EUR' => 2,
        'GBP' => 2,
        'CNY' => 2,
        'THB' => 2,
        'SGD' => 2,
    ];

    /**
     * Danh sách mã tiền tệ hợp lệ.
     *
     * @var array<int, string>
     */
    public const CURRENCIES = [
        'VND',
        'USD',
        'EUR',
        'GBP',
        'CNY',
        'JPY',
        'KRW',
        'SGD',
        'THB',
        'IDR',
    ];

    /**
     * Danh sách tên miền email thông dụng mặc định (tương thích Xboard).
     *
     * @var array<int, string>
     */
    public const EMAIL_WHITELIST_SUFFIX_DEFAULT = [
        'gmail.com',
        'qq.com',
        '163.com',
        'yahoo.com',
        'sina.com',
        '126.com',
        'outlook.com',
        'yeah.net',
        'foxmail.com',
        'icloud.com',
        'proton.me',
    ];

    /**
     * Không cho phép khởi tạo trực tiếp.
     */
    private function __construct()
    {
    }
}
