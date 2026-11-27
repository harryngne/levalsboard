<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán QR động từng đơn qua payOS (Casso Việt Nam).
 */
class PayOsPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'payos';
    }

    public function name(): string
    {
        return 'payOS (VietQR tự động)';
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_payos_client') !== ''
            && $this->cfg('pt_payos_key') !== ''
            && $this->cfg('pt_payos_checksum') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_payos') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_payos_client' => ['label' => 'Client ID payOS', 'type' => 'input', 'required' => true],
            'pt_payos_key' => ['label' => 'API Key payOS', 'type' => 'password', 'required' => true],
            'pt_payos_checksum' => ['label' => 'Checksum Key payOS', 'type' => 'password', 'required' => true],
        ];
    }

    /**
     * Khởi tạo liên kết thanh toán payOS.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptGatewayCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán payOS.', 503, 'unavailable');
        }

        [$url, $extId] = ptGatewayCreate('payos', $t, $t['sub']);

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Kiểm tra chữ ký HMAC-SHA256 của webhook payOS và trả mã đơn hàng khi giao dịch thành công (`code = 00`).
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $checksum = $this->cfg('pt_payos_checksum');
        if ($checksum === '' || !is_array($p['data'] ?? null) || !is_string($p['signature'] ?? null)) {
            return false;
        }

        $expected = function_exists('ptPayosSign')
            ? ptPayosSign($p['data'])
            : $this->signData($p['data'], $checksum);

        if (!hash_equals($expected, strtolower($p['signature']))) {
            return false;
        }

        $data = $p['data'];
        if ((string) ($data['code'] ?? $p['code'] ?? '') !== '00') {
            return false;
        }

        $tradeNo = (string) ($data['description'] ?? $data['orderCode'] ?? '');
        if ($tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => (string) ($data['reference'] ?? $data['orderCode'] ?? ''),
        ];
    }

    /**
     * Tạo chữ ký HMAC-SHA256 từ mảng dữ liệu theo đặc tả SDK payOS chính thức.
     *
     * @param array<string, mixed> $data
     */
    private function signData(array $data, string $checksumKey): string
    {
        ksort($data);
        $pairs = [];
        foreach ($data as $k => $v) {
            if (is_array($v)) {
                $v = array_is_list($v)
                    ? json_encode(array_map(static function (mixed $item): mixed {
                        if (is_array($item)) {
                            ksort($item);
                        }

                        return $item;
                    }, $v), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : '[object Object]';
            } elseif ($v === null || $v === 'undefined' || $v === 'null') {
                $v = '';
            } elseif (is_bool($v)) {
                $v = $v ? 'true' : 'false';
            }
            $pairs[] = $k . '=' . $v;
        }

        return hash_hmac('sha256', implode('&', $pairs), $checksumKey);
    }
}
