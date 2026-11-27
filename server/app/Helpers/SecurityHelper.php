<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Exceptions\ApiException;
use App\Utils\CryptoBox;
use App\Utils\IpRange;

/**
 * Tiện ích bảo mật bọc gọn các hàm mã hoá cài đặt nhạy cảm, xác định IP thật và kiểm tra Origin.
 */
final class SecurityHelper
{
    /**
     * Không cho phép khởi tạo trực tiếp.
     */
    private function __construct()
    {
    }

    /**
     * Kiểm tra một khoá cài đặt trong bảng settings có thuộc nhóm bí mật bắt buộc mã hoá hay không.
     */
    public static function isSecretSetting(string $key): bool
    {
        if (function_exists('vpnIsSecretSetting')) {
            return vpnIsSecretSetting($key);
        }

        return false;
    }

    /**
     * Mã hoá chuỗi bí mật bằng thuật toán AEAD AES-256-GCM (định dạng enc:v1:...).
     */
    public static function sealSecret(string $plain): string
    {
        if (function_exists('vpnSealSecret')) {
            return vpnSealSecret($plain);
        }

        return CryptoBox::seal($plain);
    }

    /**
     * Giải mã chuỗi bí mật đã niêm phong; trả nguyên vẹn nếu là dữ liệu cũ chưa mã hoá.
     */
    public static function openSecret(string $stored): string
    {
        if (function_exists('vpnOpenSecret')) {
            return vpnOpenSecret($stored);
        }

        return CryptoBox::open($stored);
    }

    /**
     * Lấy địa chỉ IP thực của máy khách (đối chiếu Cloudflare / Reverse Proxy tin cậy).
     */
    public static function clientIp(): string
    {
        if (function_exists('clientIp')) {
            return clientIp();
        }

        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? (function_exists('request') ? request()->ip() : '0.0.0.0'));
        if (self::viaCloudflare() && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $remote = trim((string) $_SERVER['HTTP_CF_CONNECTING_IP']);
        }

        return substr($remote, 0, 64);
    }

    /**
     * Kiểm tra kết nối hiện tại có thực sự đi qua dải IP máy chủ Cloudflare hay không.
     */
    public static function viaCloudflare(): bool
    {
        if (function_exists('viaCloudflare')) {
            return viaCloudflare();
        }

        $peer = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        if (IpRange::isLoopback($peer) && !empty($_SERVER['HTTP_X_REAL_IP'])) {
            $peer = trim((string) $_SERVER['HTTP_X_REAL_IP']);
        }

        return IpRange::isCloudflare($peer);
    }

    /**
     * Kiểm tra tiêu đề Origin của yêu cầu ghi dữ liệu để ngăn chặn tấn công CSRF chéo miền.
     */
    public static function checkOrigin(): void
    {
        if (function_exists('checkOrigin')) {
            checkOrigin();
            return;
        }

        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '' || $origin === 'null') {
            return;
        }

        $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
        $originPort = parse_url($origin, PHP_URL_PORT);
        $currentHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $fullOrigin = $originHost . ($originPort ? ':' . $originPort : '');
        $hostOnly = explode(':', $currentHost)[0];

        if ($fullOrigin !== $currentHost && $originHost !== $hostOnly) {
            throw new ApiException('Yêu cầu không hợp lệ.', ResponseEnum::HTTP_FORBIDDEN, ResponseEnum::CODE_FORBIDDEN);
        }
    }
}
