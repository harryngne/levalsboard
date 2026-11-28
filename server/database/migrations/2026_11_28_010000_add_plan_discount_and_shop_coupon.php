<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // % giảm giá hiển thị trên thẻ gói VPN (0 = không giảm).
        if (Schema::hasTable('pt_plans') && !Schema::hasColumn('pt_plans', 'discount')) {
            Schema::table('pt_plans', function (Blueprint $table) {
                $table->integer('discount')->default(0);
            });
        }
        // Cho phép mã giảm giá dùng cho cửa hàng (shop), không chỉ gói VPN.
        if (Schema::hasTable('pt_coupons') && !Schema::hasColumn('pt_coupons', 'for_shop')) {
            Schema::table('pt_coupons', function (Blueprint $table) {
                $table->boolean('for_shop')->default(false);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pt_plans') && Schema::hasColumn('pt_plans', 'discount')) {
            Schema::table('pt_plans', function (Blueprint $table) { $table->dropColumn('discount'); });
        }
        if (Schema::hasTable('pt_coupons') && Schema::hasColumn('pt_coupons', 'for_shop')) {
            Schema::table('pt_coupons', function (Blueprint $table) { $table->dropColumn('for_shop'); });
        }
    }
};
