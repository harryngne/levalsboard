<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lệnh nạp tiền vào ví của khách hàng (bảng `pt_topups`).
 *
 * @property int                    $id
 * @property string                 $code
 * @property int                    $account_id
 * @property int                    $amount
 * @property int                    $fee
 * @property int                    $paid
 * @property string                 $method
 * @property string                 $status
 * @property string|null            $ext_id
 * @property string|null            $pay_url
 * @property array<string, mixed>|null $then_buy
 * @property string|null            $note
 * @property string                 $created_at
 * @property string|null            $paid_at
 * @property string|null            $reported_at
 * @property string|null            $report_note
 */
class PtTopup extends Model
{
    use QueryOperators;

    protected $table = 'pt_topups';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'account_id' => 'integer',
        'amount' => 'integer',
        'fee' => 'integer',
        'paid' => 'integer',
        'then_buy' => 'array',
    ];

    /**
     * Tài khoản khách hàng sở hữu lệnh nạp tiền này.
     *
     * @return BelongsTo<PtAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(PtAccount::class, 'account_id');
    }
}
