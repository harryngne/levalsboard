<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_comm_log')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_comm_log', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('account_id');
            $table->integer('from_id');
            $table->integer('order_id');
            $table->bigInteger('amount');
            $table->dateTime('created_at');
            $table->string('status', 10)->default('done');
            $table->dateTime('available_at')->nullable();
            $table->integer('level')->default(1);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_comm_log');
    }
};
