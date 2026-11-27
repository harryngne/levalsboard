<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;

/**
 * Mã giảm giá cho đơn mua / gia hạn gói dịch vụ (bảng `pt_coupons`).
 *
 * @property int         $id
 * @property string      $code
 * @property string|null $name
 * @property int         $percent
 * @property int         $amount
 * @property int         $max_uses
 * @property int         $per_user
 * @property string|null $plan_ids
 * @property string|null $periods
 * @property string|null $starts_at
 * @property string|null $ends_at
 * @property int         $uses
 * @property bool        $show_coupon
 * @property string      $created_at
 * @property string      $updated_at
 */
class PtCoupon extends Model
{
    use QueryOperators;

    protected $table = 'pt_coupons';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'percent' => 'integer',
        'amount' => 'integer',
        'max_uses' => 'integer',
        'per_user' => 'integer',
        'uses' => 'integer',
        'show_coupon' => 'boolean',
    ];
}
