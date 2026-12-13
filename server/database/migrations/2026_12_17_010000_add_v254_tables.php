<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.54: levals-node 0.63 (AbuseGuard, AutoTune, né chặn), cài node 1 lệnh, tự thuê VPS, chấm điểm rủi ro, giữ chân khách */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('px_nodes') && !Schema::hasColumn('px_nodes', 'auto_evade')) {
            Schema::table('px_nodes', function (Blueprint $t) {
                $t->integer('abuse_guard')->default(0);
                $t->integer('abuse_minutes')->default(30);
                $t->text('abuse_clear')->nullable();
                $t->integer('auto_tune')->default(0);
                $t->integer('auto_evade')->default(0);
                $t->string('evade_ports', 200)->nullable();
            });
        }
        if (!Schema::hasTable('px_enroll')) {
            Schema::create('px_enroll', function (Blueprint $t) {
                $t->id();
                $t->string('token_hash', 64)->unique();
                $t->integer('template_id');
                $t->string('name', 60)->nullable();
                $t->integer('node_id')->nullable();
                $t->integer('cloud_id')->nullable();
                $t->string('ip', 64)->nullable();
                $t->string('created_by', 120)->nullable();
                $t->dateTime('expires_at');
                $t->dateTime('used_at')->nullable();
                $t->dateTime('created_at')->nullable();
            });
        }
        if (!Schema::hasTable('px_cloud_servers')) {
            Schema::create('px_cloud_servers', function (Blueprint $t) {
                $t->id();
                $t->string('provider', 20);
                $t->string('server_id', 64)->nullable();
                $t->string('ip', 64)->nullable();
                $t->string('status', 12)->index();
                $t->integer('node_id')->nullable();
                $t->string('reason', 255)->nullable();
                $t->string('created_by', 120)->nullable();
                $t->dateTime('created_at')->nullable();
                $t->dateTime('deleted_at')->nullable();
            });
        }
        if (Schema::hasTable('pt_accounts') && !Schema::hasColumn('pt_accounts', 'risk')) {
            Schema::table('pt_accounts', function (Blueprint $t) {
                $t->integer('risk')->default(0)->index();
                $t->string('risk_why', 255)->nullable();
            });
        }
        if (!Schema::hasTable('pt_retain_log')) {
            Schema::create('pt_retain_log', function (Blueprint $t) {
                $t->id();
                $t->integer('account_id')->index();
                $t->string('kind', 12);
                $t->string('coupon', 40)->nullable();
                $t->dateTime('sent_at')->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['px_enroll', 'px_cloud_servers', 'pt_retain_log'] as $tb) Schema::dropIfExists($tb);
        if (Schema::hasTable('px_nodes') && Schema::hasColumn('px_nodes', 'auto_evade')) {
            Schema::table('px_nodes', function (Blueprint $t) { $t->dropColumn(['abuse_guard', 'abuse_minutes', 'abuse_clear', 'auto_tune', 'auto_evade', 'evade_ports']); });
        }
        if (Schema::hasTable('pt_accounts') && Schema::hasColumn('pt_accounts', 'risk')) {
            Schema::table('pt_accounts', function (Blueprint $t) { $t->dropIndex(['risk']); $t->dropColumn(['risk', 'risk_why']); });
        }
    }
};
