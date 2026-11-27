<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán EPay / 易支付 (Alipay, WeChat Pay, USDT...) tương thích chuẩn Xboard.
 */
class EpayPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'epay';
    }

    public function name(): string
    {
        return 'EPay (Alipay / WeChat Pay)';
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_epay_url') !== ''
            && $this->cfg('pt_epay_pid') !== ''
            && $this->cfg('pt_epay_key') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_epay') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_epay_url' => ['label' => 'Địa chỉ cổng EPay (https://...)', 'type' => 'input', 'required' => true],
            'pt_epay_pid' => ['label' => 'Merchant PID', 'type' => 'input', 'required' => true],
            'pt_epay_key' => ['label' => 'Merchant Key', 'type' => 'password', 'required' => true],
            'pt_epay_types' => ['label' => 'Phương thức con (alipay,wxpay)', 'type' => 'input', 'required' => false],
            'pt_epay_rate' => ['label' => 'Tỷ giá quy đổi sang CNY', 'type' => 'input', 'required' => false],
        ];
    }

    /**
     * Sinh đường dẫn chuyển hướng thanh toán `/submit.php` có ký MD5 của EPay.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptGatewayCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán EPay.', 503, 'unavailable');
        }

        [$url, $extId] = ptGatewayCreate('epay', $t, $t['sub']);

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Xác thực chữ ký tham số MD5 và trạng thái `TRADE_SUCCESS` từ callback EPay.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        unset($p['gw'], $p['__raw'], $p['__headers']);

        $key = $this->cfg('pt_epay_key');
        $pid = $this->cfg('pt_epay_pid');
        $sign = strtolower((string) ($p['sign'] ?? ''));

        if ($key === '' || $pid === '' || $sign === '' || (string) ($p['pid'] ?? '') !== $pid) {
            return false;
        }

        $expected = $this->computeSign($p, $key);
        if (!hash_equals($expected, $sign)) {
            return false;
        }

        if (($p['trade_status'] ?? '') !== 'TRADE_SUCCESS') {
            return false;
        }

        $tradeNo = (string) ($p['out_trade_no'] ?? '');
        if ($tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => (string) ($p['trade_no'] ?? $tradeNo),
        ];
    }

    /**
     * Ký MD5 các tham số đã sắp xếp theo chuẩn EPay.
     *
     * @param array<string, mixed> $params
     */
    private function computeSign(array $params, string $key): string
    {
        unset($params['sign'], $params['sign_type']);
        $filtered = array_filter($params, static fn (mixed $v): bool => $v !== '' && $v !== null);
        ksort($filtered);

        return md5(urldecode(http_build_query($filtered)) . $key);
    }
}
