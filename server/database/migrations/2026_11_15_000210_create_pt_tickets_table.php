<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_tickets')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_tickets', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('account_id');
            $table->string('subject', 120);
            $table->integer('level')->default(0);
            $table->string('status', 10)->default('open');
            $table->string('last_from', 8)->default('user');
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_tickets');
    }
};
