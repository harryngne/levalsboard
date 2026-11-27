<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('admin_log')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('admin_log', function (Blueprint $table) {
            $table->increments('id');
            $table->string('user', 16);
            $table->string('action', 40);
            $table->string('detail', 300)->nullable();
            $table->string('ip', 64)->nullable();
            $table->dateTime('at');
            $table->string('actor', 120)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_log');
    }
};
