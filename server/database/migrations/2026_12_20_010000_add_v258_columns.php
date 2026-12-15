<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 2.58: node khách tự chọn ưu tiên, chia GB / thiết bị cho thành viên gia đình */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('px_users') && !Schema::hasColumn('px_users', 'pref_nodes')) {
            Schema::table('px_users', function (Blueprint $t) {
                $t->string('pref_nodes', 40)->nullable();
                $t->integer('fam_gb')->default(0);
                $t->integer('fam_devices')->default(0);
            });
        }
    }
    public function down(): void {}
};
