<?php

declare(strict_types=1);

namespace App\Helpers;

use App\Utils\Dict;
use DateTimeInterface;
use Normalizer;

/**
 * Tiện ích định dạng dung lượng lưu lượng, tiền tệ, ngày giờ ISO-8601 và chuẩn hoá địa chỉ email.
 */
final class FormatHelper
{
    /**
     * Không cho phép khởi tạo trực tiếp.
     */
    private function __construct()
    {
    }

    /**
     * Định dạng dung lượng byte sang chuỗi đơn vị dễ đọc (B, KB, MB, GB, TB).
     */
    public static function bytes(int|float $bytes, int $precision = 2): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $power = min((int) floor(log((float) $bytes, 1024)), count($units) - 1);
        $value = $bytes / (1024 ** $power);

        return round($value, $power === 0 ? 0 : $precision) . ' ' . $units[$power];
    }

    /**
     * Quy đổi số byte sang đơn vị Gigabyte (GB).
     */
    public static function toGb(int|float $bytes, int $precision = 2): float
    {
        if ($bytes <= 0) {
            return 0.0;
        }

        return round((float) $bytes / 1073741824, $precision);
    }

    /**
     * Định dạng số tiền từ đơn vị nhỏ nhất (đồng, cent...) sang chuỗi kèm mã tiền tệ.
     */
    public static function money(int $minorAmount, ?string $currency = null): string
    {
        if ($currency === null && function_exists('ptMoney')) {
            return ptMoney($minorAmount);
        }

        $cur = strtoupper(trim($currency ?: (function_exists('ptCur') ? ptCur() : 'VND')));
        $decimals = Dict::CURRENCY_DECIMALS[$cur] ?? 0;
        $major = $minorAmount / (10 ** $decimals);

        return number_format($major, $decimals, ',', '.') . ' ' . $cur;
    }

    /**
     * Chuyển đổi chuỗi ngày giờ UTC ('Y-m-d H:i:s'), timestamp hoặc đối tượng ngày sang chuẩn ISO-8601 UTC.
     */
    public static function toIso(DateTimeInterface|int|string|null $time): ?string
    {
        if ($time === null || $time === '') {
            return null;
        }

        if ($time instanceof DateTimeInterface) {
            return gmdate('Y-m-d\TH:i:s\Z', $time->getTimestamp());
        }

        if (is_int($time) || ctype_digit((string) $time)) {
            return gmdate('Y-m-d\TH:i:s\Z', (int) $time);
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $time)) {
            return str_replace(' ', 'T', $time) . 'Z';
        }

        $ts = strtotime($time);

        return $ts !== false ? gmdate('Y-m-d\TH:i:s\Z', $ts) : null;
    }

    /**
     * Chuyển chuỗi thời gian ISO-8601 về định dạng UTC 'Y-m-d H:i:s' lưu trong cơ sở dữ liệu.
     */
    public static function fromIso(?string $iso): ?string
    {
        if ($iso === null || trim($iso) === '') {
            return null;
        }

        if (function_exists('fromIso')) {
            return fromIso($iso);
        }

        $ts = strtotime($iso);

        return $ts !== false ? gmdate('Y-m-d H:i:s', $ts) : null;
    }

    /**
     * Chuẩn hoá địa chỉ email (NFC Unicode, chữ thường phần tên, tên miền quốc tế sang Punycode).
     */
    public static function normalizeEmail(string $email): string
    {
        if (function_exists('ptEmailNorm')) {
            return ptEmailNorm($email);
        }

        $clean = trim($email);
        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($clean, Normalizer::FORM_C);
            if (is_string($normalized)) {
                $clean = $normalized;
            }
        }

        $atPos = strrpos($clean, '@');
        if ($atPos === false) {
            return mb_strtolower($clean, 'UTF-8');
        }

        $local = mb_strtolower(substr($clean, 0, $atPos), 'UTF-8');
        $domain = substr($clean, $atPos + 1);
        $ascii = function_exists('idn_to_ascii')
            ? @idn_to_ascii($domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46)
            : false;

        return $local . '@' . ($ascii === false ? mb_strtolower($domain, 'UTF-8') : strtolower($ascii));
    }

    /**
     * Rút gọn email về dạng gốc để chống đăng ký trùng lặp (bỏ nhãn +tag và dấu chấm của Gmail).
     */
    public static function canonicalEmail(string $email): string
    {
        $normalized = self::normalizeEmail($email);
        if (function_exists('ptCanon')) {
            return ptCanon($normalized);
        }

        if (!str_contains($normalized, '@')) {
            return $normalized;
        }

        [$local, $domain] = explode('@', $normalized, 2);
        $local = explode('+', $local, 2)[0];
        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return $local . '@' . $domain;
    }
}
