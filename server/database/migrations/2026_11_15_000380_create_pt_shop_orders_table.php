<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_shop_orders')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_shop_orders', function (Blueprint $table) {
            $table->increments('id');
            $table->string('trade_no', 24);
            $table->integer('account_id');
            $table->integer('product_id')->nullable();
            $table->string('product_name', 120);
            $table->integer('qty')->default(1);
            $table->bigInteger('price');
            $table->bigInteger('total');
            $table->string('status', 10)->default('pending');
            $table->text('delivered')->nullable();
            $table->string('note', 500)->nullable();
            $table->string('admin_note', 500)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('done_at')->nullable();
            $table->unique(['trade_no'], 'idx_ptso_no');
            $table->index(['account_id'], 'idx_ptso_acc');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_shop_orders');
    }
};
