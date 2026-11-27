<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\ProtocolInterface;
use App\Protocols\Clash;
use App\Protocols\ClashMeta;
use App\Protocols\General;
use App\Protocols\Loon;
use App\Protocols\QuantumultX;
use App\Protocols\Shadowrocket;
use App\Protocols\Shadowsocks;
use App\Protocols\SingBox;
use App\Protocols\Stash;
use App\Protocols\Surfboard;
use App\Protocols\Surge;
use App\Xb\AbstractProtocol as XbAbstractProtocol;
use ReflectionClass;

/**
 * Bộ điều phối nhận diện ứng dụng khách từ User-Agent / tham số `flag` và chọn lớp giao thức đăng ký phù hợp.
 * Hỗ trợ mở rộng danh sách giao thức động từ Plugin thông qua hook `subscription.protocols`.
 */
final class ProtocolManager
{
    /**
     * Thứ tự ưu tiên mặc định: các giao thức chuyên biệt (Stash, ClashMeta, SingBox...) đứng trước
     * các giao thức bao quát (Clash, General) để tránh nhận diện nhầm chuỗi con trong User-Agent.
     *
     * @var array<int, class-string>
     */
    public const DEFAULT_PROTOCOLS = [
        Surge::class,
        Surfboard::class,
        Stash::class,
        SingBox::class,
        Shadowsocks::class,
        Shadowrocket::class,
        QuantumultX::class,
        Loon::class,
        ClashMeta::class,
        Clash::class,
        General::class,
    ];

    /**
     * Lấy danh sách các lớp giao thức hợp lệ sau khi đi qua bộ lọc `subscription.protocols` của Plugin.
     *
     * @return array<int, class-string>
     */
    public static function classes(): array
    {
        $list = self::DEFAULT_PROTOCOLS;
        if (function_exists('plugin_filter')) {
            $filtered = plugin_filter('subscription.protocols', $list);
            if (is_array($filtered)) {
                $list = $filtered;
            }
        }

        $valid = [];
        foreach ($list as $class) {
            if (!is_string($class) || !class_exists($class)) {
                continue;
            }
            if (is_subclass_of($class, ProtocolInterface::class) || is_subclass_of($class, XbAbstractProtocol::class)) {
                $valid[] = $class;
            }
        }

        return array_values(array_unique($valid));
    }

    /**
     * Đọc danh sách từ khoá nhận diện (`$flags`) của một lớp giao thức mà không cần gọi hàm khởi tạo.
     *
     * @return array<int, string>
     */
    public static function flagsOf(string $class): array
    {
        if (!class_exists($class)) {
            return [];
        }

        $ref = new ReflectionClass($class);
        if ($ref->isAbstract()) {
            return [];
        }

        $instance = $ref->newInstanceWithoutConstructor();
        if ($instance instanceof ProtocolInterface) {
            $flags = $instance->getFlags();
        } else {
            $flags = is_array($instance->flags ?? null) ? $instance->flags : [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $f): string => strtolower(trim((string) $f)),
            $flags
        )));
    }

    /**
     * Tổng hợp toàn bộ các từ khoá `flag` mà hệ thống hiện đang hỗ trợ.
     *
     * @return array<int, string>
     */
    public static function allFlags(): array
    {
        $flags = [];
        foreach (self::classes() as $class) {
            foreach (self::flagsOf($class) as $flag) {
                $flags[] = $flag;
            }
        }

        return array_values(array_unique($flags));
    }

    /**
     * Tách tên ứng dụng khách và phiên bản từ chuỗi tham số `flag` hoặc tiêu đề `User-Agent`.
     *
     * @return array{flag: string, name: ?string, version: ?string}
     */
    public static function clientInfo(string $flagOrUserAgent): array
    {
        $raw = strtolower(trim($flagOrUserAgent));
        $name = null;
        $version = null;
        $flags = self::allFlags();

        if (preg_match('/([a-zA-Z0-9\-_]+)[\/\s]+(v?[0-9]+(?:\.[0-9]+){0,2})/', $raw, $m) === 1) {
            $version = preg_replace('/^v/', '', $m[2]);
            $candidate = strtolower($m[1]);
            if (in_array($candidate, $flags, true)) {
                $name = $candidate;
            }
        }

        if ($name === null) {
            // Ưu tiên khớp từ khoá dài hơn trước (ví dụ clashmetaforandroid trước clash)
            usort($flags, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            foreach ($flags as $knownFlag) {
                if ($knownFlag === '' || stripos($raw, $knownFlag) === false) {
                    continue;
                }
                $name = $knownFlag;
                if ($version === null && preg_match('/' . preg_quote($knownFlag, '/') . '[\/\s]+(v?[0-9]+(?:\.[0-9]+){0,2})/i', $raw, $vm) === 1) {
                    $version = preg_replace('/^v/', '', $vm[1]);
                }
                break;
            }
        }

        if ($version === null && preg_match('/\/v?(\d+(?:\.\d+){0,2})/', $raw, $m) === 1) {
            $version = $m[1];
        }

        return [
            'flag' => $raw,
            'name' => $name,
            'version' => $version,
        ];
    }

    /**
     * Tìm lớp xử lý giao thức khớp với chuỗi `flag` / `User-Agent`; trả về null nếu không khớp lớp nào.
     *
     * @return class-string|null
     */
    public static function match(string $flagOrUserAgent): ?string
    {
        $needle = strtolower(trim($flagOrUserAgent));
        if ($needle === '') {
            return null;
        }

        $classes = self::classes();
        // Các giao thức do Plugin đăng ký thêm vào cuối mảng được ưu tiên kiểm tra trước tiên
        $pluginAdded = array_values(array_diff($classes, self::DEFAULT_PROTOCOLS));
        $ordered = array_merge($pluginAdded, array_values(array_intersect(self::DEFAULT_PROTOCOLS, $classes)));

        foreach ($ordered as $class) {
            foreach (self::flagsOf($class) as $flag) {
                if ($flag !== '' && stripos($needle, $flag) !== false) {
                    return $class;
                }
            }
        }

        return null;
    }

    /**
     * Phân giải lớp xử lý giao thức cho yêu cầu hiện tại, mặc định rơi về `App\Protocols\General`.
     *
     * @return class-string
     */
    public static function resolve(string $flagOrUserAgent): string
    {
        $info = self::clientInfo($flagOrUserAgent);

        return self::match($info['name'] ?? $info['flag']) ?? self::match($info['flag']) ?? General::class;
    }

    /**
     * Khởi tạo đối tượng bộ xử lý giao thức hoàn chỉnh từ thông tin người dùng, danh sách node và User-Agent.
     *
     * @param array<string, mixed> $user
     * @param array<int, mixed>    $servers
     */
    public static function make(array $user, array $servers, string $flagOrUserAgent = ''): ProtocolInterface|XbAbstractProtocol
    {
        $info = self::clientInfo($flagOrUserAgent);
        $class = self::resolve($flagOrUserAgent);

        /** @var ProtocolInterface|XbAbstractProtocol $instance */
        $instance = new $class($user, $servers, $info['name'], $info['version'], $info['flag']);

        return $instance;
    }
}
