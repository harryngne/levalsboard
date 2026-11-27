<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_tpl_user')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_tpl_user', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('px_user_id');
            $table->string('app', 16);
            $table->mediumText('content');
            $table->string('note', 120)->nullable();
            $table->dateTime('updated_at');
            $table->unique(['px_user_id', 'app'], 'idx_pxtu');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_tpl_user');
    }
};
