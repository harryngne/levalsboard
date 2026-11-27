<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;

/**
 * Tác vụ đang chờ xử lý trong hàng đợi cơ sở dữ liệu của Laravel (bảng `jobs`).
 *
 * @property int                  $id
 * @property string               $queue
 * @property array<string, mixed> $payload
 * @property int                  $attempts
 * @property int|null             $reserved_at
 * @property int                  $available_at
 * @property int                  $created_at
 */
class QueueJob extends Model
{
    use QueryOperators;

    protected $table = 'jobs';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'payload' => 'array',
        'attempts' => 'integer',
        'reserved_at' => 'integer',
        'available_at' => 'integer',
        'created_at' => 'integer',
    ];
}
