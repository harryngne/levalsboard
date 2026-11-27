<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.4.0 · DDNS cho node: chế độ (0 tắt · 1 tự theo IP node · 2 danh sách IP tự nhập), IP node báo về, trạng thái lần đồng bộ */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('px_nodes', function (Blueprint $table) {
            if (!Schema::hasColumn('px_nodes', 'ddns')) $table->tinyInteger('ddns')->default(0);
            if (!Schema::hasColumn('px_nodes', 'ddns_ips')) $table->text('ddns_ips')->nullable();
            if (!Schema::hasColumn('px_nodes', 'ddns_state')) $table->text('ddns_state')->nullable();
            if (!Schema::hasColumn('px_nodes', 'ddns_due')) $table->tinyInteger('ddns_due')->default(0);
            if (!Schema::hasColumn('px_nodes', 'node_ip4')) $table->string('node_ip4', 64)->nullable();
            if (!Schema::hasColumn('px_nodes', 'node_ip6')) $table->string('node_ip6', 64)->nullable();
        });
    }

    public function down(): void {}
};
