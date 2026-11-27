<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán tiền mã hoá qua CoinPayments (IPN HMAC-SHA512).
 */
class CoinPaymentsPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'coinpayments';
    }

    public function name(): string
    {
        return 'CoinPayments';
    }

    /**
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return ['coinpay'];
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_cp_merchant') !== '' && $this->cfg('pt_cp_ipn') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_coinpay') === '1' || $this->cfg('pt_pay_coinpayments') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_cp_merchant' => ['label' => 'Merchant ID CoinPayments', 'type' => 'input', 'required' => true],
            'pt_cp_ipn' => ['label' => 'IPN Secret CoinPayments', 'type' => 'password', 'required' => true],
        ];
    }

    /**
     * Khởi tạo đường dẫn thanh toán CoinPayments `_pay_simple`.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptGatewayCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán CoinPayments.', 503, 'unavailable');
        }

        [$url, $extId] = ptGatewayCreate('coinpay', $t, $t['sub']);

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Kiểm tra chữ ký IPN `HMAC` (SHA-512), mã Merchant và trạng thái hoàn tất (`status >= 100` hoặc `status === 2`).
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $raw = $this->rawBody($params);
        $ipnSecret = $this->cfg('pt_cp_ipn');
        $merchant = $this->cfg('pt_cp_merchant');
        $hmac = strtolower($this->headerValue('HTTP_HMAC', $p));

        if ($ipnSecret === '' || $merchant === '' || $hmac === '') {
            return false;
        }

        if (!hash_equals(hash_hmac('sha512', $raw, $ipnSecret), $hmac)) {
            return false;
        }

        if ((string) ($p['merchant'] ?? '') !== $merchant) {
            return false;
        }

        $status = (int) ($p['status'] ?? 0);
        if ($status < 100 && $status !== 2) {
            return false;
        }

        $tradeNo = (string) ($p['item_number'] ?? '');
        if ($tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => (string) ($p['txn_id'] ?? ''),
        ];
    }
}
