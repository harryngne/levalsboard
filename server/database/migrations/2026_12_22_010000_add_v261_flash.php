<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.61: flash sale (đợt giảm giá theo khung giờ, giới hạn suất) */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('pt_flash')) {
            Schema::create('pt_flash', function (Blueprint $t) {
                $t->increments('id');
                $t->string('name', 80);
                $t->integer('percent');
                $t->text('plan_ids')->nullable();
                $t->text('periods')->nullable();
                $t->dateTime('starts_at');
                $t->dateTime('ends_at');
                $t->integer('quota')->default(0);
                $t->integer('sold')->default(0);
                $t->integer('per_user')->default(1);
                $t->boolean('new_only')->default(false);
                $t->boolean('enabled')->default(true);
                $t->dateTime('created_at')->nullable();
                $t->dateTime('updated_at')->nullable();
                $t->index(['enabled', 'ends_at']);
            });
        }
        if (!Schema::hasTable('pt_flash_uses')) {
            Schema::create('pt_flash_uses', function (Blueprint $t) {
                $t->increments('id');
                $t->integer('flash_id');
                $t->integer('account_id');
                $t->integer('order_id');
                $t->bigInteger('amount')->default(0);
                $t->dateTime('created_at')->nullable();
                $t->index(['flash_id', 'account_id']);
            });
        }
    }
    public function down(): void {}
};
