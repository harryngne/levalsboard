<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_reset_log')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_reset_log', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('kind', 16);
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
            $table->bigInteger('total')->default(0);
            $table->string('by_who', 120)->nullable();
            $table->dateTime('created_at');
            $table->index(['user_id'], 'idx_pxrl_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_reset_log');
    }
};
