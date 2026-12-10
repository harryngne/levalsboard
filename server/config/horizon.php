<?php
/* Hàng đợi Horizon — chia nhóm như Xboard (config/horizon.php của Xboard):
 *  data-pipeline: traffic_fetch (TrafficFetchJob), stat (StatUserJob, StatServerJob), user_alive_sync
 *  business:      default, order_handle (OrderHandleJob)
 *  notification:  send_email (SendEmailJob), send_telegram (SendTelegramJob), send_email_mass, node_sync (NodeUserSyncJob)
 * Bảng điều khiển: https://<tên miền web>/<đường dẫn quản trị>/horizon — chỉ tài khoản admin cổng khách. */
return [
    'domain' => null,
    'path' => env('HORIZON_PATH', 'horizon'),   // đường dẫn thật được đặt lại theo đường dẫn quản trị trong AppServiceProvider
    'use' => 'default',
    'prefix' => env('HORIZON_PREFIX', 'levals_vpn_horizon:'),
    'middleware' => ['web'],
    'waits' => ['redis:default' => 60],
    'trim' => ['recent' => 60, 'pending' => 60, 'completed' => 60, 'recent_failed' => 10080, 'failed' => 10080, 'monitored' => 10080],
    'silenced' => [],
    'metrics' => ['trim_snapshots' => ['job' => 24, 'queue' => 24]],
    'fast_termination' => false,
    'memory_limit' => 256,
    'defaults' => [],
    // Giống hệt nhóm / hàng đợi của Xboard (config/horizon.php, môi trường production)
    'environments' => [
        '*' => [
            'data-pipeline' => [
                'connection' => 'redis_fast',   // 2.25.3: giữ chỗ 150 s thay vì 7 giờ (xem config/queue.php)
                'queue' => ['traffic_fetch', 'stat', 'user_alive_sync'],
                'balance' => 'auto', 'autoScalingStrategy' => 'time', 'minProcesses' => 1, 'maxProcesses' => (int)env('HORIZON_DATA_PIPELINE_MAX', 8),
                'memory' => (int)env('HORIZON_WORKER_MEMORY_MB', 128), 'maxTime' => (int)env('HORIZON_WORKER_MAX_TIME', 3600), 'maxJobs' => (int)env('HORIZON_WORKER_MAX_JOBS', 1000),
                'balanceCooldown' => 1, 'tries' => 3, 'timeout' => 30,
            ],
            'business' => [
                'connection' => 'redis',
                'queue' => ['default', 'order_handle'],
                'balance' => 'simple', 'minProcesses' => 1, 'maxProcesses' => (int)env('HORIZON_BUSINESS_MAX', 3),
                'memory' => (int)env('HORIZON_WORKER_MEMORY_MB', 128), 'maxTime' => (int)env('HORIZON_WORKER_MAX_TIME', 3600), 'maxJobs' => (int)env('HORIZON_WORKER_MAX_JOBS', 1000),
                'tries' => 3, 'timeout' => 30,
            ],
            'notification' => [
                'connection' => 'redis_fast',
                'queue' => ['send_email', 'send_telegram', 'send_email_mass', 'node_sync'],
                'balance' => 'auto', 'autoScalingStrategy' => 'size', 'minProcesses' => 1, 'maxProcesses' => (int)env('HORIZON_NOTIFICATION_MAX', 3),
                'memory' => (int)env('HORIZON_WORKER_MEMORY_MB', 128), 'maxTime' => (int)env('HORIZON_WORKER_MAX_TIME', 3600), 'maxJobs' => (int)env('HORIZON_WORKER_MAX_JOBS', 1000),
                'tries' => 3, 'timeout' => 60, 'backoff' => [3, 10, 30],
            ],
        ],
    ],
];
