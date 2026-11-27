<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.2.0 · Điểm danh hằng ngày: mỗi tài khoản một dòng / ngày (giờ Việt Nam), chuỗi ngày liên tiếp và phần thưởng đã nhận */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_checkins')) return;
        Schema::create('pt_checkins', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('account_id');
            $table->string('day', 10);
            $table->integer('streak')->default(1);
            $table->bigInteger('reward_bytes')->default(0);
            $table->string('tier', 32)->nullable();
            $table->dateTime('created_at');
            $table->unique(['account_id', 'day'], 'idx_ptck_acc_day');
            $table->index(['day'], 'idx_ptck_day');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_checkins');
    }
};
