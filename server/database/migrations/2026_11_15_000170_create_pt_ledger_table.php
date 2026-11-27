<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_ledger')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_ledger', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('account_id');
            $table->bigInteger('delta');
            $table->bigInteger('balance');
            $table->string('kind', 12);
            $table->string('note', 200)->nullable();
            $table->dateTime('created_at');
            $table->index(['account_id'], 'idx_ptl_acc');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_ledger');
    }
};
