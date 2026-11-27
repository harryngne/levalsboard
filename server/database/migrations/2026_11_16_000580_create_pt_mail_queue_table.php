<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.6.0 · Hàng đợi email tích hợp (portal_mail.php) + bật/tắt nhận thông báo qua Discord / Slack đã liên kết */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pt_mail_queue')) {
            Schema::create('pt_mail_queue', function (Blueprint $table) {
                $table->increments('id');
                $table->string('to_email', 191);
                $table->string('subject', 255);
                $table->mediumText('body');
                $table->text('opt')->nullable();
                $table->tinyInteger('prio')->default(0);
                $table->string('status', 10)->default('pending');
                $table->integer('attempts')->default(0);
                $table->text('last_error')->nullable();
                $table->dateTime('next_at');
                $table->dateTime('locked_at')->nullable();
                $table->dateTime('sent_at')->nullable();
                $table->dateTime('created_at');
                $table->index(['status', 'next_at'], 'idx_ptmq_status_next');
            });
        }
        if (Schema::hasTable('pt_oauth') && !Schema::hasColumn('pt_oauth', 'notify')) {
            Schema::table('pt_oauth', fn(Blueprint $t) => $t->boolean('notify')->default(true));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_mail_queue');
        if (Schema::hasColumn('pt_oauth', 'notify')) Schema::table('pt_oauth', fn(Blueprint $t) => $t->dropColumn('notify'));
    }
};
