<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Giỏ hàng lưu theo tài khoản (như Shopee): logout / đổi thiết bị vẫn còn.
        if (!Schema::hasTable('pt_cart')) {
            Schema::create('pt_cart', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('account_id');
                $table->integer('product_id');
                $table->integer('qty')->default(1);
                $table->string('note', 500)->nullable();
                $table->dateTime('created_at');
                $table->dateTime('updated_at');
                $table->unique(['account_id', 'product_id'], 'idx_ptcart_acc_prod');
                $table->index(['account_id'], 'idx_ptcart_acc');
            });
        }
        // Nhóm các đơn mua từ cùng một lần thanh toán giỏ hàng để hiển thị chung.
        if (Schema::hasTable('pt_shop_orders') && !Schema::hasColumn('pt_shop_orders', 'cart_no')) {
            Schema::table('pt_shop_orders', function (Blueprint $table) {
                $table->string('cart_no', 24)->nullable()->index('idx_ptso_cart');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_cart');
        if (Schema::hasTable('pt_shop_orders') && Schema::hasColumn('pt_shop_orders', 'cart_no')) {
            Schema::table('pt_shop_orders', function (Blueprint $table) {
                $table->dropColumn('cart_no');
            });
        }
    }
};
