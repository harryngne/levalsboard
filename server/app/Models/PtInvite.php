<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Mã mời — tương ứng InviteCode của Xboard (bảng pt_invites) */
class PtInvite extends Model
{
    protected $table = 'pt_invites';
    public $timestamps = false;
    protected $guarded = ['id'];

    public function account(): BelongsTo { return $this->belongsTo(PtAccount::class, 'account_id'); }
}
