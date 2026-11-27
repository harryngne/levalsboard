<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_products')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_products', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('cat_id')->nullable();
            $table->string('name', 120);
            $table->string('summary', 200)->nullable();
            $table->text('body')->nullable();
            $table->string('image', 300)->nullable();
            $table->bigInteger('price')->default(0);
            $table->bigInteger('price_old')->nullable();
            $table->string('delivery', 8)->default('stock');
            $table->integer('min_qty')->default(1);
            $table->integer('max_qty')->default(10);
            $table->integer('sold')->default(0);
            $table->string('badge', 20)->nullable();
            $table->integer('need_note')->default(0);
            $table->string('note_label', 80)->nullable();
            $table->integer('show_product')->default(1);
            $table->integer('sort')->default(0);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->index(['cat_id'], 'idx_ptp_cat');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_products');
    }
};
