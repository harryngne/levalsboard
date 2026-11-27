<?php

declare(strict_types=1);

namespace Plugin\Epay;

use App\Contracts\PaymentInterface;
use App\Services\Plugin\AbstractPlugin;
use InvalidArgumentException;

/**
 * Plugin cổng thanh toán EPay (易支付) tương thích Xboard:
 *  - Triển khai \App\Contracts\PaymentInterface (form, pay, notify)
 *  - Đăng ký vào bộ lọc `available_payment_methods`
 *  - Ký và đối chiếu chữ ký MD5 hằng thời gian (`hash_equals`).
 */
class Plugin extends AbstractPlugin implements PaymentInterface
{
    /**
     * Đăng ký EPay vào danh sách các cổng thanh toán khả dụng khi cấu hình đã đầy đủ.
     */
    public function boot(): void
    {
        $this->filter('available_payment_methods', function (array $methods): array {
            if ($this->isConfigured() && !in_array('epay', $methods, true)) {
                $methods[] = 'epay';
            }
            return $methods;
        });
    }

    /**
     * Kiểm tra cổng EPay đã được điền đủ URL, PID và Key hay chưa.
     */
    public function isConfigured(): bool
    {
        return $this->resolveApiUrl() !== ''
            && $this->resolvePid() !== ''
            && $this->resolveKey() !== '';
    }

    /**
     * Khai báo biểu mẫu cấu hình cổng thanh toán theo chuẩn PaymentInterface của Xboard.
     *
     * @return array<string, mixed>
     */
    public function form(): array
    {
        return [
            'url' => [
                'label' => 'Địa chỉ cổng EPay (API URL)',
                'description' => 'Ví dụ: https://pay.example.com',
                'type' => 'input',
            ],
            'pid' => [
                'label' => 'Merchant ID (PID)',
                'description' => 'Mã định danh thương nhân trên EPay',
                'type' => 'input',
            ],
            'key' => [
                'label' => 'Merchant Key',
                'description' => 'Khoá bí mật dùng để ký MD5',
                'type' => 'input',
            ],
            'payment_type' => [
                'label' => 'Kênh thanh toán mặc định',
                'description' => 'alipay / wxpay / qqpay / usdt',
                'type' => 'input',
            ],
        ];
    }

    /**
     * Tạo liên kết chuyển hướng thanh toán EPay có chữ ký MD5 cho đơn hàng.
     *
     * @param mixed $order Mảng hoặc đối tượng thông tin đơn hàng
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $apiUrl = $this->resolveApiUrl();
        $pid = $this->resolvePid();
        $key = $this->resolveKey();

        if ($apiUrl === '' || $pid === '' || $key === '') {
            throw new InvalidArgumentException('Cổng thanh toán EPay chưa được cấu hình đầy đủ (thiếu URL, PID hoặc Key).');
        }

        $tradeNo = (string)(data_get($order, 'trade_no') ?? data_get($order, 'code') ?? '');
        if ($tradeNo === '') {
            throw new InvalidArgumentException('Đơn hàng thiếu mã giao dịch (trade_no).');
        }

        $rawAmount = (int)(data_get($order, 'total_amount') ?? data_get($order, 'amount') ?? 0);
        $decimals = 2;
        if (function_exists('ptCur') && defined('PT_DEC')) {
            $cur = ptCur();
            $decimals = PT_DEC[$cur] ?? 2;
        }

        $rate = max(0.000001, (float)$this->getConfig('exchange_rate', 1));
        $majorAmount = ($rawAmount / (10 ** $decimals)) / $rate;
        $money = number_format(max(0.01, round($majorAmount, 2)), 2, '.', '');

        $notifyUrl = (string)(data_get($order, 'notify_url') ?? (function_exists('ptHookUrl') ? ptHookUrl('epay') : url('/api/pt/hook/epay')));
        $returnUrl = (string)(data_get($order, 'return_url') ?? (function_exists('ptUrl') ? ptUrl('wallet?paid=' . $tradeNo) : url('/')));
        $type = (string)(data_get($order, 'type') ?? $this->getConfig('payment_type', 'alipay') ?: 'alipay');
        $name = (string)(data_get($order, 'name') ?? ('Topup ' . $tradeNo));

        $params = [
            'pid' => $pid,
            'type' => $type,
            'out_trade_no' => $tradeNo,
            'notify_url' => $notifyUrl,
            'return_url' => $returnUrl,
            'name' => $name,
            'money' => $money,
        ];

        $params['sign'] = $this->computeSign($params, $key);
        $params['sign_type'] = 'MD5';

        return [
            'type' => 1, // 1 = chuyển hướng trình duyệt (redirect URL) theo chuẩn Xboard
            'data' => rtrim($apiUrl, '/') . '/submit.php?' . http_build_query($params),
        ];
    }

    /**
     * Xác thực chữ ký MD5 và trạng thái giao dịch từ callback EPay gửi về.
     *
     * @param mixed $params Mảng tham số query/body từ EPay
     * @return array<string, mixed>|false
     */
    public function notify($params): array|false
    {
        if (!is_array($params)) {
            return false;
        }

        $key = $this->resolveKey();
        $expectedPid = $this->resolvePid();
        if ($key === '') {
            return false;
        }

        $incomingSign = strtolower(trim((string)($params['sign'] ?? '')));
        if ($incomingSign === '') {
            return false;
        }

        if ($expectedPid !== '' && isset($params['pid']) && (string)$params['pid'] !== $expectedPid) {
            return false;
        }

        $calculatedSign = $this->computeSign($params, $key);
        if (!hash_equals($calculatedSign, $incomingSign)) {
            return false;
        }

        $tradeStatus = (string)($params['trade_status'] ?? '');
        if ($tradeStatus !== '' && $tradeStatus !== 'TRADE_SUCCESS') {
            return false;
        }

        $outTradeNo = (string)($params['out_trade_no'] ?? '');
        $callbackNo = (string)($params['trade_no'] ?? $outTradeNo);
        if ($outTradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $outTradeNo,
            'callback_no' => $callbackNo,
            'money' => (float)($params['money'] ?? 0),
        ];
    }

    /**
     * Tạo chữ ký MD5 chuẩn EPay: loại bỏ sign/sign_type và giá trị rỗng, sắp xếp ksort rồi băm kèm khoá bí mật.
     *
     * @param array<string, mixed> $params
     */
    public function computeSign(array $params, string $secretKey): string
    {
        unset($params['sign'], $params['sign_type']);
        $filtered = [];
        foreach ($params as $k => $v) {
            if ($v === '' || $v === null || is_array($v)) {
                continue;
            }
            $filtered[(string)$k] = (string)$v;
        }
        ksort($filtered);

        $pairs = [];
        foreach ($filtered as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }

        return md5(implode('&', $pairs) . $secretKey);
    }

    /**
     * Lấy URL cổng EPay (ưu tiên cấu hình plugin, dự phòng sang cài đặt cổng khách cũ nếu có).
     */
    protected function resolveApiUrl(): string
    {
        $val = trim((string)$this->getConfig('url', ''));
        if ($val !== '') {
            return $val;
        }
        return function_exists('ptCfg') ? trim((string)ptCfg('pt_epay_url')) : '';
    }

    /**
     * Lấy PID thương nhân EPay.
     */
    protected function resolvePid(): string
    {
        $val = trim((string)$this->getConfig('pid', ''));
        if ($val !== '') {
            return $val;
        }
        return function_exists('ptCfg') ? trim((string)ptCfg('pt_epay_pid')) : '';
    }

    /**
     * Lấy khoá bí mật ký MD5 của EPay.
     */
    protected function resolveKey(): string
    {
        $val = trim((string)$this->getConfig('key', ''));
        if ($val !== '') {
            return $val;
        }
        return function_exists('ptCfg') ? trim((string)ptCfg('pt_epay_key')) : '';
    }
}
