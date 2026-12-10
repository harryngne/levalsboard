<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 2.41: Levals RequestMeter™ — số request (kết nối mới) của từng khách theo ngày / giờ / node (levals-node ≥ 0.48).
return new class extends Migration
{
    public function up(): void
    {
        foreach (['px_stat', 'px_stat_hour'] as $tb) {
            if (Schema::hasTable($tb) && !Schema::hasColumn($tb, 'reqs')) {
                Schema::table($tb, fn (Blueprint $t) => $t->bigInteger('reqs')->default(0));
            }
        }
    }

    public function down(): void
    {
        foreach (['px_stat', 'px_stat_hour'] as $tb) {
            if (Schema::hasTable($tb) && Schema::hasColumn($tb, 'reqs')) {
                Schema::table($tb, fn (Blueprint $t) => $t->dropColumn('reqs'));
            }
        }
    }
};
