<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 2.38: Levals OpsCenter™ — số liệu node theo phút, sự cố node, chế độ bảo trì, Automation Engine, AI Agent (hành động chờ xác nhận).
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('px_node_metrics')) {
            Schema::create('px_node_metrics', function (Blueprint $t) {
                $t->integer('node_id');
                $t->string('at', 16);              // Y-m-d H:i (UTC)
                $t->float('cpu')->default(0);
                $t->float('mem')->default(0);      // %
                $t->float('disk')->default(0);     // %
                $t->bigInteger('up')->default(0);  // byte/giây
                $t->bigInteger('down')->default(0);
                $t->integer('conns')->default(0);
                $t->integer('users')->default(0);
                $t->primary(['node_id', 'at']);
                $t->index(['at'], 'idx_pxnm_at');
            });
        }
        if (!Schema::hasTable('px_node_events')) {
            Schema::create('px_node_events', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->integer('node_id');
                $t->string('kind', 24);            // offline | online | nopush | cpu | mem | disk | maintenance | health | sync | auto
                $t->string('level', 8)->default('info');   // info | warn | error
                $t->string('message', 300);
                $t->dateTime('created_at');
                $t->index(['node_id', 'created_at'], 'idx_pxne_node');
                $t->index(['created_at'], 'idx_pxne_at');
            });
        }
        if (Schema::hasTable('px_nodes') && !Schema::hasColumn('px_nodes', 'maintenance')) {
            Schema::table('px_nodes', function (Blueprint $t) {
                $t->integer('maintenance')->default(0);
                $t->string('maint_note', 200)->nullable();
                $t->dateTime('maint_until')->nullable();
            });
        }
        if (!Schema::hasTable('px_auto_rules')) {
            Schema::create('px_auto_rules', function (Blueprint $t) {
                $t->increments('id');
                $t->string('name', 80);
                $t->string('trig', 24);         // node_offline | node_cpu | node_mem | node_disk | user_traffic | user_expired | audit_hits | login_fail
                $t->text('params')->nullable();    // JSON: ngưỡng, phút, node…
                $t->string('action', 24);          // notify | node_maintenance | user_suspend | user_resume_none
                $t->text('action_params')->nullable();
                $t->integer('enabled')->default(1);
                $t->integer('cooldown_min')->default(60);
                $t->integer('fires')->default(0);
                $t->dateTime('last_fired_at')->nullable();
                $t->dateTime('created_at');
            });
        }
        if (!Schema::hasTable('px_auto_log')) {
            Schema::create('px_auto_log', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->integer('rule_id');
                $t->string('target', 120);
                $t->string('message', 300);
                $t->dateTime('created_at');
                $t->index(['created_at'], 'idx_pxau_at');
            });
        }
        if (!Schema::hasTable('pt_ai_actions')) {
            Schema::create('pt_ai_actions', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->integer('account_id');
                $t->string('agent', 16);
                $t->string('question', 500);
                $t->text('answer')->nullable();
                $t->text('actions')->nullable();   // JSON các hành động AI đề xuất
                $t->text('results')->nullable();   // JSON kết quả đã chạy
                $t->dateTime('created_at');
                $t->index(['created_at'], 'idx_ptaa_at');
            });
        }
    }

    public function down(): void
    {
        foreach (['px_node_metrics', 'px_node_events', 'px_auto_rules', 'px_auto_log', 'pt_ai_actions'] as $t) Schema::dropIfExists($t);
        if (Schema::hasTable('px_nodes') && Schema::hasColumn('px_nodes', 'maintenance')) {
            Schema::table('px_nodes', fn (Blueprint $t) => $t->dropColumn(['maintenance', 'maint_note', 'maint_until']));
        }
    }
};
