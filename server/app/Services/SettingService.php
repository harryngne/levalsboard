<?php

declare(strict_types=1);

namespace App\Services;

use App\Services\Plugin\HookManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Dịch vụ quản lý cài đặt trung tâm của hệ thống:
 *  - Bọc các thao tác đọc/ghi bảng `settings` (tự động giải mã/mã hoá AEAD các khoá bí mật qua `setting()` / `setSetting()`)
 *  - Tổng hợp cấu hình công khai cho cổng khách hàng kết hợp `LandingService`, `ThemeService` và bộ lọc `HookManager`.
 */
class SettingService
{
    public function __construct(
        protected LandingService $landingService,
        protected ThemeService $themeService,
        protected PaymentService $paymentService,
    ) {
    }

    /**
     * Đọc giá trị chuỗi của một khoá cài đặt.
     */
    public function get(string $key, ?string $default = null): ?string
    {
        try {
            if (function_exists('setting')) {
                return setting($key, $default);
            }
            if (Schema::hasTable('settings')) {
                $val = DB::table('settings')->where('k', $key)->value('v');
                if ($val === null) {
                    return $default;
                }
                $str = (string)$val;
                return function_exists('vpnOpenSecret') ? vpnOpenSecret($str) : $str;
            }
        } catch (Throwable) {
        }
        return $default;
    }

    /**
     * Đọc giá trị kiểu boolean (`'1'`, `'true'`, `true`).
     */
    public function getBool(string $key, bool $default = false): bool
    {
        $val = $this->get($key);
        if ($val === null) {
            return $default;
        }
        return in_array(strtolower(trim($val)), ['1', 'true', 'yes', 'on'], true);
    }

    /**
     * Đọc giá trị kiểu số nguyên.
     */
    public function getInt(string $key, int $default = 0): int
    {
        $val = $this->get($key);
        return $val !== null && is_numeric($val) ? (int)$val : $default;
    }

    /**
     * Đọc và giải mã giá trị kiểu mảng JSON.
     *
     * @param array<string, mixed> $default
     * @return array<string, mixed>
     */
    public function getJson(string $key, array $default = []): array
    {
        $val = $this->get($key);
        if ($val === null || trim($val) === '') {
            return $default;
        }
        $decoded = json_decode($val, true);
        return is_array($decoded) ? $decoded : $default;
    }

    /**
     * Đọc nhiều khoá cài đặt cùng một lúc.
     *
     * @param array<int, string> $keys
     * @return array<string, ?string>
     */
    public function many(array $keys): array
    {
        if (function_exists('settingsMany')) {
            return settingsMany($keys);
        }
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = $this->get($k);
        }
        return $out;
    }

    /**
     * Ghi một khoá cài đặt vào CSDL (tự động chuyển đổi mảng sang JSON, boolean sang '1'/'0' và mã hoá tĩnh nếu là khoá nhạy cảm).
     */
    public function set(string $key, mixed $value): void
    {
        if (is_bool($value)) {
            $strVal = $value ? '1' : '0';
        } elseif (is_array($value)) {
            $strVal = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        } elseif ($value === null) {
            $strVal = '';
        } else {
            $strVal = (string)$value;
        }

        if (function_exists('setSetting')) {
            setSetting($key, $strVal);
            return;
        }

        if (Schema::hasTable('settings')) {
            $stored = ($strVal !== '' && function_exists('vpnIsSecretSetting') && vpnIsSecretSetting($key) && function_exists('vpnSealSecret'))
                ? vpnSealSecret($strVal)
                : $strVal;
            DB::table('settings')->updateOrInsert(['k' => $key], ['v' => $stored]);
        }
    }

    /**
     * Ghi hàng loạt các cặp khoá => giá trị vào bảng `settings`.
     *
     * @param array<string, mixed> $values
     */
    public function setMany(array $values): void
    {
        foreach ($values as $key => $val) {
            if (is_string($key) && $key !== '') {
                $this->set($key, $val);
            }
        }
    }

    /**
     * Dựng cấu hình công khai cho cổng khách hàng, gắn kèm giao diện `portal_ui`, `landing_cfg`,
     * phương thức thanh toán từ plugin và đi qua bộ lọc `portal.public_config`.
     *
     * @return array<string, mixed>
     */
    public function getPublicConfig(): array
    {
        $base = function_exists('ptPublicCfg') ? ptPublicCfg() : [
            'on' => true,
            'title' => (string)config('app.name', 'Levals VPN'),
        ];

        $base['methods'] = $this->paymentService->getAvailableMethods();
        $base['portal_ui'] = $this->themeService->get();
        if (!empty($base['landing']) && is_array($base['landing'])) {
            $base['landing']['cfg'] = $this->landingService->get();
        }

        $filtered = HookManager::filter('portal.public_config', $base);
        return is_array($filtered) ? $filtered : $base;
    }
}
