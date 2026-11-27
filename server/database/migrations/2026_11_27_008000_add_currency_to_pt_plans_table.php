<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Thêm cột đơn vị tiền tệ riêng (currency, NULL = theo hệ thống pt_currency)
 * và bảng giá cố định theo từng tiền tệ (prices_fx JSON) cho bảng gói cước pt_plans.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pt_plans')) {
            Schema::table('pt_plans', function (Blueprint $table) {
                if (!Schema::hasColumn('pt_plans', 'currency')) {
                    $table->string('currency', 8)->nullable()->default(null)->after('sort');
                }
                if (!Schema::hasColumn('pt_plans', 'prices_fx')) {
                    $table->text('prices_fx')->nullable()->default(null)->after('price_addon');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pt_plans')) {
            Schema::table('pt_plans', function (Blueprint $table) {
                if (Schema::hasColumn('pt_plans', 'prices_fx')) {
                    $table->dropColumn('prices_fx');
                }
                if (Schema::hasColumn('pt_plans', 'currency')) {
                    $table->dropColumn('currency');
                }
            });
        }
    }
};
