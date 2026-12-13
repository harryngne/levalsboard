<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.52: nhường chỗ thiết bị theo node, thống kê ứng dụng theo ngày, gói gia đình, hoá đơn, nhật ký bảo mật của khách */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('px_nodes') && !Schema::hasColumn('px_nodes', 'device_swap')) {
            Schema::table('px_nodes', function (Blueprint $t) { $t->integer('device_swap')->default(0); });
        }
        if (!Schema::hasTable('px_app_daily')) {
            Schema::create('px_app_daily', function (Blueprint $t) {
                $t->id();
                $t->integer('node_id');
                $t->string('day', 10);
                $t->string('cat', 16);
                $t->unsignedBigInteger('bytes')->default(0);
                $t->unsignedBigInteger('conns')->default(0);
                $t->unique(['node_id', 'day', 'cat'], 'uq_pxapp');
                $t->index(['day'], 'idx_pxapp_day');
            });
        }
        if (Schema::hasTable('pt_plans') && !Schema::hasColumn('pt_plans', 'family_max')) {
            Schema::table('pt_plans', function (Blueprint $t) { $t->integer('family_max')->default(0); });
        }
        if (Schema::hasTable('px_users') && !Schema::hasColumn('px_users', 'family_of')) {
            Schema::table('px_users', function (Blueprint $t) { $t->integer('family_of')->nullable()->index(); });
        }
        if (!Schema::hasTable('pt_family_invites')) {
            Schema::create('pt_family_invites', function (Blueprint $t) {
                $t->id();
                $t->string('token', 32)->unique();
                $t->integer('owner_id')->index();
                $t->integer('used_by')->nullable();
                $t->dateTime('expires_at');
                $t->dateTime('created_at')->nullable();
            });
        }
        if (Schema::hasTable('pt_accounts') && !Schema::hasColumn('pt_accounts', 'billing')) {
            Schema::table('pt_accounts', function (Blueprint $t) { $t->text('billing')->nullable(); });
        }
        if (!Schema::hasTable('pt_sec_events')) {
            Schema::create('pt_sec_events', function (Blueprint $t) {
                $t->id();
                $t->integer('account_id')->index();
                $t->string('kind', 24);
                $t->string('detail', 200)->nullable();
                $t->string('ip', 64)->nullable();
                $t->string('ua', 200)->nullable();
                $t->dateTime('created_at')->index();
            });
        }
    }

    public function down(): void
    {
        foreach (['px_app_daily', 'pt_family_invites', 'pt_sec_events'] as $tb) Schema::dropIfExists($tb);
        foreach ([['px_nodes', 'device_swap'], ['pt_plans', 'family_max'], ['px_users', 'family_of'], ['pt_accounts', 'billing']] as [$tb, $c]) {
            if (Schema::hasTable($tb) && Schema::hasColumn($tb, $c)) Schema::table($tb, function (Blueprint $t) use ($c) { $t->dropColumn($c); });
        }
    }
};
