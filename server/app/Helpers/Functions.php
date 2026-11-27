<?php

declare(strict_types=1);

/**
 * Các hàm trợ giúp toàn cục tương thích Xboard và hệ thống Hook của Plugin.
 * Mọi hàm đều được bọc kiểm tra function_exists để không xung đột khi nạp nhiều lần.
 */

if (!function_exists('admin_setting')) {
    /**
     * Đọc hoặc ghi cài đặt hệ thống theo chuẩn Xboard:
     * - Truyền mảng ở tham số đầu tiên: ghi hàng loạt khoá vào bảng settings qua setSetting().
     * - Truyền chuỗi khoá: đọc giá trị qua setting() (hỗ trợ cả tiền tố xb_ cũ và giải mã JSON nếu cần).
     * - Không truyền tham số (null): trả mảng toàn bộ các khoá cài đặt hiện có.
     */
    function admin_setting(string|array|null $key = null, mixed $default = null): mixed
    {
        // Chế độ ghi hàng loạt khi $key là mảng kết hợp (tương thích Xboard)
        if (is_array($key)) {
            foreach ($key as $k => $v) {
                $encoded = is_array($v) || is_object($v)
                    ? (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : ($v === null ? '' : (is_bool($v) ? ($v ? '1' : '0') : (string) $v));

                if (function_exists('setSetting')) {
                    setSetting((string) $k, $encoded);
                } else {
                    \App\Models\Setting::query()->updateOrCreate(['k' => (string) $k], ['v' => $encoded]);
                }
            }

            return true;
        }

        // Chế độ đọc toàn bộ danh sách cài đặt khi gọi admin_setting() không tham số
        if ($key === null) {
            if (function_exists('db')) {
                $all = [];
                foreach (db()->query('SELECT k, v FROM settings')->fetchAll() as $row) {
                    $k = (string) $row['k'];
                    $val = (string) ($row['v'] ?? '');
                    $all[$k] = function_exists('vpnOpenSecret') ? vpnOpenSecret($val) : $val;
                }

                return $all;
            }

            return \App\Models\Setting::query()->get()->pluck('v', 'k')->all();
        }

        // Các khoá đặc biệt tương thích với bộ sinh cấu hình đăng ký Xboard
        if ($key === 'app_name') {
            $val = function_exists('setting') ? setting('app_name') : null;
            if ($val !== null && $val !== '') {
                return $val;
            }

            return function_exists('pxSubName') ? pxSubName() : $default;
        }

        if ($key === 'app_url') {
            $val = function_exists('setting') ? setting('app_url') : null;
            if ($val !== null && $val !== '') {
                return $val;
            }

            return function_exists('pxSubBase') ? pxSubBase() : $default;
        }

        if ($key === 'subscribe_url') {
            $val = function_exists('setting') ? setting('subscribe_url') : null;

            return $val ?? ($default ?? '');
        }

        // Tra cứu trực tiếp theo khoá, dự phòng sang tiền tố xb_<key> của cầu nối cũ
        if (function_exists('setting')) {
            $direct = setting($key);
            if ($direct !== null) {
                return $direct;
            }

            $prefixed = setting('xb_' . $key);
            if ($prefixed !== null) {
                return $prefixed;
            }

            return $default;
        }

        $record = \App\Models\Setting::query()->find($key) ?? \App\Models\Setting::query()->find('xb_' . $key);

        return $record !== null ? $record->v : $default;
    }
}

if (!function_exists('plugin_action')) {
    /**
     * Phát sự kiện hành động (action hook) tới toàn bộ các plugin đang lắng nghe.
     * Tự động bỏ qua an toàn nếu HookManager chưa được khởi tạo.
     */
    function plugin_action(string $hook, mixed $payload = null): void
    {
        $managerClass = 'App\\Services\\Plugin\\HookManager';
        if (!class_exists($managerClass) || !method_exists($managerClass, 'call')) {
            return;
        }

        static $isStatic = null;
        if ($isStatic === null) {
            $isStatic = (new \ReflectionMethod($managerClass, 'call'))->isStatic();
        }

        if ($isStatic) {
            $managerClass::call($hook, $payload);
            return;
        }

        if (function_exists('app')) {
            app($managerClass)->call($hook, $payload);
        }
    }
}

if (!function_exists('plugin_filter')) {
    /**
     * Đưa dữ liệu đi qua chuỗi bộ lọc (filter hook) của các plugin đang kích hoạt.
     * Trả nguyên giá trị đầu vào nếu HookManager chưa tồn tại hoặc chưa có bộ lọc nào.
     */
    function plugin_filter(string $hook, mixed $value, mixed ...$args): mixed
    {
        $managerClass = 'App\\Services\\Plugin\\HookManager';
        if (!class_exists($managerClass) || !method_exists($managerClass, 'filter')) {
            return $value;
        }

        static $isStatic = null;
        if ($isStatic === null) {
            $isStatic = (new \ReflectionMethod($managerClass, 'filter'))->isStatic();
        }

        if ($isStatic) {
            return $managerClass::filter($hook, $value, ...$args);
        }

        if (function_exists('app')) {
            return app($managerClass)->filter($hook, $value, ...$args);
        }

        return $value;
    }
}
