<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_shop_cats')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_shop_cats', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 60);
            $table->string('icon', 16)->nullable();
            $table->integer('sort')->default(0);
            $table->integer('show_cat')->default(1);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_shop_cats');
    }
};
