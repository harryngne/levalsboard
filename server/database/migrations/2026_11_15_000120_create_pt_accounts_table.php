<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_accounts')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 190);
            $table->string('pass_hash', 255)->nullable();
            $table->integer('px_user_id')->nullable();
            $table->integer('plan_id')->nullable();
            $table->bigInteger('balance')->default(0);
            $table->bigInteger('commission')->default(0);
            $table->integer('comm_rate')->nullable();
            $table->integer('invited_by')->nullable();
            $table->integer('auto_renew')->default(0);
            $table->integer('remind_expire')->default(1);
            $table->integer('remind_traffic')->default(1);
            $table->integer('notify_login')->default(1);
            $table->string('tg_id', 32)->nullable();
            $table->string('tg_name', 64)->nullable();
            $table->string('google_sub', 64)->nullable();
            $table->string('status', 12)->default('active');
            $table->string('ban_reason', 200)->nullable();
            $table->text('remind_state')->nullable();
            $table->string('last_period', 12)->nullable();
            $table->bigInteger('last_paid')->default(0);
            $table->dateTime('period_start')->nullable();
            $table->dateTime('last_login_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->string('email_canon', 190)->nullable();
            $table->string('reg_ip', 64)->nullable();
            $table->string('role', 12)->default('user');
            $table->text('payout')->nullable();
            $table->text('remarks')->nullable();
            $table->integer('discount')->nullable();
            $table->index(['email_canon'], 'idx_pta_canon');
            $table->index(['google_sub'], 'idx_pta_g');
            $table->index(['tg_id'], 'idx_pta_tg');
            $table->unique(['email'], 'idx_pta_email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_accounts');
    }
};
