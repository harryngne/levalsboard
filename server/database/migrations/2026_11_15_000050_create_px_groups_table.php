<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_groups')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_groups', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 60);
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_groups');
    }
};
