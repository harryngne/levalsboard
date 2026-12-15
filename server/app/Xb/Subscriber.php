<?php

namespace App\Xb;

use Symfony\Component\HttpFoundation\Response;

/**
 * Chọn định dạng đăng ký y như Xboard (app/Http/Controllers/V1/Client/ClientController::doSubscribe):
 * nhận client + phiên bản từ ?flag= hoặc User-Agent, lọc ?types= / ?filter=, tiền tố giao thức, rồi giao cho lớp trong app/Xb/Protocols.
 * Các lớp định dạng chép từ Xboard (MIT License, © cedar2025).
 */
final class Subscriber
{
    private const PROTOCOL_PREFIXES = [
        'hysteria' => [1 => '[Hy]', 2 => '[Hy2]'], 'vless' => '[vless]', 'shadowsocks' => '[ss]', 'vmess' => '[vmess]',
        'trojan' => '[trojan]', 'tuic' => '[tuic]', 'socks' => '[socks]', 'anytls' => '[anytls]', 'naive' => '[naive]', 'http' => '[http]', 'mieru' => '[mieru]',
    ];
    private static ?array $classes = null;

    /** Các lớp định dạng theo thứ tự tên file (giống glob của Xboard) — tìm theo thứ tự ngược để lớp riêng (Stash…) thắng lớp chung (Clash) */
    public static function classes(): array
    {
        if (self::$classes !== null) return self::$classes;
        $out = [];
        $protoDir = dirname(__DIR__) . '/Protocols';
        foreach (glob((is_dir($protoDir) ? $protoDir : __DIR__ . '/Protocols') . '/*.php') ?: [] as $f) {
            $base = basename($f, '.php');
            $c = class_exists('App\\Protocols\\' . $base) ? 'App\\Protocols\\' . $base : 'App\\Xb\\Protocols\\' . $base;
            if (class_exists($c) && is_subclass_of($c, AbstractProtocol::class)) $out[] = $c;
        }
        return self::$classes = $out;
    }
    public static function flagsOf(string $class): array { return (new \ReflectionClass($class))->newInstanceWithoutConstructor()->flags ?? []; }
    public static function allFlags(): array { $f = []; foreach (self::classes() as $c) foreach (self::flagsOf($c) as $x) $f[] = strtolower((string)$x); return array_values(array_unique($f)); }
    public static function match(string $flag): ?string
    {
        foreach (array_reverse(self::classes()) as $c) foreach (self::flagsOf($c) as $f) if ($f !== '' && stripos($flag, (string)$f) !== false) return $c;
        return null;
    }

    /** @return array{flag:string,name:?string,version:?string} */
    public static function clientInfo(string $flag): array
    {
        $flag = strtolower($flag); $name = null; $ver = null; $flags = self::allFlags();
        if (preg_match('/([a-zA-Z0-9\-_]+)[\/\s]+(v?[0-9]+(?:\.[0-9]+){0,2})/', $flag, $m)) {
            $ver = preg_replace('/^v/', '', $m[2]);
            if (in_array(strtolower($m[1]), $flags, true)) $name = strtolower($m[1]);
        }
        if (!$name) {
            usort($flags, fn($a, $b) => strlen($b) <=> strlen($a));
            foreach ($flags as $n) {
                if (stripos($flag, $n) === false) continue;
                $name = $n;
                if (!$ver && preg_match('/' . preg_quote($n, '/') . '[\/\s]+(v?[0-9]+(?:\.[0-9]+){0,2})/i', $flag, $vm)) $ver = preg_replace('/^v/', '', $vm[1]);
                break;
            }
        }
        if (!$ver && preg_match('/\/v?(\d+(?:\.\d+){0,2})/', $flag, $m)) $ver = $m[1];
        return ['flag' => $flag, 'name' => $name, 'version' => $ver];
    }

    /**
     * @param array $user    id, uuid, token, u, d, transfer_enable, expired_at (unix|null)
     * @param array $servers node đã sẵn (password, port, protocol_settings…), node thông tin đặt sẵn ở đầu (đánh dấu __info)
     */
    public static function handle(array $user, array $servers, string $flagIn, ?string $types, ?string $filter, bool $prefix): Response
    {
        $ci = self::clientInfo($flagIn);
        $class = self::match($ci['flag']) ?? Protocols\General::class;
        // ?types= (vmess|trojan…) và ?filter= (từ khoá tên / tag, tối đa 20 ký tự) — như Xboard; node thông tin luôn giữ
        $allowed = Server::VALID_TYPES;
        if ($types !== null && trim($types) !== '' && $types !== 'all') $allowed = array_values(array_intersect(array_filter(array_map('trim', preg_split('/[|,｜]+/u', $types))), Server::VALID_TYPES));
        $kw = ($filter !== null && trim($filter) !== '' && mb_strlen($filter) <= 20) ? array_values(array_filter(array_map('trim', preg_split('/[|,｜]+/u', $filter)))) : null;
        $info = array_values(array_filter($servers, fn($s) => !empty($s['__info'])));
        $real = array_values(array_filter($servers, fn($s) => empty($s['__info'])));
        $kept = array_values(array_filter($real, function ($s) use ($allowed, $kw) {
            if ($allowed && !in_array($s['type'], $allowed, true)) return false;
            if ($kw) { foreach ($kw as $k) if (stripos((string)$s['name'], $k) !== false || in_array($k, (array)($s['tags'] ?? []), true)) return true; return false; }
            return true;
        }));
        $rejected = count($real) - count($kept);
        if ($rejected > 0 && isset($kept[0])) array_unshift($kept, array_merge($kept[0], ['name' => "Đã lọc bớt {$rejected} node"]));
        if ($prefix) $kept = array_map(function ($s) {
            $p = self::PROTOCOL_PREFIXES[$s['type']] ?? null;
            if ($p !== null) {
                $tag = is_array($p) ? ($p[(int)($s['protocol_settings']['version'] ?? 1)] ?? '') : $p;
                // 11.32: tên bắt đầu bằng emoji cờ → giữ cờ ở đầu (app lấy cờ đầu tên làm biểu tượng)
                $s['name'] = preg_match('/^([\x{1F1E6}-\x{1F1FF}]{2}\s*)(.*)$/suD', (string)$s['name'], $fm) ? $fm[1] . $tag . $fm[2] : $tag . $s['name'];
            }
            return $s;
        }, $kept);
        $list = array_merge($info, $kept);
        if (function_exists('plugin_filter')) {
            $filtered = plugin_filter('subscription.nodes', $list, $user, $ci['flag']);
            if (is_array($filtered)) $list = $filtered;
        }
        // 11.36: Surge có bảng [Panel] hiện thông tin gói → giữ dấu __info để Surge bỏ node giả khỏi nhóm chọn
        $isSurge = is_a($class, Protocols\Surge::class, true);
        foreach ($list as &$s) { unset($s['__fake']); if (!$isSurge) unset($s['__info']); } unset($s);
        try {
            /** @var AbstractProtocol $proto */
            $proto = new $class($user, $list, $ci['name'], $ci['version'], $ci['flag']);
            $res = $proto->handle();
        } catch (\Throwable $e) {   // mẫu admin sửa hỏng… → vẫn trả danh sách node dạng base64 để khách không mất kết nối
            report($e);
            $res = (new Protocols\General($user, $list, $ci['name'], $ci['version'], $ci['flag']))->handle();
        }
        if (function_exists('plugin_filter')) $res = plugin_filter('subscription.output', $res, $ci['flag'], $user);
        return $res instanceof Response ? $res : response((string)$res);
    }
}
