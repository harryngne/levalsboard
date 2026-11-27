<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\QueryOperators;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Tài liệu hướng dẫn sử dụng trên Cổng khách hàng (bảng `pt_docs`).
 *
 * @property int         $id
 * @property string      $category
 * @property string      $title
 * @property string|null $body
 * @property int         $sort
 * @property bool        $show_doc
 * @property string      $created_at
 * @property string      $updated_at
 */
class PtDoc extends Model
{
    use QueryOperators;

    protected $table = 'pt_docs';

    public $timestamps = false;

    protected $guarded = ['id'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'sort' => 'integer',
        'show_doc' => 'boolean',
    ];

    /**
     * Chỉ lấy các bài hướng dẫn đang công khai.
     *
     * @param Builder<self> $query
     * @return Builder<self>
     */
    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('show_doc', 1);
    }
}
