<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.49: FairShare / AccessTrail theo node, AdShield theo khách / gói, mã giảm giá giữ chân riêng một tài khoản */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('px_nodes') && !Schema::hasColumn('px_nodes', 'fair_share_mbps')) {
            Schema::table('px_nodes', function (Blueprint $t) {
                $t->integer('fair_share_mbps')->default(0);   // 0 = tự đo, -1 = tắt
                $t->integer('access_trail')->default(0);
            });
        }
        if (Schema::hasTable('px_users') && !Schema::hasColumn('px_users', 'adblock')) {
            Schema::table('px_users', function (Blueprint $t) { $t->integer('adblock')->default(0); });
        }
        if (Schema::hasTable('pt_plans') && !Schema::hasColumn('pt_plans', 'adblock')) {
            Schema::table('pt_plans', function (Blueprint $t) { $t->integer('adblock')->default(0); });
        }
        if (Schema::hasTable('pt_coupons') && !Schema::hasColumn('pt_coupons', 'account_id')) {
            Schema::table('pt_coupons', function (Blueprint $t) { $t->integer('account_id')->nullable(); });
        }
    }

    public function down(): void
    {
        foreach ([['px_nodes', ['fair_share_mbps', 'access_trail']], ['px_users', ['adblock']], ['pt_plans', ['adblock']], ['pt_coupons', ['account_id']]] as [$tb, $cols]) {
            if (Schema::hasTable($tb)) Schema::table($tb, function (Blueprint $t) use ($cols) { $t->dropColumn($cols); });
        }
    }
};
