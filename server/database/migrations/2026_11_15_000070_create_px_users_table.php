<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_users')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_users', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 80);
            $table->string('uuid', 36);
            $table->string('token', 32);
            $table->integer('group_id')->nullable();
            $table->bigInteger('transfer_enable')->default(0);
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
            $table->dateTime('expired_at')->nullable();
            $table->integer('speed_limit')->default(0);
            $table->integer('device_limit')->default(0);
            $table->integer('reset_day')->default(0);
            $table->integer('enabled')->default(1);
            $table->string('note', 300)->nullable();
            $table->dateTime('last_online_at')->nullable();
            $table->dateTime('last_reset_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->bigInteger('addon')->default(0);
            $table->integer('reset_month')->default(0);
            $table->unique(['token'], 'idx_pxu_token');
            $table->unique(['uuid'], 'idx_pxu_uuid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_users');
    }
};
