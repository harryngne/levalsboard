<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán tiền mã hoá tự chủ qua BTCPay Server (Greenfield API).
 */
class BtcpayPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'btcpay';
    }

    public function name(): string
    {
        return 'BTCPay Server';
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_btcpay_url') !== ''
            && $this->cfg('pt_btcpay_store') !== ''
            && $this->cfg('pt_btcpay_key') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_btcpay') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_btcpay_url' => ['label' => 'Địa chỉ máy chủ BTCPay (https://...)', 'type' => 'input', 'required' => true],
            'pt_btcpay_store' => ['label' => 'Store ID BTCPay', 'type' => 'input', 'required' => true],
            'pt_btcpay_key' => ['label' => 'Greenfield API Key', 'type' => 'password', 'required' => true],
            'pt_btcpay_whsec' => ['label' => 'Webhook Secret', 'type' => 'password', 'required' => true],
        ];
    }

    /**
     * Tạo hoá đơn trên BTCPay Server.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptGatewayCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán BTCPay.', 503, 'unavailable');
        }

        [$url, $extId] = ptGatewayCreate('btcpay', $t, $t['sub']);

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Kiểm tra chữ ký `BTCPay-Sig` và truy vấn ngược API Greenfield để xác minh trạng thái `Settled`.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $raw = $this->rawBody($params);
        $secret = $this->cfg('pt_btcpay_whsec');
        $sig = $this->headerValue('HTTP_BTCPAY_SIG', $p);

        if ($secret === '' || $sig === '' || !hash_equals('sha256=' . hash_hmac('sha256', $raw, $secret), $sig)) {
            return false;
        }

        $invoiceId = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($p['invoiceId'] ?? '')) ?? '';
        $eventType = (string) ($p['type'] ?? '');
        if ($invoiceId === '' || !in_array($eventType, ['InvoiceSettled', 'InvoicePaymentSettled', 'InvoiceReceivedPayment'], true)) {
            return false;
        }

        if (!function_exists('ptHttp')) {
            return false;
        }

        $base = rtrim($this->cfg('pt_btcpay_url'), '/') . '/';
        $store = rawurlencode($this->cfg('pt_btcpay_store'));
        [$status, , $detail] = ptHttp(
            "{$base}api/v1/stores/{$store}/invoices/{$invoiceId}",
            'GET',
            null,
            ['Authorization: token ' . $this->cfg('pt_btcpay_key')],
            15
        );

        $tradeNo = (string) ($detail['metadata']['orderId'] ?? '');
        if ($status !== 200 || ($detail['status'] ?? '') !== 'Settled' || $tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => $invoiceId,
        ];
    }
}
