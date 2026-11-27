<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phiên ở cổng khách (dash) mở từ trang giới thiệu (levals.org) nhớ phiên gốc → đăng xuất một bên thì huỷ cả hai */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('pt_sessions', 'link_id')) Schema::table('pt_sessions', function (Blueprint $table) {
            $table->integer('link_id')->nullable();
            $table->index(['link_id'], 'idx_pts_link');
        });
    }

    public function down(): void
    {
        Schema::table('pt_sessions', function (Blueprint $t) { $t->dropIndex('idx_pts_link'); $t->dropColumn('link_id'); });
    }
};
