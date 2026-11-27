<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Bản tin thông báo chung hiển thị trên Cổng khách hàng (bảng `pt_notices`).
 *
 * @property int         $id
 * @property string      $title
 * @property string|null $body
 * @property string|null $img_url
 * @property bool        $pinned
 * @property bool        $popup
 * @property bool        $top_bar
 * @property bool        $show_notice
 * @property string      $created_at
 * @property string      $updated_at
 */
class PtNotice extends Model
{
    use QueryOperators;

    protected $table = 'pt_notices';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'pinned' => 'boolean',
        'popup' => 'boolean',
        'top_bar' => 'boolean',
        'show_notice' => 'boolean',
    ];

    /**
     * Chỉ lấy các thông báo đang bật hiển thị cho khách hàng.
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('show_notice', 1);
    }
}
