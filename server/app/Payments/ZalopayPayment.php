<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán ZaloPay (Việt Nam) — tạo đơn v2, chuyển khách sang order_url, xác nhận qua callback (HMAC key2).
 */
class ZalopayPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'zalopay';
    }

    public function name(): string
    {
        return 'ZaloPay';
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_zalopay_appid') !== ''
            && $this->cfg('pt_zalopay_key1') !== ''
            && $this->cfg('pt_zalopay_key2') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_zalopay') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_zalopay_appid' => ['label' => 'App ID ZaloPay', 'type' => 'input', 'required' => true],
            'pt_zalopay_key1' => ['label' => 'Key1 (tạo đơn)', 'type' => 'password', 'required' => true],
            'pt_zalopay_key2' => ['label' => 'Key2 (callback)', 'type' => 'password', 'required' => true],
            'pt_zalopay_env' => ['label' => 'Môi trường', 'type' => 'select', 'options' => ['prod' => 'Production', 'sandbox' => 'Sandbox'], 'default' => 'prod'],
        ];
    }

    /**
     * Khởi tạo đơn ZaloPay, trả về order_url để chuyển hướng khách.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptGatewayCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán ZaloPay.', 503, 'unavailable');
        }

        [$url, $extId] = ptGatewayCreate('zalopay', $t, $t['sub'] ?? '');

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Xác thực callback ZaloPay: body {data, mac}, mac = HMAC-SHA256(key2, data), return_code 1 = thành công.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $key2 = $this->cfg('pt_zalopay_key2');
        if ($key2 === '' || !is_string($p['data'] ?? null) || !is_string($p['mac'] ?? null)) {
            return false;
        }
        if (!hash_equals(hash_hmac('sha256', $p['data'], $key2), (string) $p['mac'])) {
            return false;
        }
        $d = json_decode((string) $p['data'], true);
        $tradeNo = is_array($d) ? (string) ($d['app_trans_id'] ?? '') : '';
        if ($tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => is_array($d) ? (string) ($d['zp_trans_id'] ?? '') : '',
        ];
    }
}
