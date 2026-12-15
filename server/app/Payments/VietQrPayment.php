<?php

declare(strict_types=1);

namespace App\Payments;

use App\Utils\Dict;

/**
 * Cổng thanh toán chuyển khoản ngân hàng tự động qua mã VietQR (hỗ trợ đối soát SePay, Casso, Pay2S).
 */
class VietQrPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'vietqr';
    }

    public function name(): string
    {
        return 'Chuyển khoản VietQR tự động';
    }

    /**
     * @return array<int, string>
     */
    public function aliases(): array
    {
        return ['sepay', 'casso', 'pay2s'];
    }

    public function isConfigured(): bool
    {
        return $this->cfg('pt_bank') !== '' && $this->cfg('pt_bank_acc') !== '';
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_vietqr') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_bank' => ['label' => 'Mã ngân hàng (BIN / tên viết tắt)', 'type' => 'input', 'required' => true],
            'pt_bank_acc' => ['label' => 'Số tài khoản nhận tiền', 'type' => 'input', 'required' => true],
            'pt_bank_name' => ['label' => 'Tên chủ tài khoản', 'type' => 'input', 'required' => false],
            'pt_sepay_key' => ['label' => 'API Key SePay (tuỳ chọn)', 'type' => 'password', 'required' => false],
            'pt_casso_token' => ['label' => 'Khoá bảo mật Casso (tuỳ chọn)', 'type' => 'password', 'required' => false],
            'pt_pay2s_token' => ['label' => 'Bearer Token Pay2S (tuỳ chọn)', 'type' => 'password', 'required' => false],
        ];
    }

    /**
     * Sinh thông tin tài khoản nhận và đường dẫn ảnh QR VietQR cho đơn nạp.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        $cur = function_exists('ptCur') ? ptCur() : 'VND';
        $decimals = Dict::CURRENCY_DECIMALS[$cur] ?? 0;
        $majorAmount = (int) round($t['amount'] / (10 ** $decimals));

        $bankRaw = $this->cfg('pt_bank');
        $acc = $this->cfg('pt_bank_acc');
        $holderRaw = $this->cfg('pt_bank_name');

        $bin = function_exists('ptBankFind') ? (string) (ptBankFind($bankRaw)['bin'] ?? $bankRaw) : $bankRaw;
        $bankLabel = function_exists('ptBankLabel') ? ptBankLabel($bankRaw) : $bankRaw;
        $holder = function_exists('ptAccName') ? ptAccName($holderRaw) : strtoupper($holderRaw);

        $qrUrl = 'https://img.vietqr.io/image/'
            . rawurlencode($bin) . '-' . rawurlencode($acc) . '-compact2.png'
            . '?amount=' . $majorAmount
            . '&addInfo=' . rawurlencode($t['code'])
            . '&accountName=' . rawurlencode($holder);

        return [
            'type' => 0,
            'data' => $qrUrl,
            'bank' => [
                'bank' => $bankLabel,
                'acc' => $acc,
                'name' => $holder,
                'content' => $t['code'],
                'amount' => $majorAmount,
                'qr' => $qrUrl,
            ],
        ];
    }

    /**
     * Xác thực dữ liệu webhook từ SePay / Casso / Pay2S và trích xuất mã lệnh nạp `SGxxxxxxxx`.
     *
     * @return array{trade_no: string, callback_no: string}|false
     */
    public function notify($params): array|false
    {
        $p = $this->normalizeParams($params);
        $authHeader = trim($this->headerValue('HTTP_AUTHORIZATION', $p));

        // Luồng SePay: Authorization: Apikey <pt_sepay_key>
        $sepayKey = $this->cfg('pt_sepay_key');
        if ($sepayKey !== '' && hash_equals('apikey ' . strtolower($sepayKey), strtolower($authHeader))) {
            if (($p['transferType'] ?? '') !== 'in') {
                return false;
            }
            $content = (string) ($p['content'] ?? '') . ' ' . (string) ($p['code'] ?? '');
            $code = $this->extractOrderCode($content);
            if ($code === null || (int) ($p['transferAmount'] ?? 0) <= 0) {
                return false;
            }

            return [
                'trade_no' => $code,
                'callback_no' => (string) ($p['id'] ?? $p['referenceCode'] ?? md5((string) json_encode($p))),
            ];
        }

        // Luồng Pay2S: Authorization: Bearer <pt_pay2s_token>
        $pay2sToken = $this->cfg('pt_pay2s_token');
        if ($pay2sToken !== '' && preg_match('/^Bearer\s+(.+)$/iD', $authHeader, $bm) === 1 && hash_equals($pay2sToken, trim($bm[1]))) {
            $rows = isset($p['transactions']) && is_array($p['transactions']) ? $p['transactions'] : [$p];
            foreach ($rows as $row) {
                if (!is_array($row) || strtoupper((string) ($row['transferType'] ?? 'IN')) !== 'IN') {
                    continue;
                }
                if ((int) round((float) ($row['transferAmount'] ?? 0)) <= 0) {
                    continue;
                }
                $memo = trim((string) ($row['content'] ?? '') . ' ' . (string) ($row['paymentCode'] ?? '') . ' ' . (string) ($row['billNumber'] ?? ''));
                $code = $this->extractOrderCode($memo);
                if ($code !== null) {
                    return [
                        'trade_no' => $code,
                        'callback_no' => (string) ($row['id'] ?? $row['checksum'] ?? md5((string) json_encode($row))),
                    ];
                }
            }

            return false;
        }

        // Luồng Casso (V1 secure-token hoặc V2 X-Casso-Signature)
        $cassoToken = $this->cfg('pt_casso_token');
        if ($cassoToken !== '') {
            $sig = $this->headerValue('HTTP_X_CASSO_SIGNATURE', $p);
            $valid = false;
            if ($sig !== '' && preg_match('/t=(\d+),\s*v1=([a-f0-9]+)/i', $sig, $sm) === 1) {
                if (abs(time() - intdiv((int) $sm[1], 1000)) <= 86400) {
                    $sorted = $this->recursiveSort($p['data'] ?? []);
                    $msg = $sm[1] . '.' . json_encode($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    $valid = hash_equals(hash_hmac('sha512', $msg, $cassoToken), strtolower($sm[2]));
                }
            } else {
                $valid = hash_equals($cassoToken, $this->headerValue('HTTP_SECURE_TOKEN', $p));
            }

            if ($valid) {
                $rows = isset($p['data'][0]) ? $p['data'] : (isset($p['data']) && is_array($p['data']) ? [$p['data']] : []);
                foreach ($rows as $row) {
                    if (!is_array($row) || (int) ($row['amount'] ?? 0) <= 0) {
                        continue;
                    }
                    $code = $this->extractOrderCode((string) ($row['description'] ?? ''));
                    if ($code !== null) {
                        return [
                            'trade_no' => $code,
                            'callback_no' => (string) ($row['tid'] ?? $row['reference'] ?? $row['id'] ?? md5((string) json_encode($row))),
                        ];
                    }
                }
            }
        }

        return false;
    }

    /**
     * Tách mã nạp tiền định dạng `SGxxxxxxxx` từ nội dung chuyển khoản ngân hàng.
     */
    private function extractOrderCode(string $content): ?string
    {
        $norm = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $content));
        if (preg_match('/(SG[A-HJ-NP-Z2-9]{8})/', $norm, $m) === 1) {
            return $m[1];
        }

        return null;
    }

    /**
     * Sắp xếp khoá mảng đệ quy a->z theo quy tắc ký HMAC-SHA512 của Casso V2.
     */
    private function recursiveSort(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $item): mixed => $this->recursiveSort($item), $value);
        }
        ksort($value, SORT_STRING);

        return array_map(fn (mixed $item): mixed => $this->recursiveSort($item), $value);
    }
}
