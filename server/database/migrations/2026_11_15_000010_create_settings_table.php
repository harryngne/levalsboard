<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('settings')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('settings', function (Blueprint $table) {
            $table->string('k', 32);
            $table->text('v')->nullable();
            $table->primary('k');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
