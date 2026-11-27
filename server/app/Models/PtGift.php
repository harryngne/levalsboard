<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Thẻ quà tặng / mã quy đổi số dư ví, lưu lượng hoặc gói cước (bảng `pt_gifts`).
 *
 * @property int         $id
 * @property string      $code
 * @property string      $kind
 * @property int         $value
 * @property int|null    $plan_id
 * @property string|null $period
 * @property int         $max_uses
 * @property int         $uses
 * @property string|null $expires_at
 * @property string|null $note
 * @property string|null $batch
 * @property string      $created_at
 */
class PtGift extends Model
{
    use QueryOperators;

    protected $table = 'pt_gifts';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'value' => 'integer',
        'plan_id' => 'integer',
        'max_uses' => 'integer',
        'uses' => 'integer',
    ];

    /**
     * Gói cước gắn kèm mã quà tặng (nếu `kind = plan`).
     *
     * @return BelongsTo<PtPlan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PtPlan::class, 'plan_id');
    }
}
