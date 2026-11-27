<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.7.3 · Khoá rút hoa hồng từng khách (admin bật trong trang Khách hàng) */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('pt_accounts', 'withdraw_lock')) Schema::table('pt_accounts', fn(Blueprint $t) => $t->boolean('withdraw_lock')->default(false));
    }

    public function down(): void
    {
        if (Schema::hasColumn('pt_accounts', 'withdraw_lock')) Schema::table('pt_accounts', fn(Blueprint $t) => $t->dropColumn('withdraw_lock'));
    }
};
