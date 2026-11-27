<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_outbounds')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_outbounds', function (Blueprint $table) {
            $table->increments('id');
            $table->string('tag', 40);
            $table->string('remark', 80)->nullable();
            $table->string('protocol', 16);
            $table->text('settings');
            $table->string('proxy_tag', 40)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->unique(['tag'], 'idx_pxo_tag');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_outbounds');
    }
};
