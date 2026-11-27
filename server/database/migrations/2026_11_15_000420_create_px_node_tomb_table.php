<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_node_tomb')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_node_tomb', function (Blueprint $table) {
            $table->unsignedInteger('id');
            $table->string('name', 80);
            $table->string('type', 16);
            $table->text('config');
            $table->dateTime('deleted_at');
            $table->dateTime('last_seen_at')->nullable();
            $table->primary('id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_node_tomb');
    }
};
