<?php

declare(strict_types=1);

namespace App\Traits;

use App\Utils\CryptoBox;
use Illuminate\Database\Eloquent\Casts\Attribute;

/**
 * Trait dùng cho các model Plugin hoặc Cổng thanh toán để giải mã / mã hoá cột JSON `config` trong suốt.
 */
trait HasPluginConfig
{
    /**
     * Thuộc tính truy cập / ghi đè cột `config` dưới dạng mảng PHP (hỗ trợ cả chuỗi JSON được mã hoá tĩnh).
     */
    protected function config(): Attribute
    {
        return Attribute::make(
            get: static function (mixed $value): array {
                if (is_array($value)) {
                    return $value;
                }
                if (!is_string($value) || trim($value) === '') {
                    return [];
                }

                $raw = CryptoBox::isSealed($value) ? CryptoBox::open($value) : $value;
                $decoded = json_decode($raw, true);

                return is_array($decoded) ? $decoded : [];
            },
            set: static function (mixed $value): string {
                if (is_string($value)) {
                    $decoded = json_decode($value, true);
                    if (is_array($decoded)) {
                        return (string) json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }

                    return '{}';
                }

                if (!is_array($value)) {
                    return '{}';
                }

                return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        );
    }

    /**
     * Đọc một khoá con trong cấu hình (hỗ trợ ký hiệu dấu chấm); trả toàn bộ mảng nếu $key = null.
     */
    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        /** @var array<string, mixed> $cfg */
        $cfg = is_array($this->config) ? $this->config : [];
        if ($key === null || $key === '') {
            return $cfg;
        }

        return data_get($cfg, $key, $default);
    }

    /**
     * Cập nhật một khoá hoặc gán mảng cấu hình mới lên đối tượng model hiện tại.
     *
     * @param string|array<string, mixed> $key
     */
    public function setConfig(string|array $key, mixed $value = null): static
    {
        /** @var array<string, mixed> $cfg */
        $cfg = is_array($this->config) ? $this->config : [];

        if (is_array($key)) {
            $cfg = array_replace($cfg, $key);
        } else {
            data_set($cfg, $key, $value);
        }

        $this->config = $cfg;

        return $this;
    }
}
