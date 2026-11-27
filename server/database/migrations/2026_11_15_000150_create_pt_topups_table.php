<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_topups')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_topups', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 16);
            $table->integer('account_id');
            $table->bigInteger('amount');
            $table->bigInteger('paid')->default(0);
            $table->string('method', 10);
            $table->string('status', 10);
            $table->string('ext_id', 160)->nullable();
            $table->text('pay_url')->nullable();
            $table->text('then_buy')->nullable();
            $table->string('note', 300)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('paid_at')->nullable();
            $table->bigInteger('fee')->default(0);
            $table->dateTime('reported_at')->nullable();
            $table->string('report_note', 300)->nullable();
            $table->unique(['code'], 'idx_ptt_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_topups');
    }
};
