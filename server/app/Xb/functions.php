<?php
/*
 * Cầu nối cho các lớp định dạng đăng ký chép từ Xboard (app/Xb/Protocols): admin_setting() + subscribe_template()
 * đọc từ cài đặt của Sweetgram. Mẫu mặc định: resources/xb-rules (y như resources/rules của Xboard).
 */
if (!function_exists('admin_setting')) {
    function admin_setting($key = null, $default = null)
    {
        return match ($key) {
            'app_name' => function_exists('pxSubName') ? pxSubName() : (string)$default,
            'app_url' => function_exists('pxSubBase') ? pxSubBase() : (string)$default,
            'subscribe_url' => '',
            default => function_exists('setting') ? setting('xb_' . $key, $default) : $default,
        };
    }
}
if (!function_exists('subscribe_template')) {
    /** Mẫu cấu hình theo client: admin sửa trong trang quản trị (settings.px_tpl_full_<name>), trống = mẫu mặc định của Xboard */
    function subscribe_template(string $name): ?string
    {
        // 11.37: thứ tự ưu tiên — bản nháp đang xem trước → mẫu riêng của khách → mẫu chung (admin) → mẫu mặc định
        if (array_key_exists($name, $GLOBALS['__xb_tpl_draft'] ?? [])) { $d = $GLOBALS['__xb_tpl_draft'][$name]; if ($d !== null && trim($d) !== '') return $d; }
        elseif (!empty($GLOBALS['__xb_uid']) && function_exists('db')) {
            try { $q = db()->prepare('SELECT content FROM px_tpl_user WHERE px_user_id = ? AND app = ?'); $q->execute([(int)$GLOBALS['__xb_uid'], $name]); $c = $q->fetchColumn(); if (is_string($c) && trim($c) !== '') return $c; } catch (\Throwable $e) {}
        }
        $v = function_exists('setting') ? trim((string)setting('px_tpl_full_' . $name, '')) : '';
        if ($v !== '') return $v;
        return xb_default_template($name);
    }
}
if (!function_exists('xb_default_template')) {
    function xb_default_template(string $name): ?string
    {
        $f = ['singbox' => 'default.sing-box.json', 'clash' => 'default.clash.yaml', 'clashmeta' => 'default.clash.yaml', 'stash' => 'default.clash.yaml',
            'surge' => 'default.surge.conf', 'surfboard' => 'default.surfboard.conf'][$name] ?? null;
        $p = $f ? resource_path('xb-rules/' . $f) : null;
        return $p && is_file($p) ? (string)file_get_contents($p) : null;
    }
}
