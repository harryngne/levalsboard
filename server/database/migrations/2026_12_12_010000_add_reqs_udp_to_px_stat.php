<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 2.45: Levals RequestMeter™ — phần request UDP (luồng UDP mới) trong tổng `reqs` (levals-node ≥ 0.52).
return new class extends Migration
{
    public function up(): void
    {
        foreach (['px_stat', 'px_stat_hour'] as $tb) {
            if (Schema::hasTable($tb) && !Schema::hasColumn($tb, 'reqs_udp')) {
                Schema::table($tb, fn (Blueprint $t) => $t->bigInteger('reqs_udp')->default(0));
            }
        }
    }

    public function down(): void
    {
        foreach (['px_stat', 'px_stat_hour'] as $tb) {
            if (Schema::hasTable($tb) && Schema::hasColumn($tb, 'reqs_udp')) {
                Schema::table($tb, fn (Blueprint $t) => $t->dropColumn('reqs_udp'));
            }
        }
    }
};
