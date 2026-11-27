<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_coupons')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_coupons', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40);
            $table->string('name', 80)->nullable();
            $table->integer('percent')->default(0);
            $table->bigInteger('amount')->default(0);
            $table->integer('max_uses')->default(0);
            $table->integer('per_user')->default(0);
            $table->string('plan_ids', 200)->nullable();
            $table->string('periods', 200)->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->integer('uses')->default(0);
            $table->integer('show_coupon')->default(1);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->unique(['code'], 'idx_ptc_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_coupons');
    }
};
