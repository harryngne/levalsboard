<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_stat')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_stat', function (Blueprint $table) {
            $table->date('day');
            $table->integer('node_id');
            $table->integer('user_id');
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
            $table->primary(['day', 'node_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_stat');
    }
};
