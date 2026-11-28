<?php
/* Cấu hình Levals VPN (đọc qua "global $CFG"). Mọi giá trị đặt trong .env. */
return [
    'db_driver' => env('VPN_DB') ?: (env('DB_CONNECTION') ?: ((env('DB_PASSWORD') === null && is_file(storage_path('app/vpn/vpn.sqlite'))) ? 'sqlite' : 'mysql')),   // mysql (mặc định) | sqlite
    'mysql' => [
        'host' => env('DB_HOST', '127.0.0.1'), 'port' => (int)env('DB_PORT', 3306),
        'database' => env('DB_DATABASE', 'levals_vpn'), 'user' => env('DB_USERNAME', 'levals_vpn'), 'password' => env('DB_PASSWORD', ''),
        'socket' => env('DB_SOCKET', ''),   // aaPanel: /tmp/mysql.sock (khi user MySQL chỉ cho phép 'localhost')
    ],
    'sqlite_path' => env('VPN_SQLITE', storage_path('app/vpn/vpn.sqlite')),
    'upload_dir' => env('VPN_UPLOADS', storage_path('app/vpn/uploads')),
    'users' => [],
    'redis' => [
        'enabled' => (bool)env('VPN_REDIS', false), 'host' => env('REDIS_HOST', '127.0.0.1'), 'port' => (int)env('REDIS_PORT', 6379),
        'socket' => env('REDIS_SOCKET', ''), 'password' => env('REDIS_PASSWORD', ''), 'db' => (int)env('VPN_REDIS_DB', 3), 'prefix' => 'vpn', 'sessions' => false,
    ],
];
