<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Tạo (hoặc nâng quyền) tài khoản quản trị — quản trị viên = khách cổng có role "admin".
 *   VPN_ADMIN_EMAIL=ban@gmail.com VPN_ADMIN_PASSWORD='...' php artisan db:seed --class=AdminSeeder --force
 * Không đặt VPN_ADMIN_PASSWORD → sinh mật khẩu ngẫu nhiên và in ra một lần. Email đã có → chỉ nâng quyền admin (giữ mật khẩu).
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = strtolower(trim((string)env('VPN_ADMIN_EMAIL', '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $this->command?->warn('Bỏ qua AdminSeeder: chưa đặt VPN_ADMIN_EMAIL.'); return; }
        $now = gmdate('Y-m-d H:i:s');
        $row = DB::table('pt_accounts')->where('email', $email)->first();
        if ($row) {
            DB::table('pt_accounts')->where('id', $row->id)->update(['role' => 'admin', 'status' => 'active', 'updated_at' => $now]);
            $this->command?->info("Đã nâng quyền admin cho $email (#{$row->id}).");
            return;
        }
        $pass = (string)env('VPN_ADMIN_PASSWORD', '');
        $shown = $pass === '' ? ($pass = substr(strtr(base64_encode(random_bytes(12)), '+/', 'Kz'), 0, 14)) : null;
        $id = DB::table('pt_accounts')->insertGetId(['email' => $email, 'email_canon' => $email, 'pass_hash' => password_hash($pass, PASSWORD_DEFAULT),
            'role' => 'admin', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
        $this->command?->info("Đã tạo admin $email (#$id)." . ($shown ? " Mật khẩu: $shown — đổi ngay sau khi đăng nhập." : ''));
    }
}
