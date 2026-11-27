<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán thẻ quốc tế, Apple Pay và Google Pay qua Stripe Checkout.
 */
class StripePayment extends AbstractGateway
{
    public function code(): string
    {
        return 'stripe';
    }

    public function name(): string
    {
        return 'Stripe (Thẻ quốc tế / Apple Pay / Google Pay)';
    }

    /**
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return ['wallet'];
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_stripe_sk') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_stripe') === '1' || $this->cfg('pt_pay_wallet') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_stripe_sk' => ['label' => 'Stripe Secret Key (sk_live_...)', 'type' => 'password', 'required' => true],
            'pt_stripe_whsec' => ['label' => 'Webhook Signing Secret (whsec_...)', 'type' => 'password', 'required' => true],
            'pt_pay_wallet' => ['label' => 'Bật nút Apple Pay / Google Pay riêng', 'type' => 'switch', 'required' => false],
        ];
    }

    /**
     * Tạo phiên thanh toán Stripe Checkout Session.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        $secretKey = $this->cfg('pt_stripe_sk');
        if ($secretKey === '' || !function_exists('ptHttp')) {
            throw new BusinessException('Cổng Stripe chưa được cấu hình khoá bí mật.', 502, 'bad_gateway');
        }

        $currency = strtolower(function_exists('ptCur') ? ptCur() : 'usd');
        $title = function_exists('ptTitle') ? ptTitle() : 'Levals VPN';
        $successUrl = function_exists('ptUrl') ? ptUrl('wallet?paid=' . $t['code']) : url('/');
        $cancelUrl = function_exists('ptUrl') ? ptUrl('wallet') : url('/');

        $payload = [
            'mode' => 'payment',
            'locale' => 'auto',
            'client_reference_id' => $t['code'],
            'metadata' => ['code' => $t['code']],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $t['amount'],
                    'product_data' => ['name' => 'Nạp ví ' . $title . ' (' . $t['code'] . ')'],
                ],
            ]],
        ];

        if (!empty($t['email']) && is_string($t['email'])) {
            $payload['customer_email'] = $t['email'];
        }

        [$status, , $json] = ptHttp(
            'https://api.stripe.com/v1/checkout/sessions',
            'POST',
            http_build_query($payload),
            ['Content-Type: application/x-www-form-urlencoded'],
            15,
            $secretKey . ':'
        );

        if ($status >= 300 || empty($json['url'])) {
            $reason = (string) ($json['error']['message'] ?? $status);
            throw new BusinessException("Không tạo được phiên thanh toán Stripe ({$reason}).", 502, 'bad_gateway');
        }

        $url = (string) $json['url'];
        $extId = (string) ($json['id'] ?? '');

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Xác thực tiêu đề `Stripe-Signature` bằng HMAC-SHA256 chống giả mạo và phát lại.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $raw = $this->rawBody($params);
        $whSecret = $this->cfg('pt_stripe_whsec');
        $sigHeader = $this->headerValue('HTTP_STRIPE_SIGNATURE', $p);

        if ($whSecret === '' || $sigHeader === '') {
            return false;
        }

        $parts = [];
        foreach (explode(',', $sigHeader) as $segment) {
            [$k, $v] = array_pad(explode('=', trim($segment), 2), 2, '');
            $parts[$k][] = $v;
        }

        $timestamp = (int) ($parts['t'][0] ?? 0);
        if ($timestamp <= 0 || abs(time() - $timestamp) > 600) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp . '.' . $raw, $whSecret);
        $matched = false;
        foreach ($parts['v1'] ?? [] as $candidate) {
            if (hash_equals($expected, (string) $candidate)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            return false;
        }

        $eventType = (string) ($p['type'] ?? '');
        $obj = is_array($p['data']['object'] ?? null) ? $p['data']['object'] : [];
        if (
            !in_array($eventType, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)
            || ($obj['payment_status'] ?? '') !== 'paid'
        ) {
            return false;
        }

        $tradeNo = (string) ($obj['client_reference_id'] ?? $obj['metadata']['code'] ?? '');
        if ($tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => (string) ($obj['id'] ?? ''),
        ];
    }
}
