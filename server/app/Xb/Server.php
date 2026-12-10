<?php

namespace App\Xb;

/* Hằng số loại node như App\Models\Server của Xboard (các lớp định dạng đăng ký dùng) */
final class Server
{
    public const TYPE_HYSTERIA = 'hysteria';
    public const TYPE_VLESS = 'vless';
    public const TYPE_TROJAN = 'trojan';
    public const TYPE_VMESS = 'vmess';
    public const TYPE_TUIC = 'tuic';
    public const TYPE_SHADOWSOCKS = 'shadowsocks';
    public const TYPE_ANYTLS = 'anytls';
    public const TYPE_SOCKS = 'socks';
    public const TYPE_NAIVE = 'naive';
    public const TYPE_HTTP = 'http';
    public const TYPE_MIERU = 'mieru';
    public const TYPE_SNELL = 'snell';
    public const TYPE_WIREGUARD = 'wireguard';
    public const VALID_TYPES = ['hysteria', 'vless', 'trojan', 'vmess', 'tuic', 'shadowsocks', 'anytls', 'socks', 'naive', 'http', 'mieru', 'snell', 'wireguard'];
}
