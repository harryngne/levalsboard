<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_orders')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_orders', function (Blueprint $table) {
            $table->increments('id');
            $table->string('trade_no', 24);
            $table->integer('account_id');
            $table->integer('plan_id')->nullable();
            $table->string('plan_name', 80)->nullable();
            $table->string('period', 12);
            $table->string('kind', 10);
            $table->bigInteger('price');
            $table->bigInteger('credit')->default(0);
            $table->bigInteger('paid');
            $table->dateTime('created_at');
            $table->bigInteger('discount')->default(0);
            $table->string('coupon', 40)->nullable();
            $table->unique(['trade_no'], 'idx_pto_no');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_orders');
    }
};
