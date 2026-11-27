<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Đơn mua sản phẩm phụ trợ trong cửa hàng tích hợp (bảng `pt_shop_orders`).
 *
 * @property int         $id
 * @property string      $trade_no
 * @property int         $account_id
 * @property int|null    $product_id
 * @property string      $product_name
 * @property int         $qty
 * @property int         $price
 * @property int         $total
 * @property string      $status
 * @property string|null $delivered
 * @property string|null $note
 * @property string|null $admin_note
 * @property string      $created_at
 * @property string|null $done_at
 */
class PtShopOrder extends Model
{
    use QueryOperators;

    protected $table = 'pt_shop_orders';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'account_id' => 'integer',
        'product_id' => 'integer',
        'qty' => 'integer',
        'price' => 'integer',
        'total' => 'integer',
    ];

    /**
     * Khách hàng đã đặt đơn hàng này.
     *
     * @return BelongsTo<PtAccount, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(PtAccount::class, 'account_id');
    }
}
