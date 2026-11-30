<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán MoMo (Việt Nam) — captureWallet, chuyển khách sang payUrl, xác nhận qua IPN (HMAC secretKey).
 */
class MomoPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'momo';
    }

    public function name(): string
    {
        return 'MoMo';
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_momo_partner') !== ''
            && $this->cfg('pt_momo_accesskey') !== ''
            && $this->cfg('pt_momo_secretkey') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_momo') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_momo_partner' => ['label' => 'Partner Code MoMo', 'type' => 'input', 'required' => true],
            'pt_momo_accesskey' => ['label' => 'Access Key', 'type' => 'password', 'required' => true],
            'pt_momo_secretkey' => ['label' => 'Secret Key', 'type' => 'password', 'required' => true],
            'pt_momo_env' => ['label' => 'Môi trường', 'type' => 'select', 'options' => ['prod' => 'Production', 'sandbox' => 'Sandbox'], 'default' => 'prod'],
        ];
    }

    /**
     * Khởi tạo đơn MoMo, trả về payUrl để chuyển hướng khách.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptGatewayCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán MoMo.', 503, 'unavailable');
        }

        [$url, $extId] = ptGatewayCreate('momo', $t, $t['sub'] ?? '');

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Xác thực IPN MoMo: chữ ký HMAC-SHA256(secretKey) trên chuỗi khoá cố định; resultCode 0 = thành công.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $sec = $this->cfg('pt_momo_secretkey');
        $akey = $this->cfg('pt_momo_accesskey');
        if ($sec === '' || !is_string($p['signature'] ?? null)) {
            return false;
        }
        $raw = 'accessKey=' . $akey
            . '&amount=' . (string) ($p['amount'] ?? '')
            . '&extraData=' . (string) ($p['extraData'] ?? '')
            . '&message=' . (string) ($p['message'] ?? '')
            . '&orderId=' . (string) ($p['orderId'] ?? '')
            . '&orderInfo=' . (string) ($p['orderInfo'] ?? '')
            . '&orderType=' . (string) ($p['orderType'] ?? '')
            . '&partnerCode=' . (string) ($p['partnerCode'] ?? '')
            . '&payType=' . (string) ($p['payType'] ?? '')
            . '&requestId=' . (string) ($p['requestId'] ?? '')
            . '&responseTime=' . (string) ($p['responseTime'] ?? '')
            . '&resultCode=' . (string) ($p['resultCode'] ?? '')
            . '&transId=' . (string) ($p['transId'] ?? '');
        if (!hash_equals(hash_hmac('sha256', $raw, $sec), (string) $p['signature'])) {
            return false;
        }
        if ((int) ($p['resultCode'] ?? -1) !== 0) {
            return false;
        }

        return [
            'trade_no' => (string) ($p['orderId'] ?? ''),
            'callback_no' => (string) ($p['transId'] ?? ''),
        ];
    }
}
