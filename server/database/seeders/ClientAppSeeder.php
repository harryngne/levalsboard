<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Ứng dụng VPN gợi ý cho khách (pt_clients) — admin sửa / ẩn / thêm được ở trang quản trị.
 * Mẫu link nhập: {url} {url_enc} {url_b64} {name} {name_enc}; flag = định dạng đăng ký app cần.
 * Chỉ thêm khi bảng còn trống (chạy lại nhiều lần không trùng). Migration tạo bảng pt_clients tự gọi seeder này.
 */
class ClientAppSeeder extends Seeder
{
    public const APPS = [
        ['Shadowrocket', 'ios', 'shadowrocket://add/sub://{url_b64}?remark={name_enc}', '', 'https://apps.apple.com/app/shadowrocket/id932747118'],
        ['Stash', 'ios', 'stash://install-config?url={url_enc}&name={name_enc}', 'clash', 'https://apps.apple.com/app/stash-rule-based-proxy/id1596063349'],
        ['sing-box', 'ios,android,macos', 'sing-box://import-remote-profile?url={url_enc}#{name_enc}', 'singbox', 'https://sing-box.sagernet.org/clients/'],
        ['Hiddify', 'ios,android,windows,macos,linux', 'hiddify://import/{url}#{name_enc}', '', 'https://github.com/hiddify/hiddify-app/releases'],
        ['v2rayNG', 'android', 'v2rayng://install-config?url={url_enc}#{name_enc}', '', 'https://github.com/2dust/v2rayNG/releases'],
        ['Clash Verge Rev', 'windows,macos,linux', 'clash://install-config?url={url_enc}&name={name_enc}', 'clash', 'https://github.com/clash-verge-rev/clash-verge-rev/releases'],
        ['FlClash', 'android,windows,macos,linux', 'clash://install-config?url={url_enc}&name={name_enc}', 'clash', 'https://github.com/chen08209/FlClash/releases'],
        ['Karing', 'ios,android,windows,macos', 'karing://install-config?url={url_enc}&name={name_enc}', '', 'https://karing.app/download'],
        ['Surge', 'ios,macos', 'surge:///install-config?url={url_enc}', 'surge', 'https://apps.apple.com/app/surge-5/id1442620678'],
    ];

    public function run(): void
    {
        if (DB::table('pt_clients')->exists()) return;
        $now = gmdate('Y-m-d H:i:s');
        foreach (self::APPS as $i => [$name, $plat, $scheme, $flag, $dl])
            DB::table('pt_clients')->insert(['name' => $name, 'platforms' => $plat, 'scheme' => $scheme, 'flag' => $flag ?: null, 'download' => $dl, 'sort' => $i, 'show_client' => 1, 'created_at' => $now, 'updated_at' => $now]);
        if (!DB::table('settings')->where('k', 'pt_cl_surge')->exists()) DB::table('settings')->insert(['k' => 'pt_cl_surge', 'v' => '1']);
    }
}
