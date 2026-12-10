<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Levals WebSSH: thông tin đăng nhập SSH mỗi máy (mật khẩu/private key lưu mã hoá bằng APP_KEY).
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('px_machines')) return;
        Schema::table('px_machines', function (Blueprint $t) {
            if (!Schema::hasColumn('px_machines', 'ssh_host')) $t->string('ssh_host', 255)->nullable();
            if (!Schema::hasColumn('px_machines', 'ssh_port')) $t->integer('ssh_port')->default(22);
            if (!Schema::hasColumn('px_machines', 'ssh_user')) $t->string('ssh_user', 64)->nullable();
            if (!Schema::hasColumn('px_machines', 'ssh_auth')) $t->string('ssh_auth', 16)->default('password'); // password | key
            if (!Schema::hasColumn('px_machines', 'ssh_pass')) $t->text('ssh_pass')->nullable();   // encrypt()
            if (!Schema::hasColumn('px_machines', 'ssh_key')) $t->text('ssh_key')->nullable();     // encrypt()
            if (!Schema::hasColumn('px_machines', 'ssh_enabled')) $t->boolean('ssh_enabled')->default(false);
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('px_machines')) return;
        Schema::table('px_machines', function (Blueprint $t) {
            foreach (['ssh_host', 'ssh_port', 'ssh_user', 'ssh_auth', 'ssh_pass', 'ssh_key', 'ssh_enabled'] as $c) {
                if (Schema::hasColumn('px_machines', $c)) $t->dropColumn($c);
            }
        });
    }
};
