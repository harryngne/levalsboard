<?php

declare(strict_types=1);

namespace App\Payments;

use App\Exceptions\BusinessException;
use Throwable;

/**
 * Cổng thanh toán Stablecoin (USDT / USDC) tự động qua JangoPay kèm giải mã phong bì RSA-OAEP + AES-GCM.
 */
class JangoPayPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'jangopay';
    }

    public function name(): string
    {
        return 'JangoPay (USDT / USDC)';
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_jp_key') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_jangopay') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_jp_key' => ['label' => 'JangoPay API Key', 'type' => 'password', 'required' => true],
            'pt_jp_privkey' => ['label' => 'Khoá riêng RSA giải mã Webhook (PEM)', 'type' => 'textarea', 'required' => false],
            'pt_jp_pubkey' => ['label' => 'Khoá công khai RSA (dán lên JangoPay Console)', 'type' => 'textarea', 'required' => false],
            'pt_jp_assets' => ['label' => 'Danh sách tài sản nhận (ví dụ: USDT:tron,USDC:polygon)', 'type' => 'input', 'required' => false],
            'pt_jp_fee_user' => ['label' => 'Khách chịu phí mạng lưới', 'type' => 'switch', 'required' => false],
        ];
    }

    /**
     * Tạo hoá đơn USD trên JangoPay và trả đường dẫn trang thanh toán.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        if (!function_exists('ptJpCreate')) {
            throw new BusinessException('Chưa nạp mô-đun cổng thanh toán JangoPay.', 503, 'unavailable');
        }

        [$url, $invoiceId] = ptJpCreate($t);

        return [
            'type' => 1,
            'data' => $url,
            'pay_url' => $url,
            'ext_id' => $invoiceId,
        ];
    }

    /**
     * Giải mã phong bì webhook `payment.completed` và đối chiếu trạng thái thực tế trên API JangoPay.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        if (!function_exists('ptJpDecrypt') || !function_exists('ptJpInvoice')) {
            return false;
        }

        $p = $this->normalizeParams($params);
        $raw = $this->rawBody($params);

        $eventHeader = $this->headerValue('HTTP_X_JANGOPAY_EVENT', $p);
        $encAlg = $this->headerValue('HTTP_X_JANGOPAY_ENCRYPTION_ALG', $p);
        $keyAlg = $this->headerValue('HTTP_X_JANGOPAY_KEY_ENCRYPTION', $p);

        if ($encAlg !== 'AES-256-GCM' || $keyAlg !== 'RSA-OAEP-SHA256' || $eventHeader !== 'payment.completed') {
            return false;
        }

        $event = ptJpDecrypt($raw);
        if (!is_array($event) || ($event['_event'] ?? '') !== $eventHeader) {
            return false;
        }

        $invoiceId = (string) ($event['invoice_id'] ?? '');
        if (preg_match('/^[A-Za-z0-9_-]{4,100}$/D', $invoiceId) !== 1) {
            return false;
        }

        if (strtolower((string) ($event['invoice_status'] ?? '')) !== 'paid') {
            return false;
        }

        try {
            $invoice = ptJpInvoice($invoiceId);
        } catch (Throwable) {
            return false;
        }

        if (strtolower((string) ($invoice['status'] ?? '')) !== 'paid') {
            return false;
        }

        $tradeNo = (string) ($invoice['order_id'] ?? $event['order_id'] ?? '');
        if ($tradeNo === '') {
            return false;
        }

        return [
            'trade_no' => $tradeNo,
            'callback_no' => (string) ($event['txn_id'] ?? $invoiceId),
        ];
    }
}
