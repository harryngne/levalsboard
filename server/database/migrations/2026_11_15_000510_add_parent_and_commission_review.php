<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Như v2_user.parent_id + commission_auto_check của Xboard:
 *  - pt_accounts.parent_id: tài khoản chính (gia đình / đại lý) — tài khoản chính xem được và chuyển số dư cho tài khoản con
 *  - pt_accounts.comm_check: duyệt hoa hồng của người này (0 = theo cài đặt chung pt_comm_manual, 1 = tự động, 2 = admin duyệt tay)
 *  - pt_comm_log.reviewed_by / reviewed_at / note: ai duyệt hoặc từ chối, lúc nào, lý do
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pt_accounts', function (Blueprint $table) {
            if (!Schema::hasColumn('pt_accounts', 'parent_id')) { $table->integer('parent_id')->nullable(); $table->index(['parent_id'], 'idx_pta_parent'); }
            if (!Schema::hasColumn('pt_accounts', 'comm_check')) $table->integer('comm_check')->default(0);
        });
        Schema::table('pt_comm_log', function (Blueprint $table) {
            if (!Schema::hasColumn('pt_comm_log', 'reviewed_by')) $table->string('reviewed_by', 120)->nullable();
            if (!Schema::hasColumn('pt_comm_log', 'reviewed_at')) $table->dateTime('reviewed_at')->nullable();
            if (!Schema::hasColumn('pt_comm_log', 'note')) $table->string('note', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pt_accounts', function (Blueprint $t) { $t->dropIndex('idx_pta_parent'); $t->dropColumn(['parent_id', 'comm_check']); });
        Schema::table('pt_comm_log', fn (Blueprint $t) => $t->dropColumn(['reviewed_by', 'reviewed_at', 'note']));
    }
};
