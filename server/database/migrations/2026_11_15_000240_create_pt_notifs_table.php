<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_notifs')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_notifs', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('account_id');
            $table->string('kind', 12);
            $table->string('title', 160);
            $table->text('body')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('created_at');
            $table->index(['account_id'], 'idx_ptn_acc');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_notifs');
    }
};
