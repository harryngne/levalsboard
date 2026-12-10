<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Levals Terminal: danh sách host SSH lưu sẵn cho terminal độc lập (mật khẩu/private key mã hoá bằng APP_KEY).
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_ssh_hosts')) return;
        Schema::create('px_ssh_hosts', function (Blueprint $t) {
            $t->id();
            $t->string('name', 80);
            $t->string('host', 255);
            $t->integer('port')->default(22);
            $t->string('user', 64)->default('root');
            $t->string('auth', 16)->default('password'); // password | key
            $t->text('pass')->nullable();  // encrypt()
            $t->text('key')->nullable();   // encrypt()
            $t->integer('sort')->default(0);
            $t->string('created_at', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_ssh_hosts');
    }
};
