<?php

declare(strict_types=1);

namespace App\Utils;

/**
 * Tiện ích kiểm tra địa chỉ IPv4 / IPv6 có nằm trong dải mạng CIDR hoặc danh sách dải IP hay không.
 */
final class IpRange
{
    /**
     * Danh sách dải IP máy chủ cạnh chính thức của Cloudflare (IPv4 & IPv6).
     *
     * @var array<int, string>
     */
    public const CLOUDFLARE_CIDRS = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    /**
     * Không cho phép khởi tạo trực tiếp.
     */
    private function __construct()
    {
    }

    /**
     * Kiểm tra một địa chỉ IP (IPv4 hoặc IPv6) có thuộc dải CIDR (hoặc khớp chính xác một IP đơn lẻ) hay không.
     */
    public static function inCidr(string $ip, string $cidr): bool
    {
        $ip = trim($ip);
        $cidr = trim($cidr);
        if ($ip === '' || $cidr === '') {
            return false;
        }

        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }

        // Hỗ trợ trường hợp truyền IP đơn lẻ không kèm hậu tố /prefix
        if (!str_contains($cidr, '/')) {
            $targetBin = @inet_pton($cidr);

            return $targetBin !== false && $ipBin === $targetBin;
        }

        [$subnet, $bitsRaw] = explode('/', $cidr, 2);
        if ($bitsRaw === '' || !ctype_digit($bitsRaw)) {
            return false;
        }

        $subnetBin = @inet_pton($subnet);
        if ($subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $bits = (int) $bitsRaw;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        if ($bits === 0) {
            return true;
        }

        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }
        if ($remBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remBits)) & 0xff;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
    }

    /**
     * Kiểm tra địa chỉ IP có khớp ít nhất một phần tử trong danh sách các IP / CIDR cho trước hay không.
     *
     * @param array<int, string> $cidrs
     */
    public static function inList(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $entry) {
            if (is_string($entry) && self::inCidr($ip, $entry)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Kiểm tra địa chỉ IP có phải loopback cục bộ (127.0.0.0/8 hoặc ::1) hay không.
     */
    public static function isLoopback(string $ip): bool
    {
        return $ip === '::1' || $ip === '::ffff:127.0.0.1' || self::inCidr($ip, '127.0.0.0/8');
    }

    /**
     * Kiểm tra địa chỉ IP có nằm trong dải máy chủ Cloudflare hay không.
     */
    public static function isCloudflare(string $ip): bool
    {
        return self::inList($ip, self::CLOUDFLARE_CIDRS);
    }
}
