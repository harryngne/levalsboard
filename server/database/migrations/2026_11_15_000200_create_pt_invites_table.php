<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_invites')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_invites', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 24);
            $table->integer('account_id')->nullable();
            $table->integer('uses')->default(0);
            $table->integer('max_uses')->default(0);
            $table->dateTime('expires_at')->nullable();
            $table->string('note', 120)->nullable();
            $table->dateTime('created_at');
            $table->integer('pv')->default(0);
            $table->unique(['code'], 'idx_pti_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_invites');
    }
};
