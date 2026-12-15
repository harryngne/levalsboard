<?php

declare(strict_types=1);

namespace App\Payments;

use App\Utils\Dict;

/**
 * Phương thức chuyển khoản thủ công do quản trị viên kiểm tra và duyệt tay.
 */
class ManualPayment extends AbstractGateway
{
    public function code(): string
    {
        return 'manual';
    }

    public function name(): string
    {
        return 'Chuyển khoản thủ công (Quản trị viên duyệt)';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function isEnabled(): bool
    {
        return $this->cfg('pt_pay_manual') === '1';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function form(): array
    {
        return [
            'pt_manual_note' => ['label' => 'Hướng dẫn thanh toán hiển thị cho khách', 'type' => 'textarea', 'required' => false],
            'pt_manual_bank' => ['label' => 'Tên ngân hàng / Ví nhận tiền', 'type' => 'input', 'required' => false],
            'pt_manual_acc' => ['label' => 'Số tài khoản / Địa chỉ ví', 'type' => 'input', 'required' => false],
            'pt_manual_name' => ['label' => 'Tên chủ tài khoản', 'type' => 'input', 'required' => false],
            'pt_manual_qr' => ['label' => 'Ảnh mã QR nhận tiền (tuỳ chọn)', 'type' => 'input', 'required' => false],
        ];
    }

    /**
     * Trả hướng dẫn chuyển khoản và thông tin tài khoản / mã QR cho đơn nạp thủ công.
     *
     * @return array<string, mixed>
     */
    public function pay($order): array
    {
        $t = $this->normalizeOrder($order);
        $cur = function_exists('ptCur') ? ptCur() : 'VND';
        $decimals = Dict::CURRENCY_DECIMALS[$cur] ?? 0;
        $majorAmount = (int) round($t['amount'] / (10 ** $decimals));

        $instructions = $this->cfg('pt_manual_note');
        $acc = $this->cfg('pt_manual_acc');
        $bankRaw = $this->cfg('pt_manual_bank');
        $holderRaw = $this->cfg('pt_manual_name');

        $out = [
            'type' => 0,
            'data' => $instructions,
            'instructions' => $instructions,
        ];

        if ($acc !== '') {
            $qr = function_exists('ptAssetUrl') ? ptAssetUrl('mqr') : '';
            $bankInfo = function_exists('ptBankFind') ? ptBankFind($bankRaw) : null;
            $holder = function_exists('ptAccName') ? ptAccName($holderRaw) : strtoupper($holderRaw);

            if ($qr === '' && $cur === 'VND' && is_array($bankInfo) && preg_match('/^\d{6,20}$/D', $acc) === 1) {
                $qr = 'https://img.vietqr.io/image/'
                    . rawurlencode((string) $bankInfo['bin']) . '-' . rawurlencode($acc) . '-compact2.png'
                    . '?amount=' . $majorAmount
                    . '&addInfo=' . rawurlencode($t['code'])
                    . '&accountName=' . rawurlencode($holder);
            }

            $out['data'] = $qr !== '' ? $qr : $instructions;
            $out['manual'] = [
                'bank' => function_exists('ptBankLabel') ? ptBankLabel($bankRaw) : $bankRaw,
                'acc' => $acc,
                'name' => $holder,
                'qr' => $qr,
                'content' => $t['code'],
                'amount' => $majorAmount,
            ];
        }

        return $out;
    }

    /**
     * Phương thức thủ công không nhận callback tự động từ bên thứ ba (chỉ duyệt trong trang quản trị).
     */
    public function notify($params): false
    {
        return false;
    }
}
