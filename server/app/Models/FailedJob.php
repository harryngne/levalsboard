<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;

/**
 * Tác vụ xử lý thất bại của hàng đợi Laravel (bảng `failed_jobs`).
 *
 * @property int                  $id
 * @property string               $uuid
 * @property string               $connection
 * @property string               $queue
 * @property array<string, mixed> $payload
 * @property string               $exception
 * @property string               $failed_at
 */
class FailedJob extends Model
{
    use QueryOperators;

    protected $table = 'failed_jobs';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'payload' => 'array',
    ];
}
