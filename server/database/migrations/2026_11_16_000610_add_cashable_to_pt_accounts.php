<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 2.8.0 · Rút ví về ngân hàng + chuyển tiền giữa tài khoản
 * - pt_accounts.cashable: phần số dư rút được (chỉ tiền nạp qua ngân hàng: VietQR / payOS / duyệt tay), luôn ≤ balance
 * - pt_withdrawals.source: 'commission' (rút hoa hồng) | 'wallet' (rút ví); fee: phí rút ví đã trừ
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('pt_accounts', 'cashable')) Schema::table('pt_accounts', fn(Blueprint $t) => $t->bigInteger('cashable')->default(0));
        if (!Schema::hasColumn('pt_withdrawals', 'source')) Schema::table('pt_withdrawals', fn(Blueprint $t) => $t->string('source', 16)->default('commission'));
        if (!Schema::hasColumn('pt_withdrawals', 'fee')) Schema::table('pt_withdrawals', fn(Blueprint $t) => $t->bigInteger('fee')->default(0));
    }

    public function down(): void
    {
        if (Schema::hasColumn('pt_accounts', 'cashable')) Schema::table('pt_accounts', fn(Blueprint $t) => $t->dropColumn('cashable'));
        if (Schema::hasColumn('pt_withdrawals', 'source')) Schema::table('pt_withdrawals', fn(Blueprint $t) => $t->dropColumn('source'));
        if (Schema::hasColumn('pt_withdrawals', 'fee')) Schema::table('pt_withdrawals', fn(Blueprint $t) => $t->dropColumn('fee'));
    }
};
