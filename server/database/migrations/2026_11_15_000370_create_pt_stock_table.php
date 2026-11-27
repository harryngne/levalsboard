<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_stock')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_stock', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('product_id');
            $table->text('content');
            $table->integer('order_id')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('sold_at')->nullable();
            $table->index(['product_id', 'order_id'], 'idx_pts_prod');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_stock');
    }
};
