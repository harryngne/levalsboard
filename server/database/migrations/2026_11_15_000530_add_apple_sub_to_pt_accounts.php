<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Đăng nhập bằng Apple: mã định danh người dùng Apple (claim "sub" của id_token) */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('pt_accounts', 'apple_sub')) Schema::table('pt_accounts', function (Blueprint $table) {
            $table->string('apple_sub', 64)->nullable();
            $table->index(['apple_sub'], 'idx_pta_apple');
        });
    }

    public function down(): void
    {
        Schema::table('pt_accounts', function (Blueprint $t) { $t->dropIndex('idx_pta_apple'); $t->dropColumn('apple_sub'); });
    }
};
