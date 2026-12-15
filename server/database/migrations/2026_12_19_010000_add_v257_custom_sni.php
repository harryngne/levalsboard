<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.57: SNI / Host riêng của khách (cổng khách tự đặt, link đăng ký tự điền) */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('px_users') && !Schema::hasColumn('px_users', 'custom_sni')) {
            Schema::table('px_users', function (Blueprint $t) {
                $t->string('custom_sni', 253)->nullable();
                $t->string('custom_sni_mode', 10)->default('add');
                $t->string('custom_sni_part', 8)->default('both');
            });
        }
    }
    public function down(): void {}
};
