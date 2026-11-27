<?php

declare(strict_types=1);

namespace App\Utils;

use Throwable;

/**
 * Lớp bọc mã hoá xác thực AEAD AES-256-GCM (tương thích định dạng `enc:v1:...` của bảng settings).
 */
final class CryptoBox
{
    public const PREFIX = 'enc:v1:';
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;
    private const DEFAULT_AAD = 'levals-settings-v1';
    private const DEFAULT_KDF_CONTEXT = 'levals-vpn:settings-aead:v1';

    /**
     * Không cho phép khởi tạo trực tiếp.
     */
    private function __construct()
    {
    }

    /**
     * Kiểm tra chuỗi dữ liệu đã ở trạng thái niêm phong AES-256-GCM hay chưa.
     */
    public static function isSealed(string $value): bool
    {
        return str_starts_with($value, self::PREFIX);
    }

    /**
     * Mã hoá chuỗi văn bản thuần sang định dạng `enc:v1:<base64(iv12 . tag16 . ciphertext)>`.
     */
    public static function seal(string $plain, string $aad = self::DEFAULT_AAD, ?string $rawKey = null): string
    {
        if ($plain === '' || self::isSealed($plain)) {
            return $plain;
        }

        // Dùng hàm lõi khi dùng cấu hình mặc định để đảm bảo đồng nhất 100%
        if ($rawKey === null && $aad === self::DEFAULT_AAD && function_exists('vpnSealSecret')) {
            return vpnSealSecret($plain);
        }

        $key = self::deriveKey($rawKey);
        if ($key === null || !function_exists('openssl_encrypt')) {
            return $plain;
        }

        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, self::TAG_LENGTH);
        if ($ciphertext === false || strlen($tag) !== self::TAG_LENGTH) {
            return $plain;
        }

        return self::PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Giải mã chuỗi `enc:v1:...` về văn bản gốc; trả nguyên chuỗi nếu dữ liệu chưa mã hoá.
     */
    public static function open(string $stored, string $aad = self::DEFAULT_AAD, ?string $rawKey = null): string
    {
        if ($stored === '' || !self::isSealed($stored)) {
            return $stored;
        }

        if ($rawKey === null && $aad === self::DEFAULT_AAD && function_exists('vpnOpenSecret')) {
            return vpnOpenSecret($stored);
        }

        $key = self::deriveKey($rawKey);
        if ($key === null || !function_exists('openssl_decrypt')) {
            return '';
        }

        $binary = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if (!is_string($binary) || strlen($binary) < self::IV_LENGTH + self::TAG_LENGTH) {
            return '';
        }

        $iv = substr($binary, 0, self::IV_LENGTH);
        $tag = substr($binary, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($binary, self::IV_LENGTH + self::TAG_LENGTH);
        $plain = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);

        return is_string($plain) ? $plain : '';
    }

    /**
     * Dẫn xuất khoá đối xứng 32 byte từ APP_KEY bằng HMAC-SHA256 tách miền chuyên biệt.
     */
    public static function deriveKey(?string $rawKey = null, string $context = self::DEFAULT_KDF_CONTEXT): ?string
    {
        $raw = $rawKey ?? '';
        if ($raw === '') {
            try {
                if (function_exists('config')) {
                    $raw = (string) config('app.key', '');
                }
            } catch (Throwable) {
            }
        }
        if ($raw === '') {
            $raw = (string) env('APP_KEY', '');
        }
        if ($raw === '') {
            return null;
        }

        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            if (is_string($decoded) && strlen($decoded) >= 16) {
                $raw = $decoded;
            }
        }

        return hash_hmac('sha256', $context, $raw, true);
    }
}
