<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;

/**
 * Nhật ký kiểm toán các thao tác của quản trị viên (bảng `admin_log`).
 *
 * @property int         $id
 * @property string      $user
 * @property string|null $actor
 * @property string      $action
 * @property string|null $detail
 * @property string|null $ip
 * @property string      $at
 */
class AdminAuditLog extends Model
{
    use QueryOperators;

    protected $table = 'admin_log';

    public $timestamps = false;

    protected $guarded = ['id'];
}
