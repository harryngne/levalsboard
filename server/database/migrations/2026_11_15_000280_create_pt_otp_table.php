<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_otp')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_otp', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 190);
            $table->string('purpose', 12);
            $table->string('code_hash', 64);
            $table->integer('tries')->default(0);
            $table->dateTime('expires_at');
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_otp');
    }
};
