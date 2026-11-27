<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.5.0 · Đăng nhập bằng tài khoản ngoài (OAuth): mỗi dòng = một tài khoản Facebook / X / LinkedIn / GitHub / GitLab / Bitbucket / Slack đã liên kết */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_oauth')) return;
        Schema::create('pt_oauth', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('account_id');
            $table->string('provider', 24);
            $table->string('uid', 191);
            $table->string('name', 191)->nullable();
            $table->string('email', 191)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('last_used_at')->nullable();
            $table->unique(['provider', 'uid'], 'idx_ptoa_prov_uid');
            $table->unique(['account_id', 'provider'], 'idx_ptoa_acc_prov');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_oauth');
    }
};
