<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_routes')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_routes', function (Blueprint $table) {
            $table->increments('id');
            $table->string('remarks', 80);
            $table->text('match_list');
            $table->string('action', 16);
            $table->string('action_value', 255)->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_routes');
    }
};
