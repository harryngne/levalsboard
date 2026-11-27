<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;

/**
 * Cổng thanh toán tiền mã hoá tự động qua NOWPayments (USDT, BTC, ETH, LTC, TRX...).
 */
class NowPaymentsPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'nowpayments';
    }

    public function name(): string
    {
        return 'NOWPayments (Crypto / USDT)';
    }

    /**
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return ['crypto'];
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_np_key') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_crypto') === '1' || $this->cfg('pt_pay_nowpayments') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_np_key' => ['label' => 'NOWPayments API Key', 'type' => 'password', 'required' => true],
            'pt_np_ipn' => ['label' => 'IPN Secret Key (xác thực webhook)', 'type' => 'password', 'required' => true],
            'pt_usd_rate' => ['label' => 'Tỷ giá quy đổi VND/USD dự phòng', 'type' => 'input', 'required' => false],
        ];
    }

    /**
     * Tạo hoá đơn thanh toán tiền mã hoá trên NOWPayments.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        $apiKey = $this->cfg('pt_np_key');
        if ($apiKey === '' || !function_exists('ptHttp')) {
            throw new BusinessException('Cổng NOWPayments chưa được cấu hình API Key.', 502, 'bad_gateway');
        }

        $cur = function_exists('ptCur') ? ptCur() : 'USD';
        $usdAmount = function_exists('ptUsd') ? ptUsd($t['amount']) : round($t['amount'] / 100, 2);
        $title = function_exists('ptTitle') ? ptTitle() : 'Levals VPN';
        $hookUrl = function_exists('ptHookUrl') ? ptHookUrl('nowpayments') : url('/api/pt/hook/nowpayments');
        $successUrl = function_exists('ptUrl') ? ptUrl('wallet?paid=' . $t['code']) : url('/');
        $cancelUrl = function_exists('ptUrl') ? ptUrl('wallet') : url('/');

        [$status, , $json] = ptHttp(
            'https://api.nowpayments.io/v1/invoice',
            'POST',
            json_encode([
                'price_amount' => $usdAmount,
                'price_currency' => $cur === 'VND' ? 'usd' : strtolower($cur),
                'order_id' => $t['code'],
                'order_description' => 'Nạp ví ' . $title,
                'ipn_callback_url' => $hookUrl,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ['Content-Type: application/json', 'x-api-key: ' . $apiKey],
            15
        );

        if ($status >= 300 || empty($json['invoice_url'])) {
            $reason = (string) ($json['message'] ?? $status);
            throw new BusinessException("Không tạo được hoá đơn NOWPayments ({$reason}).", 502, 'bad_gateway');
        }

        $url = (string) $json['invoice_url'];
        $extId = (string) ($json['id'] ?? '');

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $extId,
        ];
    }

    /**
     * Kiểm tra chữ ký IPN `x-nowpayments-sig` bằng HMAC-SHA512 trên đối tượng JSON đã sắp xếp khoá.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $ipnSecret = $this->cfg('pt_np_ipn');
        $sig = strtolower($this->headerValue('HTTP_X_NOWPAYMENTS_SIG', $p));

        if ($ipnSecret === '' || $sig === '') {
            return false;
        }

        $clean = $p;
        unset($clean['__raw'], $clean['__headers']);
        $sorted = $this->sortKeys($clean);
        $expected = hash_hmac('sha512', (string) json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $ipnSecret);

        if (!hash_equals($expected, $sig)) {
            return false;
        }

        if (($clean['payment_status'] ?? '') !== 'finished') {
            return false;
        }

        $tradeNo = (string) ($clean['order_id'] ?? '');
        if ($tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => (string) ($clean['payment_id'] ?? ''),
        ];
    }

    /**
     * Sắp xếp khoá mảng theo bảng chữ cái để tính chữ ký IPN của NOWPayments.
     */
    private function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        ksort($value);

        return array_map(fn (mixed $item): mixed => $this->sortKeys($item), $value);
    }
}
