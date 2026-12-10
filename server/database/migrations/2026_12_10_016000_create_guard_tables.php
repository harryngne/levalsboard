<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 2.39: Levals AdminGuard™ — API token cho quản trị, duyệt thao tác nguy hiểm.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pt_api_tokens')) {
            Schema::create('pt_api_tokens', function (Blueprint $t) {
                $t->increments('id');
                $t->integer('account_id');
                $t->string('name', 80);
                $t->string('prefix', 16);
                $t->string('token_hash', 64);
                $t->text('perms')->nullable();      // JSON; NULL = như quyền của tài khoản
                $t->text('ip_allow')->nullable();
                $t->integer('read_only')->default(0);
                $t->dateTime('expires_at')->nullable();
                $t->dateTime('last_used_at')->nullable();
                $t->string('last_ip', 64)->nullable();
                $t->integer('uses')->default(0);
                $t->dateTime('revoked_at')->nullable();
                $t->dateTime('created_at');
                $t->index(['prefix'], 'idx_ptat_prefix');
            });
        }
        if (!Schema::hasTable('pt_approvals')) {
            Schema::create('pt_approvals', function (Blueprint $t) {
                $t->increments('id');
                $t->string('action', 60);
                $t->string('akey', 80);
                $t->string('summary', 300);
                $t->mediumText('payload');
                $t->integer('requester_id');
                $t->string('requester', 190);
                $t->string('ip', 64)->nullable();
                $t->string('status', 12)->default('pending');   // pending | approved | rejected | failed | expired
                $t->text('result')->nullable();
                $t->string('decided_by', 190)->nullable();
                $t->dateTime('decided_at')->nullable();
                $t->dateTime('created_at');
                $t->index(['status'], 'idx_ptap_status');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_api_tokens');
        Schema::dropIfExists('pt_approvals');
    }
};
