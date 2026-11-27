<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('px_nodes')) return;   // CSDL cũ (tạo bởi bản trước) đã có bảng này
        Schema::create('px_nodes', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 80);
            $table->string('type', 16);
            $table->string('host', 255);
            $table->string('port', 16);
            $table->integer('server_port');
            $table->double('rate')->default(1);
            $table->text('tags')->nullable();
            $table->text('group_ids')->nullable();
            $table->text('route_ids')->nullable();
            $table->text('protocol_settings')->nullable();
            $table->text('cert_config')->nullable();
            $table->text('custom_outbounds')->nullable();
            $table->text('custom_routes')->nullable();
            $table->integer('show_node')->default(1);
            $table->integer('sort')->default(0);
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
            $table->text('status')->nullable();
            $table->text('metrics')->nullable();
            $table->integer('online')->default(0);
            $table->dateTime('last_check_at')->nullable();
            $table->dateTime('last_push_at')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            $table->integer('parent_id')->nullable();
            $table->bigInteger('transfer_enable')->nullable();
            $table->integer('rate_time_enable')->default(0);
            $table->text('rate_time_ranges')->nullable();
            $table->integer('offline_alert')->default(0);
            $table->string('country', 2)->nullable();
            $table->text('dns_cfg')->nullable();
            $table->dateTime('kcfg_at')->nullable();
            $table->text('kcfg_wg')->nullable();
            $table->integer('disabled')->default(0);
            $table->string('kernel', 8)->nullable();
            $table->string('default_out', 40)->nullable();
            $table->integer('machine_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('px_nodes');
    }
};
