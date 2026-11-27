<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lịch sử đặt lại lưu lượng — tương ứng TrafficResetLog của Xboard (bảng px_reset_log) */
class PxResetLog extends Model
{
    protected $table = 'px_reset_log';
    public $timestamps = false;
    protected $guarded = ['id'];

    public function user(): BelongsTo { return $this->belongsTo(PxUser::class, 'user_id'); }
}
