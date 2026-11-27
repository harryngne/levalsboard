<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_sessions')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_sessions', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('account_id');
            $table->string('sid_hash', 64);
            $table->string('ua', 200)->nullable();
            $table->string('ip', 64)->nullable();
            $table->string('place', 120)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('last_seen');
            $table->dateTime('revoked_at')->nullable();
            $table->index(['sid_hash'], 'idx_pts_sid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_sessions');
    }
};
