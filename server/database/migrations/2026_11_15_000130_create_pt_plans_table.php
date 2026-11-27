<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_plans')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('pt_plans', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 80);
            $table->text('content')->nullable();
            $table->integer('group_id')->nullable();
            $table->double('transfer_gb')->default(0);
            $table->integer('speed_limit')->default(0);
            $table->integer('device_limit')->default(0);
            $table->string('reset_method', 12)->default('purchase');
            $table->integer('capacity')->default(0);
            $table->bigInteger('price_month')->nullable();
            $table->bigInteger('price_quarter')->nullable();
            $table->bigInteger('price_half_year')->nullable();
            $table->bigInteger('price_year')->nullable();
            $table->bigInteger('price_two_year')->nullable();
            $table->bigInteger('price_three_year')->nullable();
            $table->bigInteger('price_onetime')->nullable();
            $table->bigInteger('price_reset')->nullable();
            $table->integer('show_plan')->default(1);
            $table->integer('renew')->default(1);
            $table->integer('sort')->default(0);
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->double('addon_gb')->default(0);
            $table->bigInteger('price_addon')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_plans');
    }
};
