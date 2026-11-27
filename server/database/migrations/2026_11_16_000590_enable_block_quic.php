<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** 2.7.2 · Bật "Chặn QUIC (UDP 443) trên node có đường ra" (px_block_quic = 1) — app chuyển sang TCP ngay, tránh treo khi QUIC rớt trong đường hầm WireGuard */
return new class extends Migration
{
    public function up(): void
    {
        if (function_exists('setSetting')) { setSetting('px_block_quic', '1'); return; }
        DB::table('settings')->updateOrInsert(['k' => 'px_block_quic'], ['v' => '1']);
    }

    public function down(): void
    {
        DB::table('settings')->updateOrInsert(['k' => 'px_block_quic'], ['v' => '0']);
    }
};
