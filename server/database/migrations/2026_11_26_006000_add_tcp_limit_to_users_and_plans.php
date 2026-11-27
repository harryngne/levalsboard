<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thêm cột giới hạn số kết nối TCP đồng thời (tcp_limit, 0 = không giới hạn)
 * cho người dùng proxy (px_users) và gói cước cổng khách (pt_plans).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_users') && !Schema::hasColumn('px_users', 'tcp_limit')) {
            Schema::table('px_users', function (Blueprint $table) {
                $table->integer('tcp_limit')->nullable()->default(0)->after('device_limit');
            });
        }

        if (Schema::hasTable('pt_plans') && !Schema::hasColumn('pt_plans', 'tcp_limit')) {
            Schema::table('pt_plans', function (Blueprint $table) {
                $table->integer('tcp_limit')->nullable()->default(0)->after('device_limit');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('px_users') && Schema::hasColumn('px_users', 'tcp_limit')) {
            Schema::table('px_users', function (Blueprint $table) {
                $table->dropColumn('tcp_limit');
            });
        }

        if (Schema::hasTable('pt_plans') && Schema::hasColumn('pt_plans', 'tcp_limit')) {
            Schema::table('pt_plans', function (Blueprint $table) {
                $table->dropColumn('tcp_limit');
            });
        }
    }
};
