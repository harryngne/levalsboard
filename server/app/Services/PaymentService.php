<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\PaymentInterface;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;
use Throwable;

/**
 * Dịch vụ cổng thanh toán hợp nhất:
 *  - Kết nối các lớp trình điều khiển trong `App\Payments\*` và các plugin loại `payment` triển khai `PaymentInterface`
 *  - Cho phép mở rộng danh sách phương thức qua bộ lọc `HookManager::filter('available_payment_methods', ...)`
 *  - Giữ tương thích ngược 100% với hệ thống nạp tiền cổng khách (`ptMethods`, `ptGatewayCreate`).
 */
class PaymentService
{
    public function __construct(
        protected PluginManager $pluginManager,
    ) {
    }

    /**
     * Trả về danh sách các mã phương thức thanh toán đang bật (đã đi qua bộ lọc `available_payment_methods`).
     *
     * @return array<int, string>
     */
    public function getAvailableMethods(): array
    {
        $methods = function_exists('ptMethods') ? ptMethods() : [];
        $filtered = HookManager::filter('available_payment_methods', $methods);
        if (!is_array($filtered)) {
            return $methods;
        }
        return array_values(array_unique(array_filter(array_map('strval', $filtered))));
    }

    /**
     * Quét tất cả lớp trình điều khiển thanh toán khả dụng trong `app/Payments` và plugin đang bật.
     *
     * @return array<string, class-string>
     */
    public function discoverDrivers(): array
    {
        $drivers = [];

        // 1. Quét thư mục app/Payments/*.php (nếu có)
        $paymentsDir = app_path('Payments');
        if (is_dir($paymentsDir)) {
            foreach (glob($paymentsDir . '/*.php') ?: [] as $file) {
                $base = basename($file, '.php');
                $class = 'App\\Payments\\' . $base;
                if (!class_exists($class)) {
                    continue;
                }
                $ref = new ReflectionClass($class);
                if ($ref->isAbstract() || $ref->isInterface()) {
                    continue;
                }
                if (interface_exists(PaymentInterface::class) && !$ref->implementsInterface(PaymentInterface::class)) {
                    continue;
                }
                $drivers[Str::snake($base)] = $class;
            }
        }

        // 2. Bổ sung các plugin thanh toán đang hoạt động triển khai PaymentInterface
        foreach ($this->pluginManager->getBootedPlugins() as $code => $plugin) {
            if ($plugin instanceof PaymentInterface) {
                $drivers[$code] = get_class($plugin);
            }
        }

        return $drivers;
    }

    /**
     * Khởi tạo đối tượng cổng thanh toán theo tên phương thức và cấu hình đi kèm.
     *
     * @param array<string, mixed> $config
     */
    public function makeDriver(string $method, array $config = []): PaymentInterface
    {
        $normalized = strtolower(trim($method));

        // Ưu tiên plugin thanh toán đang chạy (đã nạp sẵn cấu hình từ v2_plugins)
        $booted = $this->pluginManager->getBootedPlugin($normalized);
        if ($booted instanceof PaymentInterface) {
            if (!empty($config)) {
                $booted->setConfig(array_replace($booted->getConfig(), $config));
            }
            return $booted;
        }

        // Tìm trong bảng đăng ký config/payments.php và thư mục App\Payments\{Studly}
        $studly = Str::studly($normalized);
        $configured = config('payments.gateways.' . $normalized);
        $candidates = array_values(array_filter([
            is_string($configured) ? $configured : null,
            'App\\Payments\\' . $studly,
            'App\\Payments\\' . $studly . 'Payment',
            'Plugin\\' . $studly . '\\Plugin',
        ]));

        foreach ($candidates as $class) {
            if (!class_exists($class)) {
                continue;
            }
            $ref = new ReflectionClass($class);
            if ($ref->isAbstract() || !$ref->implementsInterface(PaymentInterface::class)) {
                continue;
            }
            $ctor = $ref->getConstructor();
            if ($ctor === null || $ctor->getNumberOfRequiredParameters() === 0) {
                $instance = $ref->newInstance();
                if (method_exists($instance, 'setConfig') && !empty($config)) {
                    $instance->setConfig($config);
                }
                return $instance;
            }
            $firstParam = $ctor->getParameters()[0] ?? null;
            if ($firstParam && $firstParam->getType()?->getName() === 'string') {
                $instance = $ref->newInstance($normalized);
                if (method_exists($instance, 'setConfig') && !empty($config)) {
                    $instance->setConfig($config);
                }
                return $instance;
            }
            return $ref->newInstance($config);
        }

        throw new InvalidArgumentException("Không tìm thấy trình điều khiển cổng thanh toán '{$method}'.");
    }

    /**
     * Lấy lược đồ biểu mẫu cấu hình của một cổng thanh toán.
     *
     * @return array<string, mixed>
     */
    public function form(string $method): array
    {
        return $this->makeDriver($method)->form();
    }

    /**
     * Khởi tạo giao dịch thanh toán cho đơn hàng qua trình điều khiển `PaymentInterface` hoặc hàm `ptGatewayCreate`.
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function pay(string $method, array $order, array $config = []): array
    {
        HookManager::call('payment.create.before', $method, $order);

        try {
            $driver = $this->makeDriver($method, $config);
            $result = $driver->pay($order);
            HookManager::call('payment.create.after', $method, $order, $result);
            return $result;
        } catch (InvalidArgumentException $e) {
            if (function_exists('ptGatewayCreate')) {
                [$url, $extId] = ptGatewayCreate($method, $order, (string)($order['sub'] ?? ''));
                return [
                    'type' => 1,
                    'data' => $url,
                    'ext_id' => $extId,
                ];
            }
            throw $e;
        }
    }

    /**
     * Xác thực dữ liệu callback/webhook từ cổng thanh toán và phát sự kiện `order.paid.after` khi hợp lệ.
     *
     * @param array<string, mixed> $params
     * @param array<string, mixed> $config
     * @return array<string, mixed>|false
     */
    public function notify(string $method, array $params, array $config = []): array|false
    {
        try {
            $driver = $this->makeDriver($method, $config);
            $verified = $driver->notify($params);
            if (!is_array($verified) || empty($verified['trade_no'])) {
                return false;
            }
            HookManager::call('payment.notify.verified', $method, $verified, $params);
            return $verified;
        } catch (Throwable) {
            return false;
        }
    }
}
