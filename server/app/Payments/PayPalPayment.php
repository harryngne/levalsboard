<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán quốc tế PayPal Orders v2 (tự động thu tiền CAPTURE khi khách hoàn tất).
 */
class PayPalPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'paypal';
    }

    public function name(): string
    {
        return 'PayPal';
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_pp_id') !== '' && $this->cfg('pt_pp_secret') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_paypal') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_pp_id' => ['label' => 'PayPal Client ID', 'type' => 'input', 'required' => true],
            'pt_pp_secret' => ['label' => 'PayPal Client Secret', 'type' => 'password', 'required' => true],
            'pt_pp_mode' => [
                'label' => 'Môi trường PayPal',
                'type' => 'select',
                'options' => ['live' => 'Chính thức (Live)', 'sandbox' => 'Thử nghiệm (Sandbox)'],
                'required' => true,
            ],
        ];
    }

    /**
     * Khởi tạo đơn hàng trên PayPal và trả liên kết phê duyệt thanh toán.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptGatewayCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán PayPal.', 503, 'unavailable');
        }

        [$url, $extId] = ptGatewayCreate('paypal', $t, $t['sub']);

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Thu tiền (capture) đơn PayPal khi khách quay về từ liên kết phê duyệt.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $orderId = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) ($p['token'] ?? $p['order_id'] ?? ''))) ?? '';
        if ($orderId === '' || !function_exists('ptHttp') || !function_exists('ptPaypalToken') || !function_exists('ptPaypalBase')) {
            return false;
        }

        [$status, , $json] = ptHttp(
            ptPaypalBase() . '/v2/checkout/orders/' . $orderId . '/capture',
            'POST',
            '{}',
            ['Content-Type: application/json', 'Authorization: Bearer ' . ptPaypalToken()],
            20
        );

        if ($status >= 300 || ($json['status'] ?? '') !== 'COMPLETED') {
            return false;
        }

        $unit = is_array($json['purchase_units'][0] ?? null) ? $json['purchase_units'][0] : [];
        $capture = is_array($unit['payments']['captures'][0] ?? null) ? $unit['payments']['captures'][0] : [];
        if (($capture['status'] ?? '') !== 'COMPLETED') {
            return false;
        }

        $tradeNo = (string) ($unit['reference_id'] ?? $capture['custom_id'] ?? $unit['custom_id'] ?? '');
        if ($tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => (string) ($capture['id'] ?? $orderId),
        ];
    }
}
