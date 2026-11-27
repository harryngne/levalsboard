<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * php artisan db:seed --force — dữ liệu khởi tạo an toàn cho máy thật (chạy lại nhiều lần không trùng):
 *   ClientAppSeeder (ứng dụng gợi ý) + AdminSeeder (khi có VPN_ADMIN_EMAIL).
 * Dữ liệu mẫu cho máy thử: php artisan db:seed --class=DemoSeeder
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([ClientAppSeeder::class, AdminSeeder::class]);
    }
}
