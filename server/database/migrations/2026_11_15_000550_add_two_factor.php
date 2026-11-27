<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.3.0 · Xác minh 2 bước (mã 6 số TOTP, passkey, mã khôi phục) + lịch sử hoạt động node cho trang trạng thái */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pt_accounts', function (Blueprint $table) {
            if (!Schema::hasColumn('pt_accounts', 'totp_secret')) $table->text('totp_secret')->nullable();
            if (!Schema::hasColumn('pt_accounts', 'totp_on')) $table->tinyInteger('totp_on')->default(0);
            if (!Schema::hasColumn('pt_accounts', 'totp_last')) $table->bigInteger('totp_last')->default(0);
            if (!Schema::hasColumn('pt_accounts', 'recovery_codes')) $table->text('recovery_codes')->nullable();
            if (!Schema::hasColumn('pt_accounts', 'remind_checkin')) $table->tinyInteger('remind_checkin')->default(1);
        });
        if (!Schema::hasTable('pt_passkeys')) Schema::create('pt_passkeys', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('account_id');
            $table->string('cred_id', 512);
            $table->text('public_key');
            $table->bigInteger('sign_count')->default(0);
            $table->string('name', 64)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('last_used_at')->nullable();
            $table->index(['account_id'], 'idx_ptpk_acc');
            $table->unique(['cred_id'], 'idx_ptpk_cred');
        });
        if (!Schema::hasTable('px_uptime')) Schema::create('px_uptime', function (Blueprint $table) {
            $table->integer('node_id');
            $table->string('slot', 16);
            $table->integer('up')->default(0);
            $table->integer('total')->default(0);
            $table->primary(['node_id', 'slot']);
            $table->index(['slot'], 'idx_pxup_slot');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_passkeys');
        Schema::dropIfExists('px_uptime');
    }
};
