<?php

declare(strict_types=1);

namespace App\Support;

use App\Interfaces\SettingStoreInterface;
use App\Models\Setting as SettingModel;

/**
 * Dịch vụ lưu trữ và truy xuất cài đặt hệ thống cài đặt giao diện SettingStoreInterface.
 * Hoạt động dựa trên hàm lõi `setting()` / `setSetting()` có bộ đệm Redis/APCu và mã hoá tĩnh AEAD.
 */
class Setting implements SettingStoreInterface
{
    /**
     * Đọc giá trị của một khoá cài đặt; trả về $default nếu khoá chưa được thiết lập.
     */
    public function get(string $key, ?string $default = null): ?string
    {
        if (function_exists('setting')) {
            return setting($key, $default);
        }

        $record = SettingModel::query()->find($key);

        return $record !== null ? (string) ($record->v ?? '') : $default;
    }

    /**
     * Ghi hoặc cập nhật một khoá cài đặt (tự động mã hoá nếu là khoá nhạy cảm và làm mới cache).
     */
    public function set(string $key, string $value): void
    {
        if (function_exists('setSetting')) {
            setSetting($key, $value);
            return;
        }

        SettingModel::query()->updateOrCreate(['k' => $key], ['v' => $value]);
    }

    /**
     * Đọc nhiều khoá cài đặt trong một lần gọi và trả mảng kết hợp [khoá => giá trị].
     *
     * @param array<int, string> $keys
     * @return array<string, ?string>
     */
    public function many(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        if (function_exists('settingsMany')) {
            return settingsMany($keys);
        }

        $out = [];
        foreach ($keys as $key) {
            $out[(string) $key] = $this->get((string) $key);
        }

        return $out;
    }

    /**
     * Đọc cài đặt kiểu boolean ('1', 'true', 'yes', 'on' => true).
     */
    public function bool(string $key, bool $default = false): bool
    {
        $val = $this->get($key);
        if ($val === null) {
            return $default;
        }

        return in_array(strtolower(trim($val)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Đọc cài đặt kiểu số nguyên.
     */
    public function int(string $key, int $default = 0): int
    {
        $val = $this->get($key);

        return $val !== null && is_numeric($val) ? (int) $val : $default;
    }

    /**
     * Đọc cài đặt dạng chuỗi JSON và giải mã thành mảng.
     *
     * @param array<mixed> $default
     * @return array<mixed>
     */
    public function json(string $key, array $default = []): array
    {
        $val = $this->get($key);
        if ($val === null || trim($val) === '') {
            return $default;
        }

        $decoded = json_decode($val, true);

        return is_array($decoded) ? $decoded : $default;
    }
}
