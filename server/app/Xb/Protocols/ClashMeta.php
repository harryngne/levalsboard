<?php

namespace App\Xb\Protocols;

use App\Xb\Server;
use App\Xb\Helper;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;
use App\Xb\AbstractProtocol;

class ClashMeta extends AbstractProtocol
{
    public $flags = ['meta', 'mihomo', 'verge', 'flclash', 'nekobox', 'clashmetaforandroid'];   // Levals: thêm 'mihomo' (Mihomo Party…)
    const CUSTOM_TEMPLATE_FILE = 'resources/rules/custom.clashmeta.yaml';
    const CUSTOM_CLASH_TEMPLATE_FILE = 'resources/rules/custom.clash.yaml';
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.clash.yaml';
    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_TROJAN,
        Server::TYPE_VLESS,
        Server::TYPE_HYSTERIA,
        Server::TYPE_TUIC,
        Server::TYPE_ANYTLS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
        Server::TYPE_MIERU,
        Server::TYPE_SNELL,
        Server::TYPE_WIREGUARD,
    ];

    protected $protocolRequirements = [
        '*.vless.protocol_settings.network' => [
            'whitelist' => [
                'tcp' => '0.0.0',
                'ws' => '0.0.0',
                'grpc' => '0.0.0',
                'http' => '0.0.0',
                'h2' => '0.0.0',
                'httpupgrade' => '0.0.0',
                'xhttp' => '0.0.0',
            ],
            'strict' => true,
        ],
        '*.vmess.protocol_settings.network' => [
            'whitelist' => [
                'tcp' => '0.0.0',
                'ws' => '0.0.0',
                'grpc' => '0.0.0',
                'http' => '0.0.0',
                'h2' => '0.0.0',
                'httpupgrade' => '0.0.0',
                'xhttp' => '0.0.0',
            ],
            'strict' => true,
        ],
        '*.trojan.protocol_settings.network' => [
            'whitelist' => [
                'tcp' => '0.0.0',
                'ws' => '0.0.0',
                'grpc' => '0.0.0',
                'httpupgrade' => '0.0.0',
                'xhttp' => '0.0.0',
            ],
            'strict' => true,
        ],
        'nekobox.hysteria.protocol_settings.version' => [
            1 => '0.0.0',
            2 => '1.2.7',
        ],
        'clashmetaforandroid.hysteria.protocol_settings.version' => [
            2 => '2.9.0',
        ],
        'nekoray.hysteria.protocol_settings.version' => [
            2 => '3.24',
        ],
        'verge.hysteria.protocol_settings.version' => [
            2 => '1.3.8',
        ],
        'ClashX Meta.hysteria.protocol_settings.version' => [
            2 => '1.3.5',
        ],
        'flclash.hysteria.protocol_settings.version' => [
            2 => '0.8.0',
        ],
        'meta.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'meta.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'meta.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'meta.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'verge.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'flclash.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'flclash.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'flclash.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'flclash.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'nekobox.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.vmess.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.vless.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.trojan.protocol_settings.tls_settings.ech.enabled' => [
            1 => '1.19.9',
        ],
        'clashmetaforandroid.anytls.protocol_settings.tls.ech.enabled' => [
            1 => '1.19.9',
        ],
    ];

    public function handle()
    {
        $servers = $this->servers;
        $user = $this->user;
        $appName = admin_setting('app_name', 'XBoard');

        $template = subscribe_template('clashmeta');

        $config = Yaml::parse($template);
        $proxy = [];
        $proxies = [];

        foreach ($servers as $item) {
            if ($item['type'] === Server::TYPE_SHADOWSOCKS) {
                array_push($proxy, self::buildShadowsocks($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_VMESS) {
                array_push($proxy, self::buildVmess($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_TROJAN) {
                array_push($proxy, self::buildTrojan($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_VLESS) {
                array_push($proxy, self::buildVless($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_HYSTERIA) {
                array_push($proxy, self::buildHysteria($item['password'], $item, $user));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_TUIC) {
                array_push($proxy, self::buildTuic($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_ANYTLS) {
                array_push($proxy, self::buildAnyTLS($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_SOCKS) {
                array_push($proxy, self::buildSocks5($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_HTTP) {
                array_push($proxy, self::buildHttp($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_MIERU) {
                array_push($proxy, self::buildMieru($item['password'], $item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_WIREGUARD && data_get($item, 'protocol_settings.client_private_key')) {
                array_push($proxy, self::buildWireguard($item));
                array_push($proxies, $item['name']);
            }
            if ($item['type'] === Server::TYPE_SNELL) {
                array_push($proxy, self::buildSnell($item['password'], $item));
                array_push($proxies, $item['name']);
            }
        }

        $config['proxies'] = array_merge($config['proxies'] ? $config['proxies'] : [], $proxy);
        $config['proxy-groups'] = Helper::fillGroups((array)($config['proxy-groups'] ?? []), $proxies, $this->servers);   // Levals 2.1.5: @US, /regex/ tại chỗ
        $config = $this->buildRules($config);

        $yaml = Yaml::dump($config, 2, 4, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE);
        $yaml = str_replace('$app_name', admin_setting('app_name', 'XBoard'), $yaml);
        return response($yaml)
            ->header('content-type', 'text/yaml')
            ->header('subscription-userinfo', "upload={$user['u']}; download={$user['d']}; total={$user['transfer_enable']}; expire={$user['expired_at']}")
            ->header('profile-update-interval', '24')
            ->header('content-disposition', 'attachment;filename*=UTF-8\'\'' . rawurlencode($appName));
    }

    /**
     * Build the rules for Clash.
     */
    public function buildRules($config)
    {
        // Force the current subscription domain to be a direct rule
        $subsDomain = request()->header('Host');
        if ($subsDomain) {
            array_unshift($config['rules'], "DOMAIN,{$subsDomain},DIRECT");
        }
        // // Force the nodes ip to be a direct rule
        // collect($this->servers)->pluck('host')->map(function ($host) {
        //     $host = trim($host);
        //     return filter_var($host, FILTER_VALIDATE_IP) ? [$host] : Helper::getIpByDomainName($host);
        // })->flatten()->unique()->each(function ($nodeIP) use (&$config) {
        //     array_unshift($config['rules'], "IP-CIDR,{$nodeIP}/32,DIRECT,no-resolve");
        // });

        return $config;
    }

    /** Levals · Snell (Clash.Meta/Mihomo): type snell, psk=uuid, version, udp (v3+). */
    public static function buildSnell($password, $server)
    {
        $ps = $server['protocol_settings'] ?? [];
        $ver = (int)(data_get($ps, 'version', 3));
        if ($ver < 2) $ver = 2;
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'snell';
        $array['server'] = $server['host'];
        $array['port'] = (int)$server['port'];
        $array['psk'] = data_get($server, 'password', $password);
        $array['version'] = $ver;
        if ($ver >= 3) $array['udp'] = true;
        return $array;
    }

    /** Levals WireGate™: node WireGuard của levals-node (khoá + địa chỉ khách do panel điền sẵn) */
    public static function buildWireguard($server)
    {
        $ps = $server['protocol_settings'];
        return array_filter([
            'name' => $server['name'], 'type' => 'wireguard', 'server' => $server['host'], 'port' => $server['port'],
            'ip' => data_get($ps, 'client_ip'), 'ipv6' => data_get($ps, 'client_ipv6'),
            'private-key' => data_get($ps, 'client_private_key'), 'public-key' => data_get($ps, 'server_public_key'),
            'mtu' => (int) data_get($ps, 'mtu', 1420), 'udp' => true, 'remote-dns-resolve' => true,
            'dns' => array_values(array_filter(array_map('trim', explode(',', (string) data_get($ps, 'dns', '1.1.1.1'))))),
        ], fn($v) => $v !== null && $v !== '' && $v !== []);
    }

    public static function buildShadowsocks($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'ss';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['cipher'] = data_get($server['protocol_settings'], 'cipher');
        $array['password'] = data_get($server, 'password', $password);
        $array['udp'] = true;
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
            $array['plugin'] = $plugin;

            // 解析插件选项
            $parsedOpts = collect(explode(';', $pluginOpts))
                ->filter()
                ->mapWithKeys(function ($pair) {
                    if (!str_contains($pair, '=')) {
                        return [trim($pair) => true];
                    }
                    [$key, $value] = explode('=', $pair, 2);
                    return [trim($key) => trim($value)];
                })
                ->all();

            // 根据插件类型进行字段映射
            switch ($plugin) {
                case 'obfs':
                case 'obfs-local':
                    $array['plugin'] = 'obfs';
                    $array['plugin-opts'] = array_filter([
                        'mode' => $parsedOpts['obfs'] ?? ($parsedOpts['mode'] ?? 'http'),
                        'host' => $parsedOpts['obfs-host'] ?? ($parsedOpts['host'] ?? 'www.bing.com'),
                    ]);
                    break;

                case 'v2ray-plugin':
                    $array['plugin-opts'] = array_filter([
                        'mode' => $parsedOpts['mode'] ?? 'websocket',
                        'tls' => isset($parsedOpts['tls']) || isset($parsedOpts['server']),
                        'host' => $parsedOpts['host'] ?? null,
                        'path' => $parsedOpts['path'] ?? '/',
                        'mux' => isset($parsedOpts['mux']) ? true : null,
                        'headers' => isset($parsedOpts['host']) ? ['Host' => $parsedOpts['host']] : null
                    ], fn($v) => $v !== null);
                    break;

                case 'shadow-tls':
                    $array['plugin-opts'] = array_filter([
                        'host' => $parsedOpts['host'] ?? null,
                        'password' => $parsedOpts['password'] ?? null,
                        'version' => isset($parsedOpts['version']) ? (int) $parsedOpts['version'] : 3   // levals-node: ShadowTLS v3
                    ], fn($v) => $v !== null);
                    break;

                case 'restls':
                    $array['plugin-opts'] = array_filter([
                        'host' => $parsedOpts['host'] ?? null,
                        'password' => $parsedOpts['password'] ?? null,
                        'restls-script' => $parsedOpts['restls-script'] ?? '123'
                    ], fn($v) => $v !== null);
                    break;

                default:
                    $array['plugin-opts'] = $parsedOpts;
            }
        }
        self::appendMultiplex($array, $protocol_settings);
        return $array;
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'vmess',
            'server' => $server['host'],
            'port' => $server['port'],
            'uuid' => $uuid,
            'alterId' => 0,
            'cipher' => 'auto',
            'udp' => true
        ];

        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = (bool) data_get($protocol_settings, 'tls');
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
            $array['servername'] = data_get($protocol_settings, 'tls_settings.server_name');
            self::appendEch($array, data_get($protocol_settings, 'tls_settings.ech'));
        }

        self::appendUtls($array, $protocol_settings);
        self::appendMultiplex($array, $protocol_settings);

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $headerType = data_get($protocol_settings, 'network_settings.header.type', 'none');
                $array['network'] = ($headerType === 'http') ? 'http' : 'tcp';
                if ($headerType === 'http') {
                    if (
                        $httpOpts = array_filter([
                            'headers' => data_get($protocol_settings, 'network_settings.header.request.headers'),
                            'path' => data_get($protocol_settings, 'network_settings.header.request.path', ['/'])
                        ])
                    ) {
                        $array['http-opts'] = $httpOpts;
                    }
                }
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            case 'httpupgrade':
                $array['network'] = 'ws';
                $array['ws-opts'] = ['v2ray-http-upgrade' => true];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'xhttp':
                $array['network'] = 'xhttp';
                $xhttpOpts = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $xhttpOpts['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $xhttpOpts['host'] = $host;
                if ($mode = data_get($protocol_settings, 'network_settings.mode'))
                    $xhttpOpts['mode'] = $mode;
                if (!empty($xhttpOpts))
                    $array['xhttp-opts'] = $xhttpOpts;
                break;
            default:
                break;
        }

        return $array;
    }

    public static function buildVless($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $net = (string)(data_get($protocol_settings, 'network') ?: 'tcp');
        $tls = (int)data_get($protocol_settings, 'tls', 0);
        $encStr = trim((string)data_get($protocol_settings, 'encryption.encryption', ''));
        $hasEnc = (bool)data_get($protocol_settings, 'encryption.enabled') && $encStr !== '' && strtolower($encStr) !== 'none';
        $rawFlow = trim((string)data_get($protocol_settings, 'flow', ''));
        $flow = ($rawFlow !== '' && $rawFlow !== 'none' && (($net === 'tcp' && $tls > 0) || ($hasEnc && in_array($net, ['tcp', 'ws', 'httpupgrade', 'xhttp'], true))))
            ? $rawFlow
            : null;
        $array = [
            'name' => $server['name'],
            'type' => 'vless',
            'server' => $server['host'],
            'port' => $server['port'],
            'uuid' => $password,
            'alterId' => 0,
            'cipher' => 'auto',
            'udp' => true,
            'packet-encoding' => 'xudp',   // Vision yêu cầu UDP qua XUDP; thiếu thì Mihomo gửi UoT thường → node từ chối UDP
            'flow' => $flow,
            'encryption' => $hasEnc ? $encStr : 'none',
            'tls' => false
        ];

        switch (data_get($protocol_settings, 'tls')) {
            case 1:
                $array['tls'] = true;
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $array['servername'] = $serverName;
                }
                self::appendEch($array, data_get($protocol_settings, 'tls_settings.ech'));
                self::appendUtls($array, $protocol_settings);
                break;
            case 2:
                $array['tls'] = true;
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                $array['servername'] = data_get($protocol_settings, 'reality_settings.server_name');
                $array['reality-opts'] = [
                    'public-key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short-id' => data_get($protocol_settings, 'reality_settings.short_id')
                ];
                self::appendUtls($array, $protocol_settings);
                break;
            default:
                break;
        }

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $array['network'] = 'tcp';
                $headerType = data_get($protocol_settings, 'network_settings.header.type', 'none');
                if ($headerType === 'http') {
                    $array['network'] = 'http';
                    if (
                        $httpOpts = array_filter([
                            'headers' => data_get($protocol_settings, 'network_settings.header.request.headers'),
                            'path' => data_get($protocol_settings, 'network_settings.header.request.path', ['/'])
                        ])
                    ) {
                        $array['http-opts'] = $httpOpts;
                    }
                }
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            case 'httpupgrade':
                $array['network'] = 'ws';
                $array['ws-opts'] = ['v2ray-http-upgrade' => true];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'xhttp':
                $array['network'] = 'xhttp';
                $xhttpOpts = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $xhttpOpts['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $xhttpOpts['host'] = $host;
                if ($mode = data_get($protocol_settings, 'network_settings.mode'))
                    $xhttpOpts['mode'] = $mode;
                if (!empty($xhttpOpts))
                    $array['xhttp-opts'] = $xhttpOpts;
                break;
            default:
                break;
        }

        self::appendMultiplex($array, $protocol_settings);

        return $array;
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'trojan',
            'server' => $server['host'],
            'port' => $server['port'],
            'password' => $password,
            'udp' => true,
        ];

        $tlsMode = (int) data_get($protocol_settings, 'tls', 1);
        switch ($tlsMode) {
            case 2: // Reality
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
                if ($serverName = data_get($protocol_settings, 'reality_settings.server_name')) {
                    $array['sni'] = $serverName;
                }
                $array['reality-opts'] = [
                    'public-key' => data_get($protocol_settings, 'reality_settings.public_key'),
                    'short-id' => data_get($protocol_settings, 'reality_settings.short_id'),
                ];
                break;
            default: // Standard TLS
                $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $array['sni'] = $serverName;
                }
                self::appendEch($array, data_get($protocol_settings, 'tls_settings.ech'));
                break;
        }

        self::appendUtls($array, $protocol_settings);
        self::appendMultiplex($array, $protocol_settings);

        switch (data_get($protocol_settings, 'network')) {
            case 'tcp':
                $array['network'] = 'tcp';
                break;
            case 'ws':
                $array['network'] = 'ws';
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'grpc':
                $array['network'] = 'grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName'))
                    $array['grpc-opts']['grpc-service-name'] = $serviceName;
                break;
            case 'h2':
                $array['network'] = 'h2';
                $array['h2-opts'] = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['h2-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['h2-opts']['host'] = is_array($host) ? $host : [$host];
                break;
            case 'httpupgrade':
                $array['network'] = 'ws';
                $array['ws-opts'] = ['v2ray-http-upgrade' => true];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $array['ws-opts']['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $array['ws-opts']['headers'] = ['Host' => $host];
                break;
            case 'xhttp':
                $array['network'] = 'xhttp';
                $xhttpOpts = [];
                if ($path = data_get($protocol_settings, 'network_settings.path'))
                    $xhttpOpts['path'] = $path;
                if ($host = data_get($protocol_settings, 'network_settings.host'))
                    $xhttpOpts['host'] = $host;
                if ($mode = data_get($protocol_settings, 'network_settings.mode'))
                    $xhttpOpts['mode'] = $mode;
                if (!empty($xhttpOpts))
                    $array['xhttp-opts'] = $xhttpOpts;
                break;
            default:
                $array['network'] = 'tcp';
                break;
        }

        return $array;
    }

    public static function buildHysteria($password, $server, $user)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'server' => $server['host'],
            'port' => $server['port'],
            'sni' => data_get($protocol_settings, 'tls.server_name'),
            'up' => data_get($protocol_settings, 'bandwidth.up'),
            'down' => data_get($protocol_settings, 'bandwidth.down'),
            'skip-cert-verify' => (bool) data_get($protocol_settings, 'tls.allow_insecure', false),
        ];
        if (isset($server['ports'])) {
            $array['ports'] = $server['ports'];
        }
        if ($hopInterval = data_get($protocol_settings, 'hop_interval')) {
            $array['hop-interval'] = (int) $hopInterval;
        }
        switch (data_get($protocol_settings, 'version')) {
            case 1:
                $array['type'] = 'hysteria';
                $array['auth_str'] = $password;
                $array['protocol'] = 'udp'; // 支持 udp/wechat-video/faketcp
                if (data_get($protocol_settings, 'obfs.open')) {
                    $array['obfs'] = data_get($protocol_settings, 'obfs.password');
                }
                $array['fast-open'] = true;
                $array['disable_mtu_discovery'] = true;
                break;
            case 2:
                $array['type'] = 'hysteria2';
                $array['password'] = $password;
                if (data_get($protocol_settings, 'obfs.open')) {
                    $array['obfs'] = data_get($protocol_settings, 'obfs.type');
                    $array['obfs-password'] = data_get($protocol_settings, 'obfs.password');
                }
                break;
        }

        return $array;
    }

    public static function buildTuic($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'tuic',
            'server' => $server['host'],
            'port' => $server['port'],
            'udp' => true,
        ];

        if (data_get($protocol_settings, 'version') === 4) {
            $array['token'] = $password;
        } else {
            $array['uuid'] = $password;
            $array['password'] = $password;
        }

        $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls.allow_insecure', false);
        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $array['sni'] = $serverName;
        }

        if ($alpn = data_get($protocol_settings, 'alpn')) {
            $array['alpn'] = $alpn;
        }

        $array['congestion-controller'] = data_get($protocol_settings, 'congestion_control', 'cubic');
        $array['udp-relay-mode'] = data_get($protocol_settings, 'udp_relay_mode', 'native');

        return $array;
    }

    public static function buildAnyTLS($password, $server)
    {

        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'anytls',
            'server' => $server['host'],
            'port' => $server['port'],
            'password' => $password,
            'udp' => true,
        ];

        // tls_mode: 1 = TLS thường, 2 = Reality — Reality cần sni + reality-opts (public-key/short-id) như vless
        if ((int) data_get($protocol_settings, 'tls_mode', 1) === 2) {
            $array['sni'] = data_get($protocol_settings, 'reality_settings.server_name');
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'reality_settings.allow_insecure', false);
            $array['reality-opts'] = [
                'public-key' => data_get($protocol_settings, 'reality_settings.public_key'),
                'short-id' => data_get($protocol_settings, 'reality_settings.short_id'),
            ];
        } else {
            if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
                $array['sni'] = $serverName;
            }
            if ($allowInsecure = data_get($protocol_settings, 'tls.allow_insecure')) {
                $array['skip-cert-verify'] = (bool) $allowInsecure;
            }
            self::appendEch($array, data_get($protocol_settings, 'tls.ech'));
        }

        return $array;
    }

    public static function buildMieru($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $array = [
            'name' => $server['name'],
            'type' => 'mieru',
            'server' => $server['host'],
            'port' => $server['port'],
            'username' => $password,
            'password' => $password,
            'transport' => strtoupper(data_get($protocol_settings, 'transport', 'TCP'))
        ];

        // 如果配置了端口范围
        if (isset($server['ports'])) {
            $array['port-range'] = $server['ports'];
        }

        return $array;
    }

    public static function buildSocks5($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'socks5';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];
        $array['udp'] = true;

        $array['username'] = $password;
        $array['password'] = $password;

        // TLS 配置
        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = true;
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
        }

        return $array;
    }

    public static function buildHttp($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $array = [];
        $array['name'] = $server['name'];
        $array['type'] = 'http';
        $array['server'] = $server['host'];
        $array['port'] = $server['port'];

        $array['username'] = $password;
        $array['password'] = $password;

        // TLS 配置
        if (data_get($protocol_settings, 'tls')) {
            $array['tls'] = true;
            $array['skip-cert-verify'] = (bool) data_get($protocol_settings, 'tls_settings.allow_insecure', false);
        }

        return $array;
    }

    private function isMatch($exp, $str)
    {
        try {
            return preg_match($exp, $str) === 1;
        } catch (\Exception $e) {
            return false;
        }
    }

    private function isRegex($exp)
    {
        if (empty($exp)) {
            return false;
        }
        try {
            return @preg_match($exp, '') !== false;
        } catch (\Exception $e) {
            return false;
        }
    }

    protected static function appendMultiplex(&$array, $protocol_settings)
    {
        if (($array['type'] ?? '') === 'vless' && !empty($array['flow'])) return;   // Vision không đi chung với mux
        if ($multiplex = data_get($protocol_settings, 'multiplex')) {
            if (data_get($multiplex, 'enabled')) {
                $array['smux'] = array_filter([
                    'enabled' => true,
                    'protocol' => data_get($multiplex, 'protocol', 'h2mux'),
                    'max-connections' => data_get($multiplex, 'max_connections'),
                    // 'min-streams' => data_get($multiplex, 'min_streams'),
                    // 'max-streams' => data_get($multiplex, 'max_streams'),
                    'padding' => data_get($multiplex, 'padding') ? true : null,
                ]);

                if (data_get($multiplex, 'brutal.enabled')) {
                    $array['smux']['brutal-opts'] = [
                        'enabled' => true,
                        'up' => data_get($multiplex, 'brutal.up_mbps'),
                        'down' => data_get($multiplex, 'brutal.down_mbps'),
                    ];
                }
            }
        }
    }

    protected static function appendUtls(&$array, $protocol_settings)
    {
        if ($utls = data_get($protocol_settings, 'utls')) {
            if (data_get($utls, 'enabled')) {
                $array['client-fingerprint'] = Helper::getTlsFingerprint($utls);
            }
        }
    }

    protected static function appendEch(&$array, $ech): void
    {
        if ($normalized = Helper::normalizeEchSettings($ech)) {
            $array['ech-opts'] = array_filter([
                'enable' => true,
                'config' => Helper::toMihomoEchConfig(data_get($normalized, 'config')),
                'query-server-name' => data_get($normalized, 'query_server_name'),
            ], fn($value) => $value !== null);
        }
    }
}