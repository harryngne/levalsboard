<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_alive')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_alive', function (Blueprint $table) {
            $table->integer('user_id');
            $table->integer('node_id');
            $table->text('ips');
            $table->dateTime('at');
            $table->primary(['user_id', 'node_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_alive');
    }
};
