<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_sub_log')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_sub_log', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('ip', 64);
            $table->string('ua', 255);
            $table->string('app', 40)->nullable();
            $table->string('os', 40)->nullable();
            $table->integer('hits')->default(1);
            $table->dateTime('first_at');
            $table->dateTime('last_at');
            $table->index(['last_at'], 'idx_pxsl_last');
            $table->unique(['user_id', 'ip', 'ua'], 'idx_pxsl');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_sub_log');
    }
};
