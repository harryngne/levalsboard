<?php

declare(strict_types=1);

namespace App\Payments;

use App\Contracts\PaymentInterface;
use App\Exceptions\BusinessException;
use App\Interfaces\GatewayAdapterInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Lớp trừu tượng nền tảng cho mọi cổng thanh toán, kết hợp cả chuẩn PaymentInterface của Xboard
 * và chuẩn GatewayAdapterInterface của Cổng khách hàng Levals VPN.
 */
abstract class AbstractGateway implements PaymentInterface, GatewayAdapterInterface
{
    /**
     * Khởi tạo cổng thanh toán với mảng cấu hình ghi đè tuỳ chọn (dành cho plugin hoặc kiểm thử).
     *
     * @param array<string, mixed> $config
     */
    public function __construct(protected array $config = [])
    {
    }

    /**
     * Lấy mảng cấu hình ghi đè hiện tại của cổng thanh toán.
     *
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * Gán mảng cấu hình động cho cổng thanh toán (tương thích PaymentService::makeDriver).
     *
     * @param array<string, mixed> $config
     */
    public function setConfig(array $config): static
    {
        $this->config = array_replace($this->config, $config);

        return $this;
    }

    /**
     * Danh sách các mã bí danh tương thích ngược (ví dụ: `crypto` -> `nowpayments`).
     *
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return [];
    }

    /**
     * Kiểm tra cổng thanh toán đã vừa được bật vừa cấu hình đầy đủ sẵn sàng phục vụ khách hay chưa.
     */
    public function isAvailable(): bool
    {
        return $this->isEnabled() && $this->isConfigured();
    }

    /**
     * Đọc một khoá cấu hình từ mảng ghi đè cục bộ trước, sau đó đọc từ `ptCfg()` / `setting()`.
     */
    protected function cfg(string $key, string $default = ''): string
    {
        if (array_key_exists($key, $this->config) && $this->config[$key] !== null) {
            return trim((string) $this->config[$key]);
        }

        if (function_exists('ptCfg')) {
            $val = ptCfg($key);
            if ($val !== '') {
                return $val;
            }
        }

        if (function_exists('setting')) {
            return (string) (setting($key, $default) ?? $default);
        }

        return $default;
    }

    /**
     * Chuẩn hoá dữ liệu đơn hàng / lệnh nạp từ mảng, stdClass hoặc Eloquent Model về một cấu trúc thống nhất.
     *
     * @return array<string, mixed>
     */
    protected function normalizeOrder(mixed $order): array
    {
        if ($order instanceof Model) {
            $raw = $order->toArray();
        } elseif (is_object($order)) {
            $raw = get_object_vars($order);
        } elseif (is_array($order)) {
            $raw = $order;
        } else {
            throw new BusinessException('Dữ liệu đơn thanh toán không hợp lệ.');
        }

        $code = (string) ($raw['code'] ?? $raw['trade_no'] ?? '');
        $amount = (int) ($raw['amount'] ?? $raw['total_amount'] ?? $raw['price'] ?? 0);

        return array_merge($raw, [
            'id' => (int) ($raw['id'] ?? 0),
            'code' => $code,
            'trade_no' => $code,
            'amount' => $amount,
            'total_amount' => $amount,
            'account_id' => (int) ($raw['account_id'] ?? $raw['user_id'] ?? 0),
            'then_buy' => $raw['then_buy'] ?? null,
            'sub' => (string) ($raw['sub'] ?? ''),
        ]);
    }

    /**
     * Chuẩn hoá tham số callback / webhook truyền vào phương thức `notify()`.
     *
     * @return array<string, mixed>
     */
    protected function normalizeParams(mixed $params): array
    {
        if (is_array($params)) {
            return $params;
        }
        if (is_string($params) && $params !== '') {
            $decoded = json_decode($params, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            parse_str($params, $parsed);

            return is_array($parsed) ? $parsed : [];
        }
        if (is_object($params)) {
            return get_object_vars($params);
        }

        return [];
    }

    /**
     * Lấy nội dung thân yêu cầu HTTP thô phục vụ đối chiếu chữ ký HMAC webhook.
     */
    protected function rawBody(mixed $params): string
    {
        if (is_string($params)) {
            return $params;
        }
        if (is_array($params) && isset($params['__raw']) && is_string($params['__raw'])) {
            return $params['__raw'];
        }
        if (function_exists('request')) {
            return (string) request()->getContent();
        }

        return (string) json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Đọc tiêu đề HTTP từ mảng tham số hoặc biến môi trường máy chủ `$_SERVER`.
     */
    protected function headerValue(string $serverKey, array $params = []): string
    {
        $shortKey = strtolower(preg_replace('/^HTTP_/', '', $serverKey) ?? $serverKey);
        if (isset($params['__headers'][$shortKey])) {
            return (string) $params['__headers'][$shortKey];
        }
        if (isset($_SERVER[$serverKey])) {
            return (string) $_SERVER[$serverKey];
        }

        return '';
    }

    /**
     * Uỷ quyền xử lý trực tiếp sang hàm `ptHook()` của lõi cũ khi đang chạy luồng webhook truyền thống.
     */
    public function handleLegacyWebhook(string $gatewayHookName): never
    {
        if (!function_exists('ptHook')) {
            throw new BusinessException('Bộ xử lý webhook chưa sẵn sàng.', 503, 'unavailable');
        }

        ptHook($gatewayHookName);
    }
}
