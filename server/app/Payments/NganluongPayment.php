<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán Ngân Lượng (Việt Nam) — Checkout nâng cao v3.1 (SetExpressCheckout → checkout_url),
 * xác minh giao dịch bằng GetTransactionDetail khi khách quay về (không có webhook ký riêng).
 */
class NganluongPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'nganluong';
    }

    public function name(): string
    {
        return 'Ngân Lượng';
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_nl_merchant') !== ''
            && $this->cfg('pt_nl_pass') !== ''
            && $this->cfg('pt_nl_email') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_nganluong') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_nl_merchant' => ['label' => 'Merchant ID', 'type' => 'input', 'required' => true],
            'pt_nl_pass' => ['label' => 'Merchant Password', 'type' => 'password', 'required' => true],
            'pt_nl_email' => ['label' => 'Email nhận tiền (receiver_email)', 'type' => 'input', 'required' => true],
            'pt_nl_env' => ['label' => 'Môi trường', 'type' => 'select', 'options' => ['prod' => 'Production', 'sandbox' => 'Sandbox'], 'default' => 'prod'],
        ];
    }

    /**
     * Khởi tạo đơn Ngân Lượng, trả về checkout_url để chuyển hướng khách.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptGatewayCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán Ngân Lượng.', 503, 'unavailable');
        }

        [$url, $extId] = ptGatewayCreate('nganluong', $t, $t['sub'] ?? '');

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Xác minh giao dịch Ngân Lượng bằng GetTransactionDetail (token lấy từ URL trả về).
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $token = preg_replace('/[^A-Za-z0-9]/', '', (string) ($p['token'] ?? ''));
        if ($token === '' || !function_exists('ptNlBase')) {
            return false;
        }
        [$st, $raw] = ptHttp(ptNlBase(), 'POST', http_build_query([
            'merchant_id' => $this->cfg('pt_nl_merchant'),
            'merchant_password' => md5($this->cfg('pt_nl_pass')),
            'version' => '3.1',
            'function' => 'GetTransactionDetail',
            'token' => $token,
        ]), ['Content-Type: application/x-www-form-urlencoded'], 20);
        $xml = @simplexml_load_string((string) $raw);
        if (!$xml || (string) $xml->error_code !== '00' || (string) $xml->transaction_status !== '00') {
            return false;
        }

        return [
            'trade_no' => (string) $xml->order_code,
            'callback_no' => (string) ($xml->transaction_id ?? $token),
        ];
    }
}
