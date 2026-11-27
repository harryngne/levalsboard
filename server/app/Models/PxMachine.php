<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Máy chủ vật lý / VPS quản lý nhiều node ở chế độ Machine của Xboard-Node (bảng `px_machines`).
 *
 * @property int                    $id
 * @property string                 $name
 * @property string                 $token
 * @property array<string, mixed>|null $status
 * @property string|null            $last_seen
 * @property string                 $created_at
 */
class PxMachine extends Model
{
    use QueryOperators;

    protected $table = 'px_machines';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<int, string>
     */
    protected $hidden = ['token'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'status' => 'array',
    ];

    /**
     * Danh sách các node đang gắn vào máy chủ vật lý này.
     *
     * @return HasMany<PxNode, $this>
     */
    public function nodes(): HasMany
    {
        return $this->hasMany(PxNode::class, 'machine_id');
    }
}
