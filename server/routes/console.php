<?php

use Illuminate\Support\Facades\Schedule;

/*
 * Levals VPN · Lịch trình tác vụ định kỳ chuẩn Laravel (bổ trợ song song với tiến trình nền vpn:tick).
 * Các lệnh Artisan (vpn:tick, vpn:import, vpn:to-mysql, vpn:ws, ws-server, hook:list, plugin:manage,
 * check:order, check:server, check:commission, send:remind-mail, backup:database) nằm tại app/Console/Commands/.
 */
Schedule::command('check:order')->everyMinute()->withoutOverlapping();
Schedule::command('check:server')->everyMinute()->withoutOverlapping();
Schedule::command('send:remind-mail')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('check:commission')->hourly()->withoutOverlapping();
