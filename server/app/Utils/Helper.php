<?php

declare(strict_types=1);

namespace App\Utils;

use App\Xb\Helper as XbHelper;

/**
 * Bộ hàm tiện ích tĩnh tương thích hoàn toàn với App\Utils\Helper của Xboard.
 */
class Helper
{
    /**
     * Sinh chuỗi định danh UUID v4 chuẩn (khi $format = true) hoặc mã băm MD5 ngẫu nhiên (khi $format = false).
     */
    public static function guid(bool $format = false): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        $uuid = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));

        return $format ? $uuid : md5($uuid . '-' . time());
    }

    /**
     * Sinh chuỗi ký tự ngẫu nhiên an toàn mật mã với độ dài tuỳ chọn.
     */
    public static function randomChar(int $len, bool $special = false): string
    {
        if ($len <= 0) {
            return '';
        }

        $alphabet = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
        if ($special) {
            $alphabet .= '!@#$?|{/:;%^&*()-_[]}<>~+=,.';
        }

        $maxIdx = strlen($alphabet) - 1;
        $result = '';
        for ($i = 0; $i < $len; $i++) {
            $result .= $alphabet[random_int(0, $maxIdx)];
        }

        return $result;
    }

    /**
     * Kiểm tra mật khẩu theo nhiều thuật toán băm cũ (V2Board / Xboard) hoặc bcrypt / Argon2 hiện đại.
     */
    public static function multiPasswordVerify(?string $algo, ?string $salt, string $password, string $hash): bool
    {
        if ($hash === '') {
            return false;
        }

        $saltStr = (string) ($salt ?? '');

        return match ((string) $algo) {
            'md5' => hash_equals($hash, md5($password)),
            'sha256' => hash_equals($hash, hash('sha256', $password)),
            'md5salt' => hash_equals($hash, md5($password . $saltStr)),
            'sha256salt' => hash_equals($hash, hash('sha256', $password . $saltStr)),
            default => password_verify($password, $hash),
        };
    }

    /**
     * Quy đổi số byte sang chuỗi lưu lượng dễ đọc (B, KB, MB, GB) theo chuẩn Xboard.
     */
    public static function trafficConvert(int|float $byte): string
    {
        if ($byte <= 0) {
            return '0 B';
        }

        $kb = 1024;
        $mb = 1048576;
        $gb = 1073741824;
        $tb = 1099511627776;

        if ($byte >= $tb) {
            return round((float) $byte / $tb, 2) . ' TB';
        }
        if ($byte >= $gb) {
            return round((float) $byte / $gb, 2) . ' GB';
        }
        if ($byte >= $mb) {
            return round((float) $byte / $mb, 2) . ' MB';
        }
        if ($byte >= $kb) {
            return round((float) $byte / $kb, 2) . ' KB';
        }

        return round((float) $byte, 2) . ' B';
    }

    /**
     * Mã hoá thành phần URI tương đương hàm encodeURIComponent() của JavaScript.
     */
    public static function encodeURIComponent(string $str): string
    {
        return strtr(rawurlencode($str), [
            '%21' => '!',
            '%2A' => '*',
            '%27' => "'",
            '%28' => '(',
            '%29' => ')',
        ]);
    }

    /**
     * Sinh mã đơn hàng duy nhất theo thời gian thực kèm hậu tố ngẫu nhiên.
     */
    public static function generateOrderNo(): string
    {
        return XbHelper::generateOrderNo();
    }

    /**
     * Mã hoá chuỗi sang Base64 an toàn trên URL (bỏ dấu đệm '=').
     */
    public static function base64EncodeUrlSafe(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Bọc ngoặc vuông cho địa chỉ IPv6 khi ghép vào chuỗi host:port.
     */
    public static function wrapIPv6(string $addr): string
    {
        return filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            ? '[' . $addr . ']'
            : $addr;
    }

    /**
     * Lấy đường dẫn đăng ký (subscription URL) đầy đủ cho mã token của người dùng proxy.
     */
    public static function getSubscribeUrl(string $token, ?string $subscribeUrl = null): string
    {
        return (string) XbHelper::getSubscribeUrl($token, $subscribeUrl);
    }

    /**
     * Thoát các ký tự đặc biệt khi gửi tin nhắn định dạng Markdown qua Telegram Bot.
     */
    public static function escapeMarkdown(string $text): string
    {
        return XbHelper::escapeMarkdown($text);
    }
}
