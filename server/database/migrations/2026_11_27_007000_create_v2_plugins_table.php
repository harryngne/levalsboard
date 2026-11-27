<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tạo bảng v2_plugins lưu trạng thái cài đặt, phiên bản và cấu hình JSON của hệ thống plugin (tương thích Xboard).
 */
return new class extends Migration
{
    /**
     * Thực thi tạo bảng v2_plugins nếu chưa tồn tại.
     */
    public function up(): void
    {
        if (!Schema::hasTable('v2_plugins')) {
            Schema::create('v2_plugins', function (Blueprint $table) {
                $table->increments('id');
                $table->string('code', 64)->unique();
                $table->string('name', 128);
                $table->string('version', 32)->default('1.0.0');
                $table->string('type', 32)->default('feature')->index();
                $table->text('description')->nullable();
                $table->string('author', 128)->nullable();
                $table->string('url', 255)->nullable();
                $table->text('requires')->nullable();
                $table->longText('config')->nullable();
                $table->boolean('is_enabled')->default(false)->index();
                $table->timestamp('installed_at')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }
    }

    /**
     * Hoàn tác migration (xoá bảng v2_plugins).
     */
    public function down(): void
    {
        Schema::dropIfExists('v2_plugins');
    }
};
