<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.60: đại lý — chiết khấu riêng của đại lý, ghi chú của đại lý cho khách */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('pt_accounts') && !Schema::hasColumn('pt_accounts', 'agent_disc')) {
            Schema::table('pt_accounts', function (Blueprint $t) {
                $t->integer('agent_disc')->nullable();
                $t->string('agent_note', 200)->nullable();
            });
        }
    }
    public function down(): void {}
};
