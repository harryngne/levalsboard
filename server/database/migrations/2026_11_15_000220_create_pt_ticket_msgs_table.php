<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_ticket_msgs')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_ticket_msgs', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('ticket_id');
            $table->string('admin', 40)->nullable();
            $table->text('body');
            $table->dateTime('created_at');
            $table->index(['ticket_id'], 'idx_ptm_t');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_ticket_msgs');
    }
};
