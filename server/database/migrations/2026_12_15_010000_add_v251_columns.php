<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.51: mở khoá dự phòng + giờ cao điểm theo node, thưởng giới thiệu bạn bè, AI soạn sẵn trả lời ticket */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('px_nodes') && !Schema::hasColumn('px_nodes', 'unlock_fo_outs')) {
            Schema::table('px_nodes', function (Blueprint $t) {
                $t->text('unlock_fo_outs')->nullable();
                $t->string('peak_hours', 120)->nullable();   // giờ UTC "19:00-23:00,…"
                $t->integer('peak_heavy_mbps')->default(0);
                $t->integer('peak_cap_mbps')->default(0);
            });
        }
        if (Schema::hasTable('pt_tickets') && !Schema::hasColumn('pt_tickets', 'ai_draft')) {
            Schema::table('pt_tickets', function (Blueprint $t) {
                $t->text('ai_draft')->nullable();
                $t->dateTime('ai_draft_at')->nullable();
            });
        }
        if (!Schema::hasTable('pt_ref_rewards')) {
            Schema::create('pt_ref_rewards', function (Blueprint $t) {
                $t->id();
                $t->integer('account_id')->index();      // người nhận thưởng
                $t->integer('from_id')->index();         // người được giới thiệu
                $t->string('role', 10);                  // inviter | invitee
                $t->integer('order_id')->nullable();
                $t->integer('days')->default(0);
                $t->decimal('gb', 10, 2)->default(0);
                $t->integer('applied')->default(0);
                $t->dateTime('applied_at')->nullable();
                $t->dateTime('created_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('pt_ref_rewards');
        foreach ([['px_nodes', ['unlock_fo_outs', 'peak_hours', 'peak_heavy_mbps', 'peak_cap_mbps']], ['pt_tickets', ['ai_draft', 'ai_draft_at']]] as [$tb, $cols]) {
            if (Schema::hasTable($tb) && Schema::hasColumn($tb, $cols[0])) Schema::table($tb, function (Blueprint $t) use ($cols) { $t->dropColumn($cols); });
        }
    }
};
