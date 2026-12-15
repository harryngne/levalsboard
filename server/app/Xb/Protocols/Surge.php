<?php

namespace App\Xb\Protocols;

use App\Xb\Helper;
use Illuminate\Support\Facades\File;
use App\Xb\AbstractProtocol;
use App\Xb\Server;

class Surge extends AbstractProtocol
{
    public $flags = ['surge'];
    const CUSTOM_TEMPLATE_FILE = 'resources/rules/custom.surge.conf';
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.surge.conf';

    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_TROJAN,
        Server::TYPE_HYSTERIA,
        Server::TYPE_ANYTLS,
        Server::TYPE_SOCKS,
        Server::TYPE_HTTP,
        Server::TYPE_TUIC,   // Levals 11.36: Surge hỗ trợ tuic (v4) / tuic-v5
        Server::TYPE_SNELL,  // Levals: Surge hỗ trợ gốc giao thức Snell v2/v3
    ];
    protected $protocolRequirements = [
        'surge.hysteria.protocol_settings.version' => [2 => '2398'],
    ];

    /* Levals 11.36: VLESS chỉ có từ Surge iOS 6.0 / Mac 6.12 → admin bật/tắt (px_surge_vless, mặc định bật) */
    public function __construct($user, $servers, $clientName = null, $clientVersion = null, $userAgent = null)
    {
        if ((string)(function_exists('setting') ? setting('px_surge_vless', '1') : '1') === '1') $this->allowedProtocols[] = Server::TYPE_VLESS;
        parent::__construct($user, $servers, $clientName, $clientVersion, $userAgent);
    }

    /** Tên policy của Surge không được chứa "," hay "=" (vỡ cú pháp dòng) → đổi sang ký tự toàn độ */
    public static function safeName(string $n): string
    {
        $n = trim(str_replace([',', '=', "\r", "\n"], ['，', '＝', ' ', ' '], $n));
        return $n === '' ? 'Node' : $n;
    }

    public function handle()
    {
        $user = $this->user;
        $appName = admin_setting('app_name', 'XBoard');

        // Levals 11.36: Surge đã có [Panel] hiện hạn dùng / lưu lượng → bỏ node thông tin giả khỏi danh sách
        // (chọn nhầm node giả là mất mạng); chỉ giữ khi không có node thật nào Surge dùng được
        $real = array_values(array_filter($this->servers, fn($s) => empty($s['__info'])));
        $servers = $real ?: $this->servers;

        $proxies = '';
        $names = [];
        $seen = [];
        $ccOf = [];
        foreach ($servers as $item) {
            $item['name'] = self::safeName((string)$item['name']);
            for ($i = 2, $base = $item['name']; isset($seen[$item['name']]); $i++) $item['name'] = $base . ' ' . $i;   // trùng tên → Surge báo lỗi
            $line = '';
            switch ($item['type']) {
                case Server::TYPE_SHADOWSOCKS:
                    if (in_array(data_get($item, 'protocol_settings.cipher'), ['aes-128-gcm', 'aes-192-gcm', 'aes-256-gcm', 'chacha20-ietf-poly1305', '2022-blake3-aes-128-gcm', '2022-blake3-aes-256-gcm', '2022-blake3-chacha20-poly1305'], true))
                        $line = self::buildShadowsocks($item['password'], $item);
                    break;
                case Server::TYPE_VMESS: $line = self::buildVmess($item['password'], $item); break;
                case Server::TYPE_TROJAN: $line = self::buildTrojan($item['password'], $item); break;
                case Server::TYPE_HYSTERIA: $line = self::buildHysteria($item['password'], $item); break;
                case Server::TYPE_ANYTLS: $line = self::buildAnyTLS($item['password'], $item); break;
                case Server::TYPE_SOCKS: $line = self::buildSocks($item['password'], $item); break;
                case Server::TYPE_HTTP: $line = self::buildHttp($item['password'], $item); break;
                case Server::TYPE_TUIC: $line = self::buildTuic($item['password'], $item); break;
                case Server::TYPE_VLESS: $line = self::buildVless($item['password'], $item); break;
                case Server::TYPE_SNELL: $line = self::buildSnell($item['password'], $item); break;
            }
            if ($line === '') continue;
            $seen[$item['name']] = true;
            $proxies .= $line;
            $names[] = $item['name'];
            $ccOf[$item['name']] = strtoupper((string)($item['country'] ?? ''));
        }
        // không còn node nào → 1 dòng nhắc (Surge cần nhóm có ít nhất 1 policy, nếu không cả cấu hình bị từ chối)
        if (!$names) { $n = '⚠️ Gói chưa có node dùng được với Surge'; $proxies = "$n = ss, 127.0.0.1, 1, encrypt-method=aes-128-gcm, password=none\r\n"; $names = [$n]; }
        $proxyGroup = implode(', ', $names);

        $config = subscribe_template('surge');

        // Subscription link
        $subsDomain = request()->header('Host');
        $subsURL = Helper::getSubscribeUrl($user['token'], $subsDomain ? 'https://' . $subsDomain : null);

        $config = str_replace('$subs_link', $subsURL, $config);
        $config = str_replace('$subs_domain', $subsDomain, $config);
        $config = str_replace('$proxies', $proxies, $config);
        $config = Helper::surgeGroupFilters($config, $names, $ccOf);   // Levals 2.1.3: $proxy_group(@US) / $proxy_group(biểu thức)
        $config = str_replace('$proxy_group', $proxyGroup, $config);

        // Levals: bảng thông tin tiếng Việt; 0 GB tổng = không giới hạn; ngày giờ Việt Nam
        $gb = fn($b) => rtrim(rtrim(number_format($b / 1073741824, 2, '.', ''), '0'), '.');
        $used = (int)$user['u'] + (int)$user['d']; $total = (int)$user['transfer_enable'];
        $left = $total > 0 ? $gb(max(0, $total - $used)) . ' GB' : 'Không giới hạn';
        $expireDate = $user['expired_at'] === NULL ? 'Vĩnh viễn' : gmdate('H:i d/m/Y', (int)$user['expired_at'] + 7 * 3600);
        $subscribeInfo = "title=" . self::safeName($appName) . ", content=Đã dùng: " . $gb($used) . " GB (↑" . $gb((int)$user['u']) . " ↓" . $gb((int)$user['d']) . ")\\nCòn lại: {$left}"
            . ($total > 0 ? " / " . $gb($total) . " GB" : '') . "\\nHết hạn: {$expireDate}";
        $config = str_replace('$subscribe_info', $subscribeInfo, $config);

        return response($config, 200)
            ->header('content-type', 'application/octet-stream')
            ->header('content-disposition', "attachment;filename*=UTF-8''" . rawurlencode($appName) . ".conf");
    }

    /** Levals 11.36 · TUIC — Surge: "tuic-v5, host, port, uuid=, password=, alpn=h3" · v4: "tuic, host, port, token=" */
    public static function buildTuic($password, $server)
    {
        $ps = data_get($server, 'protocol_settings', []);
        $v4 = (int)data_get($ps, 'version', 5) === 4;
        $config = $v4
            ? ["{$server['name']} = tuic", "{$server['host']}", "{$server['port']}", "token={$password}"]
            : ["{$server['name']} = tuic-v5", "{$server['host']}", "{$server['port']}", "uuid={$password}", "password={$password}"];
        if ($sni = data_get($ps, 'tls.server_name')) $config[] = "sni={$sni}";
        $alpn = data_get($ps, 'alpn');
        if (is_array($alpn)) $alpn = implode(',', array_filter($alpn));
        if ($alpn) $config[] = str_contains((string)$alpn, ',') ? "alpn=\"{$alpn}\"" : "alpn={$alpn}";
        if (data_get($ps, 'tls.allow_insecure')) $config[] = 'skip-cert-verify=true';
        if ($hop = data_get($server, 'ports')) { if (preg_match('/^[\d,\-]+$/D', (string)$hop) && str_contains((string)$hop, '-')) $config[] = 'port-hopping="' . str_replace(',', ';', (string)$hop) . '"'; }
        $config[] = 'udp-relay=true';
        return implode(',', $config) . "\r\n";
    }

    /** Levals · VLESS (Surge iOS 6.0+ / Mac 6.12+): hỗ trợ đầy đủ VLESS Encryption (mlkem768x25519plus), Vision (trên TLS/REALITY hoặc bên trong VLESS Encryption kể cả tls=0 / WS / HTTPUpgrade / XHTTP), cùng các transport TCP, WebSocket, HTTPUpgrade, gRPC, XHTTP. */
    public static function buildVless($password, $server)
    {
        $ps = data_get($server, 'protocol_settings', []);
        $net = (string)(data_get($ps, 'network') ?: 'tcp');
        if (!in_array($net, ['tcp', 'ws', 'httpupgrade', 'grpc', 'xhttp'], true)) return '';
        if ($net === 'tcp' && data_get($ps, 'network_settings.header.type', 'none') === 'http') return '';
        $tls = (int)data_get($ps, 'tls', 0);
        if ($net === 'grpc' && $tls === 0) return '';
        if (in_array($net, ['ws', 'httpupgrade'], true) && $tls === 2) return '';

        $hasEnc = (bool)data_get($ps, 'encryption.enabled');
        $enc = trim((string)data_get($ps, 'encryption.encryption', ''));
        if ($hasEnc && ($enc === '' || strtolower($enc) === 'none')) return '';

        $config = ["{$server['name']} = vless", "{$server['host']}", "{$server['port']}", "username={$password}"];
        if ($tls === 2) {
            $pk = trim((string)data_get($ps, 'reality_settings.public_key', ''));
            if ($pk === '') return '';
            $config[] = "reality-public-key={$pk}";
            if ($sid = data_get($ps, 'reality_settings.short_id')) $config[] = "reality-short-id={$sid}";
            if ($sni = data_get($ps, 'reality_settings.server_name')) $config[] = "sni={$sni}";
        } elseif ($tls === 1) {
            $config[] = 'tls=true';
            if ($sni = data_get($ps, 'tls_settings.server_name')) $config[] = "sni={$sni}";
            if (data_get($ps, 'tls_settings.allow_insecure')) $config[] = 'skip-cert-verify=true';
        }
        $flow = (string)data_get($ps, 'flow', '');
        if (in_array($flow, ['xtls-rprx-vision', 'xtls-rprx-vision-udp443'], true)) {
            if (($hasEnc && $net !== 'grpc') || ($tls > 0 && $net === 'tcp')) {
                $config[] = "flow={$flow}";
            } elseif (!$hasEnc) {
                return '';
            }
        }
        if ($hasEnc) {
            $config[] = "encryption={$enc}";
        }
        if ($net === 'ws') {
            $config[] = 'ws=true';
            if ($path = data_get($ps, 'network_settings.path')) $config[] = "ws-path={$path}";
            if ($host = (data_get($ps, 'network_settings.headers.Host') ?: data_get($ps, 'network_settings.host'))) $config[] = "ws-headers=Host:{$host}";
        } elseif ($net === 'httpupgrade') {
            $config[] = 'ws=true';
            $config[] = 'ws-http-upgrade=true';
            if ($path = data_get($ps, 'network_settings.path')) $config[] = "ws-path={$path}";
            if ($host = (data_get($ps, 'network_settings.host') ?: data_get($ps, 'network_settings.headers.Host'))) $config[] = "ws-headers=Host:{$host}";
        } elseif ($net === 'grpc') {
            $config[] = 'grpc=true';
            if ($svc = data_get($ps, 'network_settings.serviceName')) $config[] = "grpc-service-name={$svc}";
        } elseif ($net === 'xhttp') {
            $config[] = 'xhttp=true';
            if ($path = data_get($ps, 'network_settings.path')) $config[] = "xhttp-path={$path}";
            if ($host = data_get($ps, 'network_settings.host')) $config[] = "xhttp-host={$host}";
            $mode = (string)data_get($ps, 'network_settings.mode', '');
            if (in_array($mode, ['packet-up', 'stream-up', 'stream-one'], true)) $config[] = "xhttp-mode={$mode}";
        }
        $config[] = 'udp-relay=true';
        return implode(', ', $config) . "\r\n";
    }

    public static function buildShadowsocks($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $config = [
            "{$server['name']} = ss",
            "{$server['host']}",
            "{$server['port']}",
            "encrypt-method={$protocol_settings['cipher']}",
            "password={$password}",
            'tfo=true',
            'udp-relay=true'
        ];
        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            $pluginOpts = data_get($protocol_settings, 'plugin_opts', '');
            // 解析插件选项
            $parsedOpts = collect(explode(';', $pluginOpts))
                ->filter()
                ->mapWithKeys(function ($pair) {
                    if (!str_contains($pair, '=')) {
                        return [];
                    }
                    [$key, $value] = explode('=', $pair, 2);
                    return [trim($key) => trim($value)];
                })
                ->all();
            switch ($plugin) {
                case 'obfs':
                    $config[] = "obfs={$parsedOpts['obfs']}";
                    if (isset($parsedOpts['obfs-host'])) {
                        $config[] = "obfs-host={$parsedOpts['obfs-host']}";
                    }
                    if (isset($parsedOpts['path'])) {
                        $config[] = "obfs-uri={$parsedOpts['path']}";
                    }
                    break;
            }
        }
        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    /** Levals · Snell (Surge): "name = snell, host, port, psk=<uuid>, version=3, reuse=true, tfo=true". v3+ hỗ trợ UDP. */
    public static function buildSnell($password, $server)
    {
        $ps = $server['protocol_settings'] ?? [];
        $ver = (int)(data_get($ps, 'version', 3));
        if ($ver < 2) $ver = 2;
        $config = [
            "{$server['name']} = snell",
            "{$server['host']}",
            "{$server['port']}",
            "psk={$password}",
            "version={$ver}",
            'reuse=true',
            'tfo=true',
        ];
        $config = array_filter($config);
        return implode(', ', $config) . "\r\n";
    }

    public static function buildVmess($uuid, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        if (!in_array((string)(data_get($protocol_settings, 'network') ?: 'tcp'), ['tcp', 'ws'], true)) return '';   // Levals: Surge chỉ có TCP / WebSocket
        $config = [
            "{$server['name']} = vmess",
            "{$server['host']}",
            "{$server['port']}",
            "username={$uuid}",
            "vmess-aead=true",
            'tfo=true',
            'udp-relay=true'
        ];

        if (data_get($protocol_settings, 'tls')) {
            array_push($config, 'tls=true');
            if (data_get($protocol_settings, 'tls_settings')) {
                $tlsSettings = data_get($protocol_settings, 'tls_settings');
                if (data_get($tlsSettings, 'allow_insecure'))
                    array_push($config, 'skip-cert-verify=' . ($tlsSettings['allow_insecure'] ? 'true' : 'false'));
                if (data_get($tlsSettings, 'server_name'))
                    array_push($config, "sni={$tlsSettings['server_name']}");
            }
        }
        if (data_get($protocol_settings, 'network') === 'ws') {
            array_push($config, 'ws=true');
            if (data_get($protocol_settings, 'network_settings')) {
                $wsSettings = data_get($protocol_settings, 'network_settings');
                if (data_get($wsSettings, 'path'))
                    array_push($config, "ws-path={$wsSettings['path']}");
                if (data_get($wsSettings, 'headers.Host'))
                    array_push($config, "ws-headers=Host:{$wsSettings['headers']['Host']}");
            }
        }

        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    public static function buildTrojan($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        $config = [
            "{$server['name']} = trojan",
            "{$server['host']}",
            "{$server['port']}",
            "password={$password}",
            data_get($protocol_settings, 'tls_settings.server_name') ? "sni=" . data_get($protocol_settings, 'tls_settings.server_name') : "",
            'tfo=true',
            'udp-relay=true'
        ];
        if (data_get($protocol_settings, 'tls_settings.allow_insecure', false)) {
            $config[] = 'skip-cert-verify=true';
        }
        // Levals 11.36: Trojan qua WebSocket (Surge: ws=true, ws-path, ws-headers); gRPC Surge không có → bỏ node
        $net = (string)(data_get($protocol_settings, 'network') ?: 'tcp');
        if ($net === 'ws') {
            $config[] = 'ws=true';
            if ($path = data_get($protocol_settings, 'network_settings.path')) $config[] = "ws-path={$path}";
            if ($host = data_get($protocol_settings, 'network_settings.headers.Host')) $config[] = "ws-headers=Host:{$host}";
        } elseif ($net !== 'tcp') return '';
        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildAnyTLS($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $config = [
            "{$server['name']} = anytls",
            "{$server['host']}",
            "{$server['port']}",
            "password={$password}",
        ];
        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = "sni={$serverName}";
        }
        if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = 'skip-cert-verify=true';
        }
        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildHysteria($password, $server)
    {
        $protocol_settings = $server['protocol_settings'];
        if ($protocol_settings['version'] != 2)
            return '';
        $config = [
            "{$server['name']} = hysteria2",
            "{$server['host']}",
            "{$server['port']}",
            "password={$password}",
            $protocol_settings['tls']['server_name'] ? "sni={$protocol_settings['tls']['server_name']}" : "",
            // 'tfo=true', 
            'udp-relay=true'
        ];
        if (data_get($protocol_settings, 'bandwidth.up')) {
            $config[] = "upload-bandwidth={$protocol_settings['bandwidth']['up']}";
        }
        if (data_get($protocol_settings, 'bandwidth.down')) {
            $config[] = "download-bandwidth={$protocol_settings['bandwidth']['down']}";
        }
        if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = !!data_get($protocol_settings, 'tls.allow_insecure') ? 'skip-cert-verify=true' : 'skip-cert-verify=false';
        }
        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildSocks($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $type = data_get($protocol_settings, 'tls') ? 'socks5-tls' : 'socks5';
        $config = [
            "{$server['name']} = {$type}",
            "{$server['host']}",
            "{$server['port']}",
            "{$password}",
            "{$password}",
        ];

        if (data_get($protocol_settings, 'tls')) {
            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $config[] = "sni={$serverName}";
            }
            if (data_get($protocol_settings, 'tls_settings.allow_insecure')) {
                $config[] = 'skip-cert-verify=true';
            }
        }
        $config[] = 'udp-relay=true';

        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }

    //参考文档: https://manual.nssurge.com/policy/proxy.html
    public static function buildHttp($password, $server)
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);
        $type = data_get($protocol_settings, 'tls') ? 'https' : 'http';
        $config = [
            "{$server['name']} = {$type}",
            "{$server['host']}",
            "{$server['port']}",
            "{$password}",
            "{$password}",
        ];

        if (data_get($protocol_settings, 'tls')) {
            if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                $config[] = "sni={$serverName}";
            }
            if (data_get($protocol_settings, 'tls_settings.allow_insecure')) {
                $config[] = 'skip-cert-verify=true';
            }
        }

        $config = array_filter($config);
        $uri = implode(',', $config);
        $uri .= "\r\n";
        return $uri;
    }
}
