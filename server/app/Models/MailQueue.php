<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;

/**
 * Bản ghi thư điện tử chờ gửi trong hàng đợi nội bộ của cổng khách hàng (bảng `pt_mail_queue`).
 *
 * @property int                       $id
 * @property string                    $to_email
 * @property string                    $subject
 * @property string                    $body
 * @property array<string, mixed>|null $opt
 * @property int                       $prio
 * @property string                    $status
 * @property int                       $attempts
 * @property string|null               $last_error
 * @property string                    $next_at
 * @property string|null               $locked_at
 * @property string|null               $sent_at
 * @property string                    $created_at
 */
class MailQueue extends Model
{
    use QueryOperators;

    protected $table = 'pt_mail_queue';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'opt' => 'array',
        'prio' => 'integer',
        'attempts' => 'integer',
    ];
}
