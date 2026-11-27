<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;

/**
 * Quy tắc định tuyến lưu lượng trên phía máy chủ node (bảng `px_routes`).
 *
 * @property int               $id
 * @property string            $remarks
 * @property array<int, mixed> $match_list
 * @property string            $action
 * @property string|null       $action_value
 * @property string            $created_at
 */
class PxRoute extends Model
{
    use QueryOperators;

    protected $table = 'px_routes';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'match_list' => 'array',
    ];
}
