<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_gift_uses')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_gift_uses', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('gift_id');
            $table->integer('account_id');
            $table->dateTime('created_at');
            $table->index(['gift_id', 'account_id'], 'idx_ptgu');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_gift_uses');
    }
};
