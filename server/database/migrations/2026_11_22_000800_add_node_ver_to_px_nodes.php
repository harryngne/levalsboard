<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.9.7 · Phiên bản node báo về (levals-node gửi kèm /status) để dashboard hiện + cảnh báo có bản mới */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('px_nodes', function (Blueprint $table) {
            if (!Schema::hasColumn('px_nodes', 'node_ver')) $table->string('node_ver', 32)->nullable();
        });
    }

    public function down(): void {}
};
