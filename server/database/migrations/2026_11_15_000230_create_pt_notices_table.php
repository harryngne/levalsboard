<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_notices')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_notices', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->integer('pinned')->default(0);
            $table->integer('popup')->default(0);
            $table->integer('show_notice')->default(1);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_notices');
    }
};
