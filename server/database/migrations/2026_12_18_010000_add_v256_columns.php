<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.56: levals-node 0.64 (định tuyến tự học, chống nghẽn, kiểm tra SNI, tự nhảy cổng), xu điểm danh */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('px_nodes') && !Schema::hasColumn('px_nodes', 'smart_qos')) {
            Schema::table('px_nodes', function (Blueprint $t) {
                $t->string('smart_outs', 300)->nullable();
                $t->integer('smart_qos')->default(0);
                $t->integer('sni_check')->default(0);
                $t->string('evade_mode', 10)->default('block');
                $t->integer('hop_hours')->default(24);
            });
        }
        if (Schema::hasTable('pt_accounts') && !Schema::hasColumn('pt_accounts', 'coins')) {
            Schema::table('pt_accounts', function (Blueprint $t) { $t->integer('coins')->default(0); });
        }
        if (Schema::hasTable('pt_checkins') && !Schema::hasColumn('pt_checkins', 'coins')) {
            Schema::table('pt_checkins', function (Blueprint $t) { $t->integer('coins')->default(0); });
        }
        if (!Schema::hasTable('pt_coin_log')) {
            Schema::create('pt_coin_log', function (Blueprint $t) {
                $t->id();
                $t->integer('account_id')->index();
                $t->integer('delta');
                $t->integer('balance');
                $t->string('reason', 120);
                $t->dateTime('created_at')->nullable();
            });
        }
    }
    public function down(): void {}
};
