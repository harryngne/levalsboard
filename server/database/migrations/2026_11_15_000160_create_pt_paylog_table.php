<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_paylog')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_paylog', function (Blueprint $table) {
            $table->increments('id');
            $table->string('gw', 12);
            $table->string('ext_id', 160);
            $table->string('code', 16)->nullable();
            $table->bigInteger('amount')->default(0);
            $table->string('content', 300)->nullable();
            $table->integer('topup_id')->nullable();
            $table->dateTime('created_at');
            $table->unique(['gw', 'ext_id'], 'idx_ptp_ext');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_paylog');
    }
};
