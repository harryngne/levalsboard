<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_comm_log') && !Schema::hasColumn('pt_comm_log', 'order_kind')) {
            Schema::table('pt_comm_log', function (Blueprint $t) {
                $t->string('order_kind', 16)->default('plan');
            });
        }

        if (Schema::hasTable('px_nodes') && !Schema::hasColumn('px_nodes', 'node_token')) {
            Schema::table('px_nodes', function (Blueprint $t) {
                $t->string('node_token', 64)->nullable();
            });
        }

        if (Schema::hasTable('px_nodes') && Schema::hasColumn('px_nodes', 'node_token')) {
            $rows = DB::table('px_nodes')
                ->whereNull('node_token')
                ->orWhere('node_token', '')
                ->pluck('id');
            foreach ($rows as $id) {
                DB::table('px_nodes')
                    ->where('id', $id)
                    ->update(['node_token' => bin2hex(random_bytes(16))]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pt_comm_log') && Schema::hasColumn('pt_comm_log', 'order_kind')) {
            Schema::table('pt_comm_log', function (Blueprint $t) {
                $t->dropColumn('order_kind');
            });
        }
        if (Schema::hasTable('px_nodes') && Schema::hasColumn('px_nodes', 'node_token')) {
            Schema::table('px_nodes', function (Blueprint $t) {
                $t->dropColumn('node_token');
            });
        }
    }
};
