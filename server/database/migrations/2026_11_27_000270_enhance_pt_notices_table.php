<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pt_notices')) {
            return;
        }
        Schema::table('pt_notices', function (Blueprint $table) {
            if (!Schema::hasColumn('pt_notices', 'img_url')) {
                $table->string('img_url', 500)->nullable()->after('body');
            }
            if (!Schema::hasColumn('pt_notices', 'top_bar')) {
                $table->integer('top_bar')->default(0)->after('popup');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('pt_notices')) {
            return;
        }
        Schema::table('pt_notices', function (Blueprint $table) {
            if (Schema::hasColumn('pt_notices', 'img_url')) {
                $table->dropColumn('img_url');
            }
            if (Schema::hasColumn('pt_notices', 'top_bar')) {
                $table->dropColumn('top_bar');
            }
        });
    }
};
