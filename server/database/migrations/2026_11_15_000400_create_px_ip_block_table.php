<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_ip_block')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_ip_block', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('ip', 64);
            $table->string('label', 80)->nullable();
            $table->string('by_who', 20)->default('user');
            $table->dateTime('created_at');
            $table->dateTime('expires_at')->nullable();
            $table->index(['user_id'], 'idx_pxib');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_ip_block');
    }
};
