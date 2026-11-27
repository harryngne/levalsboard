<?php

namespace App\Console\Commands;

use App\WebSocket\NodeWorker;
use Illuminate\Console\Command;

/** Như app/Console/Commands/NodeWebSocketServer.php của Xboard: php artisan ws-server [start|stop|restart|reload|status] [--d]
 *  Levals VPN: vpn.php tự chạy (Supervisor "levals-vpn"), nghe 127.0.0.1:8112 sau nginx location /ws. */
class NodeWebSocketServer extends Command
{
    protected $signature = 'ws-server
        {action=start : start | stop | restart | reload | status}
        {--d : Start in daemon mode}
        {--host=127.0.0.1 : Listen address}
        {--port= : Listen port (mặc định VPN_WS_PORT hoặc 8112)}';

    protected $description = 'Start the WebSocket server for node-panel synchronization';

    public function handle(): void
    {
        global $argv;
        $argv = [$argv[0] ?? 'artisan', (string)$this->argument('action')];
        if ($this->option('d')) $argv[] = '-d';
        $port = (int)($this->option('port') ?: env('VPN_WS_PORT', 8112));
        (new NodeWorker((string)$this->option('host'), $port))->run();
    }
}
