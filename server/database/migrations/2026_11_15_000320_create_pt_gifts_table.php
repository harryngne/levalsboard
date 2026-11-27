<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_gifts')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_gifts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 40);
            $table->string('kind', 10);
            $table->bigInteger('value')->default(0);
            $table->integer('plan_id')->nullable();
            $table->string('period', 12)->nullable();
            $table->integer('max_uses')->default(1);
            $table->integer('uses')->default(0);
            $table->dateTime('expires_at')->nullable();
            $table->string('note', 120)->nullable();
            $table->string('batch', 24)->nullable();
            $table->dateTime('created_at');
            $table->unique(['code'], 'idx_ptg_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_gifts');
    }
};
