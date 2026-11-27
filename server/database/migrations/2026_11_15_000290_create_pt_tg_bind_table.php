<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_tg_bind')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_tg_bind', function (Blueprint $table) {
            $table->string('code', 24);
            $table->integer('account_id');
            $table->dateTime('expires_at');
            $table->primary('code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_tg_bind');
    }
};
