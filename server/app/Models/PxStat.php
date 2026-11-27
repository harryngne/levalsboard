<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lưu lượng theo ngày / node / người dùng — tương ứng StatUser của Xboard (bảng px_stat) */
class PxStat extends Model
{
    protected $table = 'px_stat';
    public $timestamps = false;
    protected $guarded = [];
    public $incrementing = false;
    protected $primaryKey = null;

    public function user(): BelongsTo { return $this->belongsTo(PxUser::class, 'user_id'); }
    public function node(): BelongsTo { return $this->belongsTo(PxNode::class, 'node_id'); }
}
