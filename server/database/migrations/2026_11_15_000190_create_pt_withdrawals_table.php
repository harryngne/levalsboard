<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_withdrawals')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_withdrawals', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('account_id');
            $table->bigInteger('amount');
            $table->string('method', 40);
            $table->string('info', 300);
            $table->string('status', 10)->default('pending');
            $table->string('note', 300)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('done_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_withdrawals');
    }
};
