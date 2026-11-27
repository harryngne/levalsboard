<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Ticket hỗ trợ — tương ứng Ticket của Xboard (bảng pt_tickets) */
class PtTicket extends Model
{
    protected $table = 'pt_tickets';
    public $timestamps = false;
    protected $guarded = ['id'];

    public function account(): BelongsTo { return $this->belongsTo(PtAccount::class, 'account_id'); }
}
