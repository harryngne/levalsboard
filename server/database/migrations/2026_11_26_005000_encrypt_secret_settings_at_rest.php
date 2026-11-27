<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('settings')) {
            return;
        }
        if (!function_exists('vpnIsSecretSetting') || !function_exists('vpnSealSecret')) {
            require_once app_path('Core/core.php');
        }
        if (vpnSettingsAeadKey() === null) {
            return;
        }
        $rows = DB::table('settings')->select(['k', 'v'])->get();
        foreach ($rows as $r) {
            $k = (string)$r->k;
            $v = (string)($r->v ?? '');
            if ($v === '' || str_starts_with($v, 'enc:v1:')) {
                continue;
            }
            if (vpnIsSecretSetting($k)) {
                $sealed = vpnSealSecret($v);
                if ($sealed !== $v && str_starts_with($sealed, 'enc:v1:')) {
                    DB::table('settings')->where('k', $k)->update(['v' => $sealed]);
                }
            }
        }
    }

    public function down(): void
    {
        if (!function_exists('vpnIsSecretSetting') || !function_exists('vpnOpenSecret')) {
            require_once app_path('Core/core.php');
        }
        $rows = DB::table('settings')->select(['k', 'v'])->get();
        foreach ($rows as $r) {
            $k = (string)$r->k;
            $v = (string)($r->v ?? '');
            if (str_starts_with($v, 'enc:v1:') && vpnIsSecretSetting($k)) {
                $plain = vpnOpenSecret($v);
                if ($plain !== '') {
                    DB::table('settings')->where('k', $k)->update(['v' => $plain]);
                }
            }
        }
    }
};
