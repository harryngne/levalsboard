<?php

namespace Database\Seeders;

use App\Models\PtAccount;
use App\Models\PtPlan;
use App\Models\PxGroup;
use App\Models\PxNode;
use Illuminate\Database\Seeder;

/**
 * Dữ liệu mẫu cho máy thử (KHÔNG chạy trên máy thật): 1 nhóm, 3 gói, 3 node, 1 admin (admin@example.com / password), 15 khách.
 *   php artisan db:seed --class=DemoSeeder
 * Cần thư viện dev (fakerphp/faker): composer install (không --no-dev).
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) { $this->command?->error('DemoSeeder chỉ dành cho máy thử (APP_ENV khác production).'); return; }
        $g = PxGroup::factory()->create(['name' => 'Mặc định']);
        PtPlan::factory()->create(['name' => 'Gói Cơ bản', 'transfer_gb' => 100, 'device_limit' => 2, 'price_month' => 50000, 'price_quarter' => 140000, 'price_year' => 500000, 'group_id' => $g->id, 'sort' => 1]);
        PtPlan::factory()->create(['name' => 'Gói Pro', 'transfer_gb' => 500, 'device_limit' => 0, 'price_month' => 120000, 'price_quarter' => 340000, 'price_year' => 1200000, 'group_id' => $g->id, 'sort' => 2]);
        PtPlan::factory()->hidden()->create(['name' => 'Gói nội bộ', 'sort' => 3]);
        PxNode::factory()->count(3)->inGroups([$g->id])->create();
        if (!PtAccount::where('email', 'admin@example.com')->exists()) PtAccount::factory()->admin()->create(['email' => 'admin@example.com', 'email_canon' => 'admin@example.com']);
        PtAccount::factory()->count(14)->create();
        PtAccount::factory()->banned()->create();
        $this->call(ClientAppSeeder::class);
        $this->command?->info('Xong dữ liệu mẫu — đăng nhập admin@example.com / password.');
    }
}
