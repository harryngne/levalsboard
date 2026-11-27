<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Lệnh bí danh tương thích ngược `vpn:ws` chuyển tiếp sang `ws-server start` cho máy chủ WebSocket đồng bộ node.
 */
class VpnWsAliasCommand extends Command
{
    protected $signature = 'vpn:ws {--port= : Cổng lắng nghe WebSocket (mặc định VPN_WS_PORT hoặc 8112)}';

    protected $description = 'Khởi động máy chủ WebSocket đồng bộ node (bí danh tương thích của ws-server)';

    public function handle(): int
    {
        return (int)$this->call('ws-server', [
            'action' => 'start',
            '--port' => $this->option('port'),
        ]);
    }
}
