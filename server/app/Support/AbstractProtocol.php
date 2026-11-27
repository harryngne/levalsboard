<?php

declare(strict_types=1);

namespace App\Support;

use App\Contracts\ProtocolInterface;
use App\Xb\AbstractProtocol as XbAbstractProtocol;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lớp cơ sở PSR-4 cho các bộ sinh cấu hình đăng ký (subscription), tích hợp sẵn hệ thống Filter Hook của Plugin.
 */
abstract class AbstractProtocol extends XbAbstractProtocol implements ProtocolInterface
{
    /**
     * Mã nhận diện định dạng ứng dụng khách hiện tại.
     */
    protected string $flag = 'general';

    /**
     * Khởi tạo bộ sinh cấu hình, chuẩn hoá danh sách máy chủ và xác định mã flag.
     *
     * @param array<string, mixed>      $user
     * @param array<int, mixed>         $servers
     * @param string|null               $clientName
     * @param string|null               $clientVersion
     * @param string|null               $userAgent
     */
    public function __construct($user, $servers, $clientName = null, $clientVersion = null, $userAgent = null)
    {
        parent::__construct($user, $servers, $clientName, $clientVersion, $userAgent);
        $this->flag = strtolower((string) ($clientName ?: ($this->flags[0] ?? 'general')));
    }

    /**
     * Thực thi luồng sinh cấu hình chuẩn: lọc danh sách node -> dựng cấu hình -> lọc đầu ra theo plugin.
     *
     * @return string|array<mixed>|Response
     */
    public function handle(): string|array|Response
    {
        return self::runPipeline(
            $this->servers,
            is_array($this->user) ? $this->user : [],
            $this->flag,
            [$this->flag . '.config'],
            fn (): string|array|Response => $this->build()
        );
    }

    /**
     * Phương thức dựng cấu hình dành cho lớp con kế thừa trực tiếp AbstractProtocol.
     *
     * @return string|array<mixed>|Response
     */
    protected function build(): string|array|Response
    {
        return '';
    }

    /**
     * Đường ống dùng chung cho cả AbstractProtocol và các lớp kế thừa App\Xb\Protocols\*:
     * 1. Áp dụng filter `subscription.nodes` lên danh sách máy chủ trước khi dựng cấu hình.
     * 2. Chạy hàm sinh cấu hình gốc.
     * 3. Áp dụng filter `<flag>.config` và `subscription.output` mà vẫn giữ nguyên các header HTTP.
     *
     * @param array<int, mixed>    $servers
     * @param array<string, mixed> $user
     * @param array<int, string>   $configHooks
     * @param callable(): mixed    $generator
     * @return string|array<mixed>|Response
     */
    public static function runPipeline(
        array &$servers,
        array $user,
        string $flag,
        array $configHooks,
        callable $generator
    ): string|array|Response {
        if (function_exists('plugin_filter')) {
            $filteredNodes = plugin_filter('subscription.nodes', $servers, $user, $flag);
            if (is_array($filteredNodes)) {
                $servers = $filteredNodes;
            }
        }

        $rawResult = $generator();
        if (!function_exists('plugin_filter')) {
            return self::normalizeReturn($rawResult);
        }

        // Bóc tách nội dung thuần (mảng JSON hoặc chuỗi văn bản) để các plugin lọc dễ dàng thao tác
        $payload = $rawResult;
        if ($rawResult instanceof JsonResponse) {
            $payload = $rawResult->getData(true);
        } elseif ($rawResult instanceof Response) {
            $payload = (string) $rawResult->getContent();
        }

        foreach (array_unique($configHooks) as $hook) {
            if ($hook !== '') {
                $payload = plugin_filter($hook, $payload, $user, $servers);
            }
        }

        $out = plugin_filter('subscription.output', $payload, $flag, $user);

        // Nếu bộ lọc trả về hẳn một đối tượng Response mới thì ưu tiên sử dụng ngay
        if ($out instanceof Response) {
            return $out;
        }

        // Gắn lại nội dung đã qua bộ lọc vào đối tượng Response gốc để bảo toàn toàn bộ header đăng ký
        if ($rawResult instanceof JsonResponse) {
            if (is_array($out)) {
                $rawResult->setData($out);
            } else {
                $rawResult->setContent((string) $out);
            }

            return $rawResult;
        }

        if ($rawResult instanceof Response) {
            if (is_array($out)) {
                $rawResult->setContent((string) json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            } else {
                $rawResult->setContent((string) $out);
            }

            return $rawResult;
        }

        return self::normalizeReturn($out);
    }

    /**
     * Đảm bảo kiểu trả về tuân thủ đúng chữ ký hợp đồng ProtocolInterface.
     *
     * @return string|array<mixed>|Response
     */
    private static function normalizeReturn(mixed $value): string|array|Response
    {
        if ($value instanceof Response || is_array($value) || is_string($value)) {
            return $value;
        }

        return (string) $value;
    }
}
