<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.50: ThreatShield theo node, lịch sử cấu hình node, dùng thử tự động */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('px_nodes') && !Schema::hasColumn('px_nodes', 'threat_block')) {
            Schema::table('px_nodes', function (Blueprint $t) { $t->integer('threat_block')->default(0); });
        }
        if (!Schema::hasTable('px_node_revisions')) {
            Schema::create('px_node_revisions', function (Blueprint $t) {
                $t->id();
                $t->integer('node_id')->index();
                $t->longText('data');
                $t->string('actor', 120)->nullable();
                $t->string('note', 120)->nullable();
                $t->dateTime('created_at')->nullable();
            });
        }
        if (!Schema::hasTable('pt_trials')) {
            Schema::create('pt_trials', function (Blueprint $t) {
                $t->id();
                $t->integer('account_id')->index();
                $t->string('email_norm', 190)->index();
                $t->string('ip', 64)->nullable();
                $t->string('ip_net', 32)->index();
                $t->string('device', 64)->nullable()->index();
                $t->integer('plan_id')->nullable();
                $t->dateTime('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('px_node_revisions');
        Schema::dropIfExists('pt_trials');
        if (Schema::hasTable('px_nodes') && Schema::hasColumn('px_nodes', 'threat_block')) {
            Schema::table('px_nodes', function (Blueprint $t) { $t->dropColumn('threat_block'); });
        }
    }
};
