<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_hooklog')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_hooklog', function (Blueprint $table) {
            $table->increments('id');
            $table->string('gw', 16);
            $table->string('ip', 64);
            $table->string('method', 8);
            $table->integer('status');
            $table->string('reason', 120);
            $table->dateTime('created_at');
            $table->index(['created_at'], 'idx_pthl_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_hooklog');
    }
};
