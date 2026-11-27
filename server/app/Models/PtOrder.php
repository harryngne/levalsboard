<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Đơn mua gói — tương ứng Order của Xboard (bảng pt_orders) */
class PtOrder extends Model
{
    protected $table = 'pt_orders';
    public $timestamps = false;
    protected $guarded = ['id'];

    public function account(): BelongsTo { return $this->belongsTo(PtAccount::class, 'account_id'); }
    public function plan(): BelongsTo { return $this->belongsTo(PtPlan::class, 'plan_id'); }
}
