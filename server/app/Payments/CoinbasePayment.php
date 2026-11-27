<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán tiền mã hoá qua Coinbase Commerce.
 */
class CoinbasePayment extends AbstractGateway
{
    public function code(): string
    {
        return 'coinbase';
    }

    public function name(): string
    {
        return 'Coinbase Commerce';
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_cb_key') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_coinbase') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_cb_key' => ['label' => 'Coinbase Commerce API Key', 'type' => 'password', 'required' => true],
            'pt_cb_secret' => ['label' => 'Webhook Shared Secret', 'type' => 'password', 'required' => true],
        ];
    }

    /**
     * Tạo phiên thanh toán Charge trên Coinbase Commerce.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptGatewayCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán Coinbase.', 503, 'unavailable');
        }

        [$url, $extId] = ptGatewayCreate('coinbase', $t, $t['sub']);

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Kiểm tra chữ ký `X-CC-Webhook-Signature` bằng HMAC-SHA256 trên thân yêu cầu thô.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $raw = $this->rawBody($params);
        $secret = $this->cfg('pt_cb_secret');
        $sig = $this->headerValue('HTTP_X_CC_WEBHOOK_SIGNATURE', $p);

        if ($secret === '' || $sig === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), $sig)) {
            return false;
        }

        $event = is_array($p['event'] ?? null) ? $p['event'] : [];
        if (!in_array($event['type'] ?? '', ['charge:confirmed', 'charge:resolved'], true)) {
            return false;
        }

        $tradeNo = (string) ($event['data']['metadata']['code'] ?? '');
        if ($tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => (string) ($event['data']['code'] ?? $event['id'] ?? ''),
        ];
    }
}
