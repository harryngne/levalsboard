<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bổ sung trường của bảng v2_user (Xboard) còn thiếu:
 *  - pt_accounts.pass_algo / pass_salt: mật khẩu kiểu cũ khi chuyển khách từ Xboard / V2Board (md5, sha256, md5salt, sha256salt) —
 *    đăng nhập đúng một lần thì tự đổi sang bcrypt và xoá hai trường này
 *  - pt_accounts.comm_type: kiểu hoa hồng riêng (0 = theo cài đặt chung, 1 = mọi đơn, 2 = chỉ đơn đầu) — như commission_type
 *  - px_users.reset_count: số lần đã đặt lại lưu lượng — như reset_count
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pt_accounts', function (Blueprint $table) {
            if (!Schema::hasColumn('pt_accounts', 'pass_algo')) $table->string('pass_algo', 12)->nullable();
            if (!Schema::hasColumn('pt_accounts', 'pass_salt')) $table->string('pass_salt', 64)->nullable();
            if (!Schema::hasColumn('pt_accounts', 'comm_type')) $table->integer('comm_type')->default(0);
        });
        Schema::table('px_users', function (Blueprint $table) {
            if (!Schema::hasColumn('px_users', 'reset_count')) $table->integer('reset_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('pt_accounts', fn (Blueprint $t) => $t->dropColumn(['pass_algo', 'pass_salt', 'comm_type']));
        Schema::table('px_users', fn (Blueprint $t) => $t->dropColumn('reset_count'));
    }
};
