<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_coupon_uses')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_coupon_uses', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('coupon_id');
            $table->integer('account_id');
            $table->integer('order_id');
            $table->bigInteger('amount');
            $table->dateTime('created_at');
            $table->index(['coupon_id', 'account_id'], 'idx_ptcu');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_coupon_uses');
    }
};
