<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 2.37: Levals AuditGuard™ (luật kiểm duyệt + nhật ký vi phạm), lịch sử đăng nhập, phân quyền chi tiết cho quản trị viên phụ.
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('px_audit_rules')) {
            Schema::create('px_audit_rules', function (Blueprint $t) {
                $t->increments('id');
                $t->string('name', 80);
                $t->string('kind', 12)->default('domain');   // domain | keyword | regex
                $t->string('pattern', 500);
                $t->string('action', 8)->default('block');   // block | log
                $t->text('node_ids')->nullable();            // JSON; rỗng = mọi node
                $t->integer('enabled')->default(1);
                $t->integer('hits')->default(0);
                $t->dateTime('created_at');
            });
        }
        if (!Schema::hasTable('px_audit_logs')) {
            Schema::create('px_audit_logs', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->integer('user_id');
                $t->integer('node_id');
                $t->integer('rule_id');
                $t->string('target', 255);
                $t->string('ip', 64)->nullable();
                $t->integer('blocked')->default(1);
                $t->dateTime('created_at');
                $t->index(['user_id', 'created_at'], 'idx_pxal_user');
                $t->index(['created_at'], 'idx_pxal_at');
            });
        }
        if (!Schema::hasTable('pt_login_log')) {
            Schema::create('pt_login_log', function (Blueprint $t) {
                $t->bigIncrements('id');
                $t->integer('account_id')->nullable();
                $t->string('email', 190)->nullable();
                $t->string('ip', 64)->nullable();
                $t->string('country', 2)->nullable();
                $t->string('place', 120)->nullable();
                $t->string('ua', 200)->nullable();
                $t->string('via', 40)->nullable();
                $t->integer('ok')->default(1);
                $t->integer('admin')->default(0);
                $t->integer('new_place')->default(0);
                $t->dateTime('created_at');
                $t->index(['account_id', 'created_at'], 'idx_ptll_acc');
                $t->index(['created_at'], 'idx_ptll_at');
            });
        }
        if (!Schema::hasTable('px_stat_hour')) {   // lưu lượng theo giờ (giữ 35 ngày) cho Báo cáo chuyên sâu
            Schema::create('px_stat_hour', function (Blueprint $t) {
                $t->string('hour', 13);   // Y-m-d H (UTC)
                $t->integer('node_id');
                $t->integer('user_id');
                $t->bigInteger('u')->default(0);
                $t->bigInteger('d')->default(0);
                $t->primary(['hour', 'node_id', 'user_id']);
                $t->index(['user_id', 'hour'], 'idx_pxsh_user');
            });
        }
        if (!Schema::hasTable('pt_suspensions')) {   // lịch sử tạm ngưng khách
            Schema::create('pt_suspensions', function (Blueprint $t) {
                $t->increments('id');
                $t->integer('account_id');
                $t->string('mode', 8)->default('service');   // service (chỉ ngưng proxy) | account (khoá cả đăng nhập)
                $t->string('reason', 200)->nullable();
                $t->string('note', 300)->nullable();          // ghi chú nội bộ, khách không thấy
                $t->dateTime('started_at');
                $t->dateTime('until_at')->nullable();            // NULL = đến khi mở lại tay
                $t->dateTime('ended_at')->nullable();
                $t->string('by_who', 190)->nullable();
                $t->string('ended_by', 190)->nullable();
                $t->integer('compensate')->default(0);
                $t->index(['account_id'], 'idx_ptsu_acc');
            });
        }
        if (Schema::hasTable('pt_accounts') && !Schema::hasColumn('pt_accounts', 'susp_since')) {
            Schema::table('pt_accounts', function (Blueprint $t) {
                $t->dateTime('susp_since')->nullable();     // khác NULL = đang tạm ngưng
                $t->dateTime('susp_until')->nullable();
                $t->string('susp_mode', 8)->nullable();
                $t->string('susp_reason', 200)->nullable();
                $t->integer('susp_id')->nullable();
                $t->integer('susp_comp')->default(0);
                $t->index(['susp_until'], 'idx_pta_susp');
            });
        }
        if (Schema::hasTable('pt_accounts') && !Schema::hasColumn('pt_accounts', 'admin_perms')) {
            Schema::table('pt_accounts', function (Blueprint $t) {
                $t->text('admin_perms')->nullable();   // JSON danh sách quyền; NULL = toàn quyền
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('px_audit_rules');
        Schema::dropIfExists('px_audit_logs');
        Schema::dropIfExists('pt_login_log');
        Schema::dropIfExists('px_stat_hour');
        Schema::dropIfExists('pt_suspensions');
        if (Schema::hasTable('pt_accounts') && Schema::hasColumn('pt_accounts', 'susp_since')) {
            Schema::table('pt_accounts', function (Blueprint $t) { $t->dropIndex('idx_pta_susp'); $t->dropColumn(['susp_since', 'susp_until', 'susp_mode', 'susp_reason', 'susp_id', 'susp_comp']); });
        }
        if (Schema::hasTable('pt_accounts') && Schema::hasColumn('pt_accounts', 'admin_perms')) {
            Schema::table('pt_accounts', fn (Blueprint $t) => $t->dropColumn('admin_perms'));
        }
    }
};
