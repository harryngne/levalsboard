<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_clients')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_clients', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 60);
            $table->string('platforms', 80)->default('');
            $table->text('scheme')->nullable();
            $table->string('flag', 16)->nullable();
            $table->string('download', 300)->nullable();
            $table->integer('sort')->default(0);
            $table->integer('show_client')->default(1);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->string('icon', 300)->nullable();
        });
        (new \Database\Seeders\ClientAppSeeder)->run();   // cài mới: thêm sẵn ứng dụng gợi ý
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_clients');
    }
};
