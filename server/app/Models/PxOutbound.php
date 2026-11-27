<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Model;

/**
 * Cấu hình đường ra chuyển tiếp (WireGuard, SOCKS5, Shadowsocks...) cho node (bảng `px_outbounds`).
 *
 * @property int                  $id
 * @property string               $tag
 * @property string|null          $remark
 * @property string               $protocol
 * @property array<string, mixed> $settings
 * @property string|null          $proxy_tag
 * @property string               $created_at
 * @property string               $updated_at
 */
class PxOutbound extends Model
{
    use QueryOperators;

    protected $table = 'px_outbounds';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'settings' => 'array',
    ];
}
