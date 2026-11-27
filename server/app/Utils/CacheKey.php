<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Quản lý tập trung các khoá bộ nhớ đệm (Cache Key) tương thích ngược với Xboard và Levals VPN.
 */
final class CacheKey
{
    public const SCHEDULE_LAST_CHECK_AT = 'SCHEDULE_LAST_CHECK_AT';
    public const SERVER_V2RAY_ONLINE_USER = 'SERVER_V2RAY_ONLINE_USER';
    public const SERVER_V2RAY_LAST_CHECK_AT = 'SERVER_V2RAY_LAST_CHECK_AT';
    public const SERVER_V2RAY_LAST_PUSH_AT = 'SERVER_V2RAY_LAST_PUSH_AT';
    public const SERVER_TROJAN_ONLINE_USER = 'SERVER_TROJAN_ONLINE_USER';
    public const SERVER_TROJAN_LAST_CHECK_AT = 'SERVER_TROJAN_LAST_CHECK_AT';
    public const SERVER_TROJAN_LAST_PUSH_AT = 'SERVER_TROJAN_LAST_PUSH_AT';
    public const SERVER_SHADOWSOCKS_ONLINE_USER = 'SERVER_SHADOWSOCKS_ONLINE_USER';
    public const SERVER_SHADOWSOCKS_LAST_CHECK_AT = 'SERVER_SHADOWSOCKS_LAST_CHECK_AT';
    public const SERVER_SHADOWSOCKS_LAST_PUSH_AT = 'SERVER_SHADOWSOCKS_LAST_PUSH_AT';
    public const SERVER_HYSTERIA_ONLINE_USER = 'SERVER_HYSTERIA_ONLINE_USER';
    public const SERVER_HYSTERIA_LAST_CHECK_AT = 'SERVER_HYSTERIA_LAST_CHECK_AT';
    public const SERVER_HYSTERIA_LAST_PUSH_AT = 'SERVER_HYSTERIA_LAST_PUSH_AT';
    public const SERVER_TUIC_ONLINE_USER = 'SERVER_TUIC_ONLINE_USER';
    public const SERVER_VLESS_ONLINE_USER = 'SERVER_VLESS_ONLINE_USER';
    public const SERVER_ANYTLS_ONLINE_USER = 'SERVER_ANYTLS_ONLINE_USER';
    public const SERVER_VMESS_ONLINE_USER = 'SERVER_VMESS_ONLINE_USER';

    public const USER_SESSIONS = 'USER_SESSIONS';
    public const TEMP_TOKEN = 'TEMP_TOKEN';
    public const EMAIL_VERIFY_CODE = 'EMAIL_VERIFY_CODE';
    public const LAST_SEND_EMAIL_VERIFY_TIMESTAMP = 'LAST_SEND_EMAIL_VERIFY_TIMESTAMP';
    public const LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP = 'LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP';
    public const PASSWORD_ERROR_LIMIT = 'PASSWORD_ERROR_LIMIT';
    public const REGISTER_IP_RATE_LIMIT = 'REGISTER_IP_RATE_LIMIT';

    public const PLUGIN_LIST = 'PLUGIN_LIST';
    public const PLUGIN_CONFIG = 'PLUGIN_CONFIG';
    public const PAYMENT_LIST = 'PAYMENT_LIST';
    public const PX_USERS_VERSION = 'vpn:px_users_v';
    public const EXCHANGE_RATE = 'pt_fx';
    public const STAT_OVERVIEW = 'STAT_OVERVIEW';

    /**
     * Mô tả ý nghĩa các khoá bộ nhớ đệm chuẩn.
     *
     * @var array<string, string>
     */
    public const KEYS = [
        self::SCHEDULE_LAST_CHECK_AT => 'Thời điểm kiểm tra bộ lập lịch gần nhất',
        self::SERVER_V2RAY_ONLINE_USER => 'Số người dùng trực tuyến trên node V2Ray',
        self::SERVER_V2RAY_LAST_CHECK_AT => 'Thời điểm node V2Ray kéo cấu hình gần nhất',
        self::SERVER_V2RAY_LAST_PUSH_AT => 'Thời điểm node V2Ray đẩy lưu lượng gần nhất',
        self::SERVER_TROJAN_ONLINE_USER => 'Số người dùng trực tuyến trên node Trojan',
        self::SERVER_TROJAN_LAST_CHECK_AT => 'Thời điểm node Trojan kéo cấu hình gần nhất',
        self::SERVER_TROJAN_LAST_PUSH_AT => 'Thời điểm node Trojan đẩy lưu lượng gần nhất',
        self::SERVER_SHADOWSOCKS_ONLINE_USER => 'Số người dùng trực tuyến trên node Shadowsocks',
        self::SERVER_SHADOWSOCKS_LAST_CHECK_AT => 'Thời điểm node Shadowsocks kéo cấu hình gần nhất',
        self::SERVER_SHADOWSOCKS_LAST_PUSH_AT => 'Thời điểm node Shadowsocks đẩy lưu lượng gần nhất',
        self::SERVER_HYSTERIA_ONLINE_USER => 'Số người dùng trực tuyến trên node Hysteria',
        self::SERVER_HYSTERIA_LAST_CHECK_AT => 'Thời điểm node Hysteria kéo cấu hình gần nhất',
        self::SERVER_HYSTERIA_LAST_PUSH_AT => 'Thời điểm node Hysteria đẩy lưu lượng gần nhất',
        self::SERVER_TUIC_ONLINE_USER => 'Số người dùng trực tuyến trên node TUIC',
        self::SERVER_VLESS_ONLINE_USER => 'Số người dùng trực tuyến trên node VLESS',
        self::SERVER_ANYTLS_ONLINE_USER => 'Số người dùng trực tuyến trên node AnyTLS',
        self::SERVER_VMESS_ONLINE_USER => 'Số người dùng trực tuyến trên node VMess',
        self::USER_SESSIONS => 'Danh sách phiên đăng nhập của người dùng',
        self::TEMP_TOKEN => 'Mã xác thực tạm thời dùng một lần',
        self::EMAIL_VERIFY_CODE => 'Mã OTP xác minh địa chỉ email',
        self::LAST_SEND_EMAIL_VERIFY_TIMESTAMP => 'Mốc thời gian gửi email xác minh gần nhất',
        self::LAST_SEND_LOGIN_WITH_MAIL_LINK_TIMESTAMP => 'Mốc thời gian gửi liên kết đăng nhập gần nhất',
        self::PASSWORD_ERROR_LIMIT => 'Bộ đếm số lần nhập sai mật khẩu',
        self::REGISTER_IP_RATE_LIMIT => 'Giới hạn số tài khoản đăng ký theo địa chỉ IP',
        self::PLUGIN_LIST => 'Danh sách plugin đang cài đặt trong hệ thống',
        self::PLUGIN_CONFIG => 'Cấu hình đã giải mã của plugin',
        self::PAYMENT_LIST => 'Danh sách cổng thanh toán đang hoạt động',
        self::PX_USERS_VERSION => 'Phiên bản danh sách người dùng proxy cho đồng bộ node',
        self::EXCHANGE_RATE => 'Tỷ giá quy đổi ngoại tệ tạm lưu',
        self::STAT_OVERVIEW => 'Số liệu thống kê tổng quan bảng điều khiển',
    ];

    /**
     * Không cho phép khởi tạo trực tiếp.
     */
    private function __construct()
    {
    }

    /**
     * Tạo chuỗi khoá cache chuẩn theo tên định danh và giá trị phân biệt (ví dụ ID node hoặc ID người dùng).
     */
    public static function get(string $key, mixed $uniqueValue = null): string
    {
        if ($uniqueValue === null || $uniqueValue === '') {
            return $key;
        }

        if (is_scalar($uniqueValue)) {
            return $key . '_' . (string) $uniqueValue;
        }

        return $key . '_' . md5((string) json_encode($uniqueValue));
    }
}
